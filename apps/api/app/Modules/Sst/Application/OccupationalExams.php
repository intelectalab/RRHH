<?php

namespace App\Modules\Sst\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * SST-5 · Exámenes médicos ocupacionales: programación (ingreso, periódico, retiro, reincorporación) y registro de la
 * aptitud con sus restricciones.
 *
 * - RN-SST-04 · RRHH y los jefes ven solo la aptitud y las restricciones (permiso view_fitness, con alcance); el
 *   resultado y el detalle clínico son del médico ocupacional (permiso view). Cada lectura queda registrada (regla 7).
 * - El detalle clínico solo se guarda si la organización lo activa (sst.guardar_detalle_clinico) y va cifrado.
 * - RN-SST-05 · La periodicidad y el aviso de vencimiento son parámetros; los exámenes por vencer se listan por sede.
 * - RN-SST-01 · El registro se conserva según el parámetro legal (sst_conservacion_enfermedades_anios).
 */
final class OccupationalExams
{
    public const KINDS = ['pre_employment', 'periodic', 'exit', 'return_to_work', 'special'];

    public const APTITUDES = ['fit', 'fit_with_restrictions', 'unfit', 'pending'];

    public function __construct(
        private readonly SstSupport $support,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters, string $userId, string $permission): array
    {
        $q = DB::table('occupational_exams as x')->whereNull('x.deleted_at');
        $this->support->applyScope($q, $userId, $permission, 'x.employment_id');
        foreach (['employment_id', 'kind', 'status', 'aptitude'] as $f) {
            if (isset($filters[$f])) {
                $q->where('x.'.$f, $filters[$f]);
            }
        }
        if (isset($filters['site_id'])) {
            $this->whereSite($q, $filters['site_id']);
        }

        return array_values($q->orderByDesc('x.exam_on')->limit(500)->get(['x.*'])->map(fn (\stdClass $e): array => $this->present($e))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId, string $permission): array
    {
        $e = $this->find($id);
        if (! $this->support->reaches($userId, $permission, (string) $e->employment_id)) {
            throw SstSupport::notFound();
        }

        return $this->present($e);
    }

    /**
     * Exámenes que vencen dentro del aviso (sst.aviso_examen_dias), agrupados por sede.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function expiring(array $filters, string $userId, string $permission): array
    {
        $days = SstSupport::int($filters, 'days', 0, 3650) ?? (int) ($this->support->param('sst.aviso_examen_dias') ?? 30);
        $limit = LocalDate::today()->addDays($days)->toDateString();
        $q = DB::table('occupational_exams as x')->whereNull('x.deleted_at')->where('x.status', 'done')->whereNotNull('x.next_exam_on')
            ->where('x.next_exam_on', '<=', $limit)
            // Solo el último examen de cada relación cuenta para el vencimiento.
            ->whereNotExists(fn ($s) => $s->from('occupational_exams as y')->whereColumn('y.employment_id', 'x.employment_id')->whereNull('y.deleted_at')
                ->whereIn('y.status', ['done', 'scheduled'])->whereColumn('y.exam_on', '>', 'x.exam_on'))
            ->join('employments as e', 'e.id', '=', 'x.employment_id')->whereIn('e.status', ['active', 'suspended', 'terminating']);
        $this->support->applyScope($q, $userId, $permission, 'x.employment_id');
        if (isset($filters['site_id'])) {
            $this->whereSite($q, $filters['site_id']);
        }
        $groups = [];
        foreach ($q->orderBy('x.next_exam_on')->get(['x.*']) as $e) {
            $site = $this->siteOf((string) $e->employment_id);
            $key = $site ?? '-';
            $groups[$key] ??= ['site_id' => $site, 'site_name' => $site === null ? null : DB::table('sites')->where('id', $site)->value('name'), 'exams' => []];
            $groups[$key]['exams'][] = ['id' => (string) $e->id, 'employment_id' => (string) $e->employment_id, 'person_name' => SstSupport::personName((string) $e->employment_id),
                'kind' => (string) $e->kind, 'exam_on' => substr((string) $e->exam_on, 0, 10), 'next_exam_on' => substr((string) $e->next_exam_on, 0, 10),
                'overdue' => substr((string) $e->next_exam_on, 0, 10) < LocalDate::string()];
        }

        return array_values(array_map(fn (array $g): array => $g + ['count' => count($g['exams'])], $groups));
    }

    /**
     * Programa un examen o registra uno ya realizado (con su aptitud).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(array $in, string $userId): array
    {
        $employment = (string) SstSupport::ref('employments', $in['employment_id'] ?? null, 'employment_id', true);
        $kind = (string) SstSupport::enum($in, 'kind', self::KINDS, true);
        $examOn = (string) SstSupport::date($in['exam_on'] ?? null, 'exam_on', true);
        $done = array_key_exists('aptitude', $in) && $in['aptitude'] !== null;
        $row = ['employment_id' => $employment, 'kind' => $kind, 'exam_on' => $examOn, 'provider' => SstSupport::text($in, 'provider', false, 300),
            'status' => $done ? 'done' : 'scheduled', 'retention_until' => $this->retention($examOn)];
        if ($done) {
            $row += $this->result($in, $employment, $examOn, $kind);
        }

        return DB::transaction(function () use ($row, $done): array {
            $id = (string) DB::table('occupational_exams')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $row);
            $this->audit->record($done ? 'occupational_exam.recorded' : 'occupational_exam.scheduled', 'occupational_exam', $id, null,
                ['employment_id' => $row['employment_id'], 'kind' => $row['kind'], 'exam_on' => $row['exam_on'], 'status' => $row['status']]);

            return $this->present($this->find($id));
        });
    }

    /**
     * Edita la programación (fecha, proveedor) de un examen programado.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function update(string $id, array $in): array
    {
        $e = $this->find($id);
        if ((string) $e->status !== 'scheduled') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.exams.not_scheduled'));
        }
        $row = [];
        if (array_key_exists('exam_on', $in)) {
            $row['exam_on'] = SstSupport::date($in['exam_on'], 'exam_on', true);
            $row['retention_until'] = $this->retention((string) $row['exam_on']);
        }
        if (array_key_exists('provider', $in)) {
            $row['provider'] = SstSupport::text($in, 'provider', false, 300);
        }
        if ($row !== []) {
            DB::transaction(function () use ($id, $e, $row): void {
                DB::table('occupational_exams')->where('id', $id)->update($row);
                $this->audit->record('occupational_exam.updated', 'occupational_exam', $id, ['exam_on' => $e->exam_on], $row);
            });
        }

        return $this->present($this->find($id));
    }

    /**
     * Registra el resultado de un examen programado.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function record(string $id, array $in): array
    {
        $e = $this->find($id);
        if ((string) $e->status !== 'scheduled') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.exams.not_scheduled'));
        }
        $examOn = SstSupport::date($in['exam_on'] ?? null, 'exam_on') ?? substr((string) $e->exam_on, 0, 10);
        $row = ['status' => 'done', 'exam_on' => $examOn, 'retention_until' => $this->retention($examOn)] + $this->result($in, (string) $e->employment_id, $examOn, (string) $e->kind);
        DB::transaction(function () use ($id, $row): void {
            DB::table('occupational_exams')->where('id', $id)->update($row);
            // La auditoría no copia el resultado (es dato de salud): solo deja constancia del registro.
            $this->audit->record('occupational_exam.recorded', 'occupational_exam', $id, ['status' => 'scheduled'], ['status' => 'done', 'exam_on' => $row['exam_on']]);
        });

        return $this->present($this->find($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(string $id, ?string $reason): array
    {
        $e = $this->find($id);
        if ((string) $e->status !== 'scheduled') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.exams.not_scheduled'));
        }
        if ($reason === null) {
            throw SstSupport::invalid('reason', (string) trans('sst.validation.reason_required'));
        }
        DB::transaction(function () use ($id, $reason): void {
            DB::table('occupational_exams')->where('id', $id)->update(['status' => 'cancelled']);
            $this->audit->record('occupational_exam.cancelled', 'occupational_exam', $id, ['status' => 'scheduled'], ['status' => 'cancelled'], $reason);
        });

        return $this->present($this->find($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function setResultsFile(string $id, string $fileId): array
    {
        $this->find($id);
        DB::transaction(function () use ($id, $fileId): void {
            DB::table('occupational_exams')->where('id', $id)->update(['results_file_id' => $fileId]);
            $this->audit->record('occupational_exam.results_file', 'occupational_exam', $id, null, ['file_attached' => true]);
        });

        return $this->present($this->find($id));
    }

    /**
     * Lectura del archivo de resultados: deja fila en el registro de accesos (regla 7).
     */
    public function resultsFileId(string $id, string $userId): string
    {
        $e = $this->find($id);
        if ($e->results_file_id === null) {
            throw SstSupport::notFound();
        }
        DB::table('data_access_logs')->insert(['tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => 'download', 'data_category' => 'health',
            'subject_person_id' => DB::table('employments')->where('id', $e->employment_id)->value('person_id'), 'entity_type' => 'MedicalExam', 'entity_id' => $id,
            'fields' => '{results_file_id}', 'ip' => request()->ip(), 'occurred_at' => now()->format('Y-m-d H:i:s.uP')]);

        return (string) $e->results_file_id;
    }

    /**
     * RN-SST-05 · Aviso de exámenes por vencer al rol de SST y al trabajador (una vez por examen).
     */
    public function sweep(): int
    {
        $days = (int) ($this->support->param('sst.aviso_examen_dias') ?? 30);
        $n = 0;
        $rows = DB::table('occupational_exams')->whereNull('deleted_at')->where('status', 'done')->whereNull('reminded_at')
            ->whereNotNull('next_exam_on')->where('next_exam_on', '<=', LocalDate::today()->addDays($days)->toDateString())->get();
        foreach ($rows as $e) {
            DB::transaction(function () use ($e): void {
                DB::table('occupational_exams')->where('id', $e->id)->update(['reminded_at' => now()]);
                $this->outbox->record(DomainEventTypes::SST_EXAM_EXPIRING, 'occupational_exam', (string) $e->id,
                    ['exam_id' => (string) $e->id, 'employment_id' => (string) $e->employment_id, 'next_exam_on' => substr((string) $e->next_exam_on, 0, 10)]);
            });
            $this->support->notify('sst.exam_expiring', array_merge($this->support->sstUsers(), SstSupport::usersOf((string) $e->employment_id)),
                ['employee' => (string) SstSupport::personName((string) $e->employment_id), 'due_on' => substr((string) $e->next_exam_on, 0, 10)], 'occupational_exam', (string) $e->id);
            $n++;
        }

        return $n;
    }

    /**
     * Fila completa; el controlador quita los campos de salud sin permiso y registra los que viajan (reglas 6 y 7).
     *
     * @return array<string, mixed>
     */
    public function present(\stdClass $e): array
    {
        return [
            'id' => (string) $e->id, 'employment_id' => (string) $e->employment_id, 'person_name' => SstSupport::personName((string) $e->employment_id),
            'kind' => (string) $e->kind, 'exam_on' => substr((string) $e->exam_on, 0, 10), 'provider' => $e->provider, 'status' => (string) $e->status,
            'next_exam_on' => $e->next_exam_on === null ? null : substr((string) $e->next_exam_on, 0, 10),
            'retention_until' => $e->retention_until === null ? null : substr((string) $e->retention_until, 0, 10),
            'delivered_to_worker_at' => $e->delivered_to_worker_at,
            'aptitude' => $e->aptitude,
            'restrictions' => $e->restrictions_enc === null ? null : Crypt::decryptString((string) $e->restrictions_enc),
            'results_file_id' => $e->results_file_id === null ? null : (string) $e->results_file_id,
            'clinical_notes' => $e->clinical_notes_enc === null ? null : Crypt::decryptString((string) $e->clinical_notes_enc),
            'created_at' => $e->created_at, 'updated_at' => $e->updated_at,
        ];
    }

    public function personOf(string $id): ?string
    {
        $p = DB::table('occupational_exams as x')->join('employments as e', 'e.id', '=', 'x.employment_id')->where('x.id', $id)->value('e.person_id');

        return $p === null ? null : (string) $p;
    }

    public function find(string $id): \stdClass
    {
        $e = SstSupport::isUuid($id) ? DB::table('occupational_exams')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($e === null) {
            throw SstSupport::notFound();
        }

        return $e;
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function result(array $in, string $employmentId, string $examOn, string $kind): array
    {
        $aptitude = (string) SstSupport::enum($in, 'aptitude', self::APTITUDES, true);
        $restrictions = SstSupport::text($in, 'restrictions', false, 2000);
        if ($aptitude === 'fit_with_restrictions' && $restrictions === null) {
            throw SstSupport::invalid('restrictions', (string) trans('sst.exams.restrictions_required'));
        }
        $clinical = SstSupport::text($in, 'clinical_notes', false, 10000);
        $entity = DB::table('employments')->where('id', $employmentId)->value('legal_entity_id');
        if ($clinical !== null && filter_var($this->support->param('sst.guardar_detalle_clinico', $entity === null ? null : (string) $entity), FILTER_VALIDATE_BOOLEAN) !== true) {
            throw SstSupport::invalid('clinical_notes', (string) trans('sst.exams.clinical_disabled'));
        }
        $next = SstSupport::date($in['next_exam_on'] ?? null, 'next_exam_on');
        if ($next === null && $kind !== 'exit') {
            $months = (int) ($this->support->param('sst.examen_periodicidad_meses', $entity === null ? null : (string) $entity) ?? 0);
            $next = $months > 0 ? CarbonImmutable::parse($examOn)->addMonths($months)->toDateString() : null;
        }
        if ($next !== null && $next <= $examOn) {
            throw SstSupport::invalid('next_exam_on', (string) trans('sst.exams.next_before_exam'));
        }

        return ['aptitude' => $aptitude, 'restrictions_enc' => $restrictions === null ? null : Crypt::encryptString($restrictions),
            'clinical_notes_enc' => $clinical === null ? null : Crypt::encryptString($clinical), 'next_exam_on' => $next, 'reminded_at' => null];
    }

    private function retention(string $examOn): ?string
    {
        $years = $this->support->legalInt('sst_conservacion_enfermedades_anios', $examOn);

        return $years === null ? null : CarbonImmutable::parse($examOn)->addYears($years)->toDateString();
    }

    private function siteOf(string $employmentId): ?string
    {
        $day = LocalDate::string();
        $site = DB::table('employment_assignments')->where('employment_id', $employmentId)->whereNull('deleted_at')->where('valid_from', '<=', $day)
            ->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $day))->orderByDesc('valid_from')->value('site_id');

        return $site === null ? null : (string) $site;
    }

    private function whereSite(Builder $q, string $siteId): void
    {
        $day = LocalDate::string();
        $q->whereExists(fn ($s) => $s->from('employment_assignments as a')->whereColumn('a.employment_id', 'x.employment_id')->where('a.site_id', $siteId)
            ->whereNull('a.deleted_at')->where('a.valid_from', '<=', $day)->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $day)));
    }
}
