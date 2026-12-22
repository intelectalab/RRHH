<?php

namespace App\Modules\Grievances\Application;

use App\Modules\Grievances\Domain\DisciplinaryCaseStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Documents\DocumentArchive;
use App\Shared\Documents\SimplePdf;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Permissions\DataScope;
use App\Shared\Security\FieldCipher;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Setup\CountryPackData;
use App\Shared\Signatures\SignatureRequests;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\DisciplinarySuspensions;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * DIS-1 a DIS-4 · Caso disciplinario (ME-38).
 *
 * - Hechos vinculados a la norma interna infringida (tipo de falta del reglamento interno).
 * - Imputación notificada por firma electrónica o por cargo físico digitalizado; el plazo de descargos se calcula
 *   según el tipo de falta (días del tipo o parámetro legal del país, RN-DIS-02) y se avisa antes de vencer.
 * - La medida la decide una persona con motivación (la IA no interviene, RN-DIS-08); la suspensión y el despido los
 *   decide alguien distinto de quien condujo el caso (RN-DIS-03). La suspensión crea su ausencia sin goce por el puerto
 *   de tiempo (RN-DIS-05) y el despido sale por el outbox para la salida (RN-DIS-06).
 * - Historial con reincidencias y sanciones vigentes o históricas según la vigencia de política (RN-DIS-07).
 * - Compatible con OFF-1: employment_id, deleted_at y los estados cerrados (sanctioned, closed, decided).
 */
final class DisciplinaryCases
{
    public const SUBJECT = 'disciplinary_case';

    public const MEASURES = ['verbal_warning', 'written_warning', 'suspension', 'dismissal', 'other'];

    private const VALIDITY = [
        'verbal_warning' => 'disciplina.vigencia_amonestacion_verbal_meses',
        'written_warning' => 'disciplina.vigencia_amonestacion_escrita_meses',
        'suspension' => 'disciplina.vigencia_suspension_meses',
        'dismissal' => 'disciplina.vigencia_otra_medida_meses',
        'other' => 'disciplina.vigencia_otra_medida_meses',
    ];

    public function __construct(
        private readonly DisciplinaryCaseStateMachine $machine,
        private readonly AuditLogger $audit,
        private readonly DocumentArchive $archive,
        private readonly FileService $files,
        private readonly SignatureRequests $signatures,
        private readonly LegalParameters $legal,
        private readonly ParameterResolver $parameters,
        private readonly Notifier $notifier,
        private readonly OutboxWriter $outbox,
        private readonly DataScope $scope,
        private readonly DisciplinarySuspensions $suspensions,
    ) {}

    // ------------------------------------------------------------------ Lectura

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = DB::table('disciplinary_cases')->whereNull('deleted_at');
        $this->scoped($q, $userId, 'discipline.cases.view');
        foreach (['status', 'origin', 'employment_id', 'kind'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('opened_on')->orderByDesc('number')->get()->map(fn (stdClass $c): array => $this->present($c, false))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        return $this->present($this->find($id, $userId), true);
    }

    // ------------------------------------------------------------------ DIS-1 · Registro

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId, string $origin = 'hr'): array
    {
        $employment = Errors::uuid($input['employment_id'] ?? null);
        if ($employment === null || ! DB::table('employments')->where('id', $employment)->whereNull('deleted_at')->exists()) {
            throw Errors::invalid('employment_id', 'grievances.errors.employment', 'exists');
        }
        if ($origin === 'hr') {
            $this->assertInScope($employment, $userId, 'discipline.cases.create');
        }
        $values = $this->validated($input, null);
        $today = $this->today($employment);
        $id = (string) DB::transaction(function () use ($employment, $values, $userId, $origin, $today): string {
            $id = (string) DB::table('disciplinary_cases')->insertGetId($values + [
                'tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $employment, 'number' => $this->nextNumber($today),
                'opened_on' => $today, 'status' => 'open', 'origin' => $origin, 'owner_user_id' => $values['owner_user_id'] ?? ($origin === 'hr' ? $userId : null),
                'reported_by_user_id' => $origin === 'manager_report' ? $userId : null,
            ]);
            $this->event($id, 'incident', $values['incident_on'] ?? $today, $userId, ['origin' => $origin]);
            $this->audit->record('disciplinary_case.opened', self::SUBJECT, $id, null, ['employment_id' => $employment, 'origin' => $origin, 'kind' => $values['kind']]);

            return $id;
        });

        return $this->present($this->row($id), true);
    }

    /**
     * RN-DIS-09 · Caso que nace de una denuncia resuelta: solo la conclusión necesaria, nunca la identidad del denunciante.
     */
    public function openFromGrievance(string $employmentId, string $conclusion, string $userId, string $today): string
    {
        $id = (string) DB::table('disciplinary_cases')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $employmentId, 'number' => $this->nextNumber($today),
            'opened_on' => $today, 'status' => 'open', 'origin' => 'grievance', 'kind' => 'misconduct',
            'summary_enc' => FieldCipher::encrypt($conclusion), 'source_conclusion_enc' => FieldCipher::encrypt($conclusion),
        ]);
        $this->event($id, 'incident', $today, null, ['origin' => 'grievance']);
        $this->audit->record('disciplinary_case.opened', self::SUBJECT, $id, null, ['employment_id' => $employmentId, 'origin' => 'grievance']);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input, string $userId): array
    {
        $c = $this->find($id, $userId);
        if ($c->status !== 'open') {
            throw Errors::transition((string) $c->status, array_values($this->machine->allowedActions((string) $c->status)), 'grievances.discipline.only_open');
        }
        // Regla 3 · El estado no se cambia por PATCH: se ignora.
        unset($input['status']);
        $values = $this->validated($input, $c);
        DB::transaction(function () use ($c, $values): void {
            DB::table('disciplinary_cases')->where('id', $c->id)->update($values + ['lock_version' => DB::raw('lock_version + 1'), 'updated_at' => now()]);
            $this->audit->record('disciplinary_case.updated', self::SUBJECT, (string) $c->id, null, array_diff_key($values, ['summary_enc' => 1]));
        });

        return $this->present($this->row((string) $c->id), true);
    }

    // ------------------------------------------------------------------ DIS-2 · Imputación y descargos

    /**
     * ME-38 · notify_charge. Genera la carta de imputación y la notifica: con cargo físico abre los descargos de
     * inmediato; con firma electrónica, cuando el trabajador firma (lo detecta el barrido diario).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function notifyCharge(string $id, array $input, ?UploadedFile $file, string $userId): array
    {
        $c = $this->find($id, $userId);
        $this->assertCan($c, DisciplinaryCaseStateMachine::NOTIFY_CHARGE);
        $method = $input['method'] ?? null;
        if (! in_array($method, ['e_signature', 'physical_receipt'], true)) {
            throw Errors::invalid('method', 'grievances.discipline.method', 'in');
        }
        if ($c->internal_rule_reference === null && $c->disciplinary_fault_type_id === null) {
            throw Errors::invalid('internal_rule_reference', 'grievances.discipline.rule_required', 'required');
        }
        $today = $this->today((string) $c->employment_id);
        $notified = Errors::date($input['notified_on'] ?? null) ?? $today;
        if ($notified > $today || $notified < (string) $c->opened_on) {
            throw Errors::invalid('notified_on', 'grievances.discipline.notified_on', 'between');
        }
        if ($method === 'physical_receipt' && $file === null) {
            throw Errors::invalid('file', 'grievances.discipline.receipt_required', 'required');
        }
        if ($file !== null && ! in_array((string) $file->getMimeType(), ['application/pdf', 'image/png', 'image/jpeg'], true)) {
            throw Errors::invalid('file', 'grievances.errors.file_type', 'mimes');
        }
        $days = $this->defenseDays($c, $notified);

        DB::transaction(function () use ($c, $method, $file, $notified, $days, $userId): void {
            $letter = $this->chargeLetter($c, $days);
            $doc = $this->archive->create(['category_id' => $this->category(), 'title' => (string) trans('grievances.discipline.charge_title', ['number' => $c->number]),
                'employment_id' => (string) $c->employment_id, 'subject_type' => self::SUBJECT, 'subject_id' => (string) $c->id, 'source' => 'generated',
                'status' => 'active', 'issued_on' => $notified, 'classification' => 'confidential', 'visible_to_employee' => true], $letter, 'imputacion-'.$c->number.'.pdf', 'application/pdf', $userId);
            $values = ['charge_document_id' => $doc, 'charge_notification_method' => $method];
            if ($method === 'e_signature') {
                $values['charge_signature_request_id'] = $this->signatures->sendForEmployeeAndRepresentative($doc, (string) trans('grievances.discipline.charge_title', ['number' => $c->number]), $userId);
                $this->move($c, DisciplinaryCaseStateMachine::NOTIFY_CHARGE, $values);
            } else {
                /** @var UploadedFile $file */
                $stored = $this->files->upload((string) $file->getContent(), 'cargo-imputacion-'.$c->number.'.'.($file->getClientOriginalExtension() ?: 'pdf'), (string) $file->getMimeType(), null, $userId, StoredFile::CLASSIFICATION_CONFIDENTIAL);
                $this->move($c, DisciplinaryCaseStateMachine::NOTIFY_CHARGE, $values + ['charge_receipt_file_id' => $stored->getKey()]);
                $this->openDefense($c, $notified, $days);
            }
            $this->event((string) $c->id, 'charge_letter', $notified, $userId, ['method' => $method], $doc);
            $this->audit->record('disciplinary_case.charge_notified', self::SUBJECT, (string) $c->id, null, ['method' => $method, 'notified_on' => $notified]);
        });

        return $this->present($this->row((string) $c->id), true);
    }

    /**
     * ME-38 · open_defense: el plazo corre desde la notificación (días naturales).
     */
    public function openDefense(stdClass $c, string $notified, int $days): void
    {
        $due = CarbonImmutable::parse($notified)->addDays($days)->toDateString();
        $this->move($c, DisciplinaryCaseStateMachine::OPEN_DEFENSE, ['charge_notified_on' => $notified, 'defense_due_on' => $due]);
        $users = $this->employeeUsers((string) $c->employment_id);
        if ($users !== []) {
            $this->notifier->notify('discipline.charge_notified', $users, ['case' => (string) $c->number, 'due_on' => $due], self::SUBJECT, (string) $c->id);
        }
    }

    /**
     * RRHH registra los descargos recibidos (o que no se presentaron al vencer el plazo).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function recordStatement(string $id, array $input, ?UploadedFile $file, string $userId): array
    {
        $c = $this->find($id, $userId);
        $this->assertCan($c, DisciplinaryCaseStateMachine::RECEIVE_DEFENSE);
        $today = $this->today((string) $c->employment_id);
        $none = filter_var($input['none_submitted'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($none) {
            if ($today <= (string) $c->defense_due_on) {
                throw Errors::invalid('none_submitted', 'grievances.discipline.defense_still_open', 'after');
            }
            DB::transaction(function () use ($c, $userId, $today): void {
                $this->move($c, DisciplinaryCaseStateMachine::RECEIVE_DEFENSE, ['defense_submitted_by' => 'none']);
                $this->event((string) $c->id, 'defense', $today, $userId, ['submitted' => false]);
                $this->audit->record('disciplinary_case.defense_not_submitted', self::SUBJECT, (string) $c->id, null, ['defense_due_on' => (string) $c->defense_due_on]);
            });

            return $this->present($this->row((string) $c->id), true);
        }
        $statement = Errors::text($input['statement'] ?? null, 50000);
        if ($statement === null && $file === null) {
            throw Errors::invalid('statement', 'grievances.discipline.statement_required', 'required');
        }
        $on = Errors::date($input['submitted_on'] ?? null) ?? $today;
        if ($on > $today || $on < (string) $c->charge_notified_on) {
            throw Errors::invalid('submitted_on', 'grievances.discipline.submitted_on', 'between');
        }
        $this->saveDefense($c, $statement, $file, $on, 'hr', $userId);

        return $this->present($this->row((string) $c->id), true);
    }

    /**
     * El trabajador presenta sus descargos dentro del plazo, desde el portal.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function submitOwnDefense(string $id, array $input, ?UploadedFile $file, string $userId): array
    {
        $c = $this->own($id, $userId);
        $this->assertCan($c, DisciplinaryCaseStateMachine::RECEIVE_DEFENSE);
        $today = $this->today((string) $c->employment_id);
        if ($today > (string) $c->defense_due_on) {
            throw Errors::invalid('statement', 'grievances.discipline.defense_closed', 'deadline');
        }
        $statement = Errors::text($input['statement'] ?? null, 50000);
        if ($statement === null) {
            throw Errors::invalid('statement', 'grievances.discipline.statement_required', 'required');
        }
        if ($file !== null && ! in_array((string) $file->getMimeType(), ['application/pdf', 'image/png', 'image/jpeg'], true)) {
            throw Errors::invalid('file', 'grievances.errors.file_type', 'mimes');
        }
        $this->saveDefense($c, $statement, $file, $today, 'employee', $userId);

        return $this->ownView($this->row((string) $c->id));
    }

    // ------------------------------------------------------------------ DIS-3 · Medidas

    /**
     * ME-38 · decide. Una persona con discipline.cases.resolve registra la medida con motivación.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function decide(string $id, array $input, string $userId): array
    {
        $c = $this->find($id, $userId);
        $this->assertCan($c, DisciplinaryCaseStateMachine::DECIDE);
        $kind = $input['measure'] ?? null;
        if (! in_array($kind, self::MEASURES, true)) {
            throw Errors::invalid('measure', 'grievances.discipline.measure', 'in');
        }
        $motivation = Errors::text($input['decision'] ?? null, 20000);
        if ($motivation === null) {
            throw Errors::invalid('decision', 'grievances.discipline.motivation_required', 'required');
        }
        // RN-DIS-03 · Suspensión o despido: decide alguien distinto de quien condujo el caso.
        if (in_array($kind, ['suspension', 'dismissal'], true) && $c->owner_user_id !== null && (string) $c->owner_user_id === $userId) {
            throw Errors::invalid('measure', 'grievances.discipline.same_person', 'different_decider');
        }
        $today = $this->today((string) $c->employment_id);
        $effective = Errors::date($input['effective_on'] ?? null) ?? $today;
        if ($effective < $today) {
            throw Errors::invalid('effective_on', 'grievances.discipline.effective_on', 'after_or_equal');
        }
        $days = null;
        if ($kind === 'suspension') {
            $days = filter_var($input['suspension_days'] ?? null, FILTER_VALIDATE_INT);
            if (! is_int($days) || $days < 1 || $days > 365) {
                throw Errors::invalid('suspension_days', 'grievances.discipline.suspension_days', 'min');
            }
        }
        $detail = Errors::text($input['detail'] ?? null, 5000);
        $months = $this->parameters->value(self::VALIDITY[$kind], $this->entityOf((string) $c->employment_id));
        $expires = is_numeric($months) ? CarbonImmutable::parse($effective)->addMonths((int) $months)->toDateString() : null;

        DB::transaction(function () use ($c, $kind, $motivation, $effective, $days, $detail, $expires, $userId, $today): void {
            $this->move($c, DisciplinaryCaseStateMachine::DECIDE, ['decided_on' => $today, 'decided_by_user_id' => $userId, 'decision_enc' => FieldCipher::encrypt($motivation)]);
            DB::table('disciplinary_sanctions')->insert(['tenant_id' => $c->tenant_id, 'disciplinary_case_id' => $c->id, 'employment_id' => $c->employment_id, 'kind' => $kind,
                'effective_on' => $effective, 'suspension_days' => $days, 'detail_enc' => $detail === null ? null : FieldCipher::encrypt($detail),
                'decided_by_user_id' => $userId, 'expires_on' => $expires]);
            $this->event((string) $c->id, 'decision', $today, $userId, ['measure' => $kind]);
            $this->audit->record('disciplinary_case.decided', self::SUBJECT, (string) $c->id, null, ['measure' => $kind, 'effective_on' => $effective, 'suspension_days' => $days]);
        });

        return $this->present($this->row((string) $c->id), true);
    }

    /**
     * ME-38 · notify_measure. Carta de la medida al legajo y sus efectos: suspensión → ausencia sin goce; despido →
     * evento para iniciar la salida con ese motivo.
     *
     * @return array<string, mixed>
     */
    public function notifyMeasure(string $id, string $userId): array
    {
        $c = $this->find($id, $userId);
        $this->assertCan($c, DisciplinaryCaseStateMachine::NOTIFY_MEASURE);
        $s = DB::table('disciplinary_sanctions')->where('disciplinary_case_id', $c->id)->orderByDesc('created_at')->first();
        if ($s === null) {
            throw Errors::invalid('measure', 'grievances.discipline.measure', 'required');
        }
        $today = $this->today((string) $c->employment_id);
        DB::transaction(function () use ($c, $s, $userId, $today): void {
            $pdf = $this->measureLetter($c, $s);
            $doc = $this->archive->create(['category_id' => $this->category(), 'title' => (string) trans('grievances.discipline.measure_title', ['number' => $c->number]),
                'employment_id' => (string) $c->employment_id, 'subject_type' => self::SUBJECT, 'subject_id' => (string) $c->id, 'source' => 'generated',
                'status' => 'active', 'issued_on' => $today, 'classification' => 'confidential', 'visible_to_employee' => true], $pdf, 'medida-'.$c->number.'.pdf', 'application/pdf', $userId);
            $absence = null;
            if ($s->kind === 'suspension') {
                $ends = CarbonImmutable::parse((string) $s->effective_on)->addDays(((int) $s->suspension_days) - 1)->toDateString();
                $absence = $this->suspensions->register((string) $c->employment_id, (string) $s->effective_on, $ends, (string) trans('grievances.discipline.absence_reason', ['number' => $c->number]), $pdf, 'medida-'.$c->number.'.pdf', $userId);
            }
            DB::table('disciplinary_sanctions')->where('id', $s->id)->update(['document_id' => $doc, 'absence_request_id' => $absence, 'notified_on' => $today, 'updated_at' => now()]);
            $this->move($c, DisciplinaryCaseStateMachine::NOTIFY_MEASURE, ['measure_notified_on' => $today]);
            $this->event((string) $c->id, 'decision', $today, $userId, ['notified' => (string) $s->kind], $doc);
            $payload = ['case_id' => (string) $c->id, 'employment_id' => (string) $c->employment_id, 'kind' => (string) $s->kind, 'effective_on' => (string) $s->effective_on];
            $this->outbox->record(DomainEventTypes::DISCIPLINARY_MEASURE_NOTIFIED, self::SUBJECT, (string) $c->id, $payload);
            if ($s->kind === 'dismissal') {
                $this->outbox->record(DomainEventTypes::DISCIPLINARY_DISMISSAL_DECIDED, self::SUBJECT, (string) $c->id, ['case_id' => (string) $c->id, 'employment_id' => (string) $c->employment_id, 'effective_on' => (string) $s->effective_on]);
            }
            $this->audit->record('disciplinary_case.measure_notified', self::SUBJECT, (string) $c->id, null, ['measure' => (string) $s->kind, 'absence_request_id' => $absence]);
            $to = array_values(array_unique(array_merge($this->employeeUsers((string) $c->employment_id), $c->reported_by_user_id === null ? [] : [(string) $c->reported_by_user_id])));
            if ($to !== []) {
                $this->notifier->notify('discipline.measure_notified', $to, ['case' => (string) $c->number], self::SUBJECT, (string) $c->id);
            }
        });

        return $this->present($this->row((string) $c->id), true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function archive(string $id, array $input, string $userId, bool $canResolve): array
    {
        $c = $this->find($id, $userId);
        $this->assertCan($c, DisciplinaryCaseStateMachine::ARCHIVE);
        // Archivar tras los descargos es decidir que no hay medida: exige discipline.cases.resolve.
        if ($c->status === 'under_review' && ! $canResolve) {
            throw Errors::forbidden('grievances.discipline.resolve_required');
        }
        $reason = Errors::text($input['reason'] ?? null, 5000);
        if ($reason === null) {
            throw Errors::invalid('reason', 'grievances.errors.reason_required', 'required');
        }
        $today = $this->today((string) $c->employment_id);
        DB::transaction(function () use ($c, $reason, $today, $userId): void {
            $this->move($c, DisciplinaryCaseStateMachine::ARCHIVE, ['archive_reason_enc' => FieldCipher::encrypt($reason), 'closed_on' => $today]);
            $this->event((string) $c->id, 'note', $today, $userId, ['archived' => true]);
            $this->audit->record('disciplinary_case.archived', self::SUBJECT, (string) $c->id, null, ['status' => 'dismissed']);
        });

        return $this->present($this->row((string) $c->id), true);
    }

    /**
     * @return array<string, mixed>
     */
    public function close(string $id, string $userId): array
    {
        $c = $this->find($id, $userId);
        $this->assertCan($c, DisciplinaryCaseStateMachine::CLOSE);
        $today = $this->today((string) $c->employment_id);
        DB::transaction(function () use ($c, $today, $userId): void {
            $this->move($c, DisciplinaryCaseStateMachine::CLOSE, ['closed_on' => $today]);
            $this->event((string) $c->id, 'note', $today, $userId, ['closed' => true]);
            $this->audit->record('disciplinary_case.closed', self::SUBJECT, (string) $c->id, null, ['status' => 'closed']);
        });

        return $this->present($this->row((string) $c->id), true);
    }

    // ------------------------------------------------------------------ Reporte del jefe y portal

    /**
     * RN-DIS-04 · El jefe ve solo lo que él reportó y, si se comunicó, la medida.
     *
     * @return list<array<string, mixed>>
     */
    public function myReports(string $userId): array
    {
        return array_values(DB::table('disciplinary_cases as c')->join('employments as e', 'e.id', '=', 'c.employment_id')->join('people as p', 'p.id', '=', 'e.person_id')
            ->whereNull('c.deleted_at')->where('c.reported_by_user_id', $userId)->orderByDesc('c.opened_on')
            ->get(['c.id', 'c.number', 'c.opened_on', 'c.status', 'c.incident_on', 'c.measure_notified_on', 'p.first_names', 'p.paternal_surname'])
            ->map(function (stdClass $r): array {
                $measure = $r->measure_notified_on === null ? null : DB::table('disciplinary_sanctions')->where('disciplinary_case_id', $r->id)->orderByDesc('created_at')->first(['kind', 'effective_on']);

                return ['id' => (string) $r->id, 'number' => (string) $r->number, 'employee_name' => trim($r->first_names.' '.$r->paternal_surname),
                    'reported_on' => (string) $r->opened_on, 'incident_on' => $r->incident_on,
                    'stage' => in_array($r->status, ['sanctioned', 'closed', 'dismissed'], true) ? 'finished' : 'in_progress',
                    'measure' => $measure === null ? null : ['kind' => (string) $measure->kind, 'effective_on' => (string) $measure->effective_on]];
            })->all());
    }

    /**
     * DIS-1 · El jefe reporta un hecho de alguien de su equipo; el caso queda abierto para RRHH.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function report(array $input, string $userId): array
    {
        $employment = Errors::uuid($input['employment_id'] ?? null);
        if ($employment === null || ! DB::table('employments')->where('id', $employment)->exists()) {
            throw Errors::invalid('employment_id', 'grievances.errors.employment', 'exists');
        }
        $this->assertInScope($employment, $userId, 'discipline.cases.report');
        $input['kind'] ??= 'misconduct';
        $case = $this->create($input, $userId, 'manager_report');
        $hr = PermissionHolders::of('discipline.cases.create');
        if ($hr !== []) {
            $this->notifier->notify('discipline.reported', $hr, ['case' => (string) $case['number']], self::SUBJECT, (string) $case['id']);
        }

        return ['id' => $case['id'], 'number' => $case['number'], 'reported_on' => $case['opened_on'], 'stage' => 'in_progress', 'measure' => null];
    }

    /**
     * DIS-2 · Imputaciones propias ya notificadas (lo abierto antes de notificar no se muestra).
     *
     * @return list<array<string, mixed>>
     */
    public function mine(string $userId): array
    {
        $employments = $this->ownEmployments($userId);
        if ($employments === []) {
            return [];
        }

        return array_values(DB::table('disciplinary_cases')->whereNull('deleted_at')->whereIn('employment_id', $employments)->whereNotNull('charge_notified_on')
            ->orderByDesc('charge_notified_on')->get()->map(fn (stdClass $c): array => $this->ownView($c))->all());
    }

    // ------------------------------------------------------------------ DIS-4 · Historial

    /**
     * RN-DIS-07 · Sanciones vigentes (cuentan para reincidencia) e históricas, y casos del colaborador.
     *
     * @return array<string, mixed>
     */
    public function history(string $employmentId, string $userId): array
    {
        $employmentId = Errors::uuid($employmentId) ?? '';
        if (! DB::table('employments')->where('id', $employmentId)->exists()) {
            throw Errors::notFound();
        }
        $this->assertInScope($employmentId, $userId, 'discipline.cases.view', true);
        $today = $this->today($employmentId);
        $sanctions = DB::table('disciplinary_sanctions as s')->join('disciplinary_cases as c', 'c.id', '=', 's.disciplinary_case_id')
            ->whereNull('c.deleted_at')->where('s.employment_id', $employmentId)->whereNotNull('s.notified_on')->orderByDesc('s.effective_on')
            ->get(['s.id', 's.kind', 's.effective_on', 's.suspension_days', 's.expires_on', 's.notified_on', 's.absence_request_id', 'c.id as case_id', 'c.number', 'c.disciplinary_fault_type_id'])
            ->map(function (stdClass $s) use ($today): array {
                $current = $s->expires_on === null || (string) $s->expires_on >= $today;

                return ['id' => (string) $s->id, 'case_id' => (string) $s->case_id, 'case_number' => (string) $s->number, 'kind' => (string) $s->kind,
                    'effective_on' => (string) $s->effective_on, 'suspension_days' => $s->suspension_days === null ? null : (int) $s->suspension_days,
                    'expires_on' => $s->expires_on, 'notified_on' => (string) $s->notified_on, 'absence_request_id' => $s->absence_request_id,
                    'fault_type_id' => $s->disciplinary_fault_type_id, 'validity' => $current ? 'current' : 'historical'];
            })->values()->all();
        $current = array_values(array_filter($sanctions, fn (array $s): bool => $s['validity'] === 'current'));
        $byType = [];
        foreach ($current as $s) {
            if ($s['fault_type_id'] !== null) {
                $byType[$s['fault_type_id']] = ($byType[$s['fault_type_id']] ?? 0) + 1;
            }
        }
        $cases = DB::table('disciplinary_cases')->whereNull('deleted_at')->where('employment_id', $employmentId)->orderByDesc('opened_on')
            ->get(['id', 'number', 'status', 'opened_on', 'closed_on', 'kind', 'origin'])
            ->map(fn (stdClass $c): array => ['id' => (string) $c->id, 'number' => (string) $c->number, 'status' => (string) $c->status, 'kind' => (string) $c->kind,
                'origin' => (string) $c->origin, 'opened_on' => (string) $c->opened_on, 'closed_on' => $c->closed_on])->values()->all();

        return [
            'employment_id' => $employmentId,
            'sanctions' => $sanctions,
            'cases' => $cases,
            'current_sanctions' => count($current),
            'recurrence' => count($current) > 1,
            'recurrence_by_fault_type' => array_map(fn (string $k, int $n): array => ['fault_type_id' => $k, 'current_sanctions' => $n], array_keys($byType), array_values($byType)),
        ];
    }

    // ------------------------------------------------------------------ Barrido diario

    /**
     * Firma de la imputación (abre descargos), aviso previo al vencimiento y vencimiento sin descargos.
     *
     * @return array{opened: int, reminded: int, expired: int}
     */
    public function sweep(): array
    {
        $out = ['opened' => 0, 'reminded' => 0, 'expired' => 0];
        $pending = DB::table('disciplinary_cases')->whereNull('deleted_at')->where('status', 'charges_notified')->whereNotNull('charge_signature_request_id')->get();
        $progress = $pending->isEmpty() ? [] : $this->signatures->progress(array_values($pending->pluck('charge_signature_request_id')->map(fn ($v) => (string) $v)->all()));
        foreach ($pending as $c) {
            $p = $progress[(string) $c->charge_signature_request_id] ?? null;
            if ($p !== null && ($p['signed'] >= 1 || $p['status'] === 'completed')) {
                $today = $this->today((string) $c->employment_id);
                DB::transaction(fn () => $this->openDefense($c, $today, $this->defenseDays($c, $today)));
                $out['opened']++;
            }
        }
        foreach (DB::table('disciplinary_cases')->whereNull('deleted_at')->where('status', 'awaiting_defense')->get() as $c) {
            $today = $this->today((string) $c->employment_id);
            $before = $this->parameters->value('disciplina.aviso_descargos_dias_antes', $this->entityOf((string) $c->employment_id));
            $remindOn = CarbonImmutable::parse((string) $c->defense_due_on)->subDays(is_numeric($before) ? (int) $before : 1)->toDateString();
            if ($c->defense_reminder_sent_on === null && $today >= $remindOn && $today <= (string) $c->defense_due_on) {
                $to = array_values(array_unique(array_merge($this->employeeUsers((string) $c->employment_id), $c->owner_user_id === null ? [] : [(string) $c->owner_user_id])));
                if ($to !== []) {
                    $this->notifier->notify('discipline.defense_reminder', $to, ['case' => (string) $c->number, 'due_on' => (string) $c->defense_due_on], self::SUBJECT, (string) $c->id);
                }
                DB::table('disciplinary_cases')->where('id', $c->id)->update(['defense_reminder_sent_on' => $today]);
                $out['reminded']++;
            }
            if ($today > (string) $c->defense_due_on) {
                DB::transaction(function () use ($c, $today): void {
                    $this->move($c, DisciplinaryCaseStateMachine::RECEIVE_DEFENSE, ['defense_submitted_by' => 'none']);
                    $this->event((string) $c->id, 'defense', $today, null, ['submitted' => false, 'expired' => true]);
                });
                $out['expired']++;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ Apoyo

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, ?stdClass $current): array
    {
        $out = [];
        if ($current === null || array_key_exists('kind', $input)) {
            $kind = $input['kind'] ?? null;
            if (! in_array($kind, ['misconduct', 'performance', 'attendance', 'policy_violation', 'other'], true)) {
                throw Errors::invalid('kind', 'grievances.discipline.kind', 'in');
            }
            $out['kind'] = $kind;
        }
        if ($current === null || array_key_exists('facts', $input)) {
            $facts = Errors::text($input['facts'] ?? null, 20000);
            if ($facts === null) {
                throw Errors::invalid('facts', 'grievances.discipline.facts_required', 'required');
            }
            $out['summary_enc'] = FieldCipher::encrypt($facts);
        }
        if (array_key_exists('fault_type_id', $input)) {
            $type = $input['fault_type_id'] === null ? null : DB::table('disciplinary_fault_types')->where('id', Errors::uuid($input['fault_type_id']) ?? '')->whereNull('deleted_at')->where('is_active', true)->first();
            if ($input['fault_type_id'] !== null && $type === null) {
                throw Errors::invalid('fault_type_id', 'grievances.discipline.fault_type', 'exists');
            }
            $out['disciplinary_fault_type_id'] = $type?->id;
            if ($type !== null) {
                $out['severity'] = $input['severity'] ?? $type->severity;
                $out['internal_rule_reference'] = Errors::text($input['internal_rule_reference'] ?? null, 500) ?? $type->internal_rule_reference;
            }
        }
        if (array_key_exists('severity', $input) && ! isset($out['severity'])) {
            $out['severity'] = $input['severity'];
        }
        if (isset($out['severity']) && ! in_array($out['severity'], ['minor', 'serious', 'very_serious'], true)) {
            throw Errors::invalid('severity', 'grievances.discipline.severity', 'in');
        }
        if (array_key_exists('internal_rule_reference', $input) && ! isset($out['internal_rule_reference'])) {
            $out['internal_rule_reference'] = Errors::text($input['internal_rule_reference'], 500);
        }
        if (array_key_exists('incident_on', $input)) {
            $d = $input['incident_on'] === null ? null : Errors::date($input['incident_on']);
            if ($input['incident_on'] !== null && ($d === null || $d > LocalDate::string())) {
                throw Errors::invalid('incident_on', 'grievances.discipline.incident_on', 'date');
            }
            $out['incident_on'] = $d;
        }
        if (array_key_exists('owner_user_id', $input)) {
            $owner = $input['owner_user_id'] === null ? null : Errors::uuid($input['owner_user_id']);
            if ($input['owner_user_id'] !== null && ($owner === null || ! PermissionHolders::has($owner, 'discipline.cases.update'))) {
                throw Errors::invalid('owner_user_id', 'grievances.discipline.owner', 'exists');
            }
            $out['owner_user_id'] = $owner;
        }

        return $out;
    }

    /**
     * RN-DIS-02 · Días de descargos: los del tipo de falta; si no, el parámetro legal según la gravedad.
     */
    private function defenseDays(stdClass $c, string $on): int
    {
        if ($c->disciplinary_fault_type_id !== null) {
            $days = DB::table('disciplinary_fault_types')->where('id', $c->disciplinary_fault_type_id)->value('defense_days');
            if (is_numeric($days) && (int) $days > 0) {
                return (int) $days;
            }
        }
        $code = in_array($c->severity, ['serious', 'very_serious'], true) ? 'disciplina_descargos_falta_grave_dias' : 'disciplina_descargos_falta_leve_dias';
        $country = (string) (DB::table('legal_entities')->where('id', $this->entityOf((string) $c->employment_id))->value('country_code') ?? CountryPackData::tenantCountry());
        $value = $this->legal->at($country, $code, $on);
        if ($value === null || ! is_numeric($value['value'])) {
            throw Errors::invalid('fault_type_id', 'grievances.discipline.defense_days_missing', 'defense_days');
        }

        return (int) $value['value'];
    }

    private function saveDefense(stdClass $c, ?string $statement, ?UploadedFile $file, string $on, string $by, string $userId): void
    {
        DB::transaction(function () use ($c, $statement, $file, $on, $by, $userId): void {
            $fileId = null;
            if ($file !== null) {
                $fileId = $this->files->upload((string) $file->getContent(), 'descargos-'.$c->number.'.'.($file->getClientOriginalExtension() ?: 'pdf'), (string) $file->getMimeType(), null, $userId, StoredFile::CLASSIFICATION_CONFIDENTIAL)->getKey();
            }
            $this->move($c, DisciplinaryCaseStateMachine::RECEIVE_DEFENSE, ['defense_submitted_on' => $on, 'defense_enc' => $statement === null ? null : FieldCipher::encrypt($statement),
                'defense_file_id' => $fileId, 'defense_submitted_by' => $by]);
            $this->event((string) $c->id, 'defense', $on, $userId, ['submitted' => true, 'by' => $by]);
            $this->audit->record('disciplinary_case.defense_received', self::SUBJECT, (string) $c->id, null, ['defense_submitted_on' => $on, 'by' => $by]);
            if ($c->owner_user_id !== null && $by === 'employee') {
                $this->notifier->notify('discipline.defense_received', [(string) $c->owner_user_id], ['case' => (string) $c->number], self::SUBJECT, (string) $c->id);
            }
        });
    }

    private function chargeLetter(stdClass $c, int $days): string
    {
        $type = $c->disciplinary_fault_type_id === null ? null : DB::table('disciplinary_fault_types')->where('id', $c->disciplinary_fault_type_id)->first(['name', 'internal_rule_reference']);
        $body = implode("\n\n", [
            (string) trans('grievances.discipline.letter_to', ['name' => $this->employeeName((string) $c->employment_id)]),
            (string) trans('grievances.discipline.letter_facts', ['facts' => FieldCipher::decrypt((string) $c->summary_enc), 'date' => (string) ($c->incident_on ?? $c->opened_on)]),
            (string) trans('grievances.discipline.letter_rule', ['rule' => (string) ($c->internal_rule_reference ?? $type->internal_rule_reference ?? ''), 'fault' => (string) ($type->name ?? '')]),
            (string) trans('grievances.discipline.letter_defense', ['days' => $days]),
        ]);

        return SimplePdf::render((string) trans('grievances.discipline.charge_title', ['number' => $c->number]), $body, (string) trans('grievances.discipline.letter_footer'));
    }

    private function measureLetter(stdClass $c, stdClass $s): string
    {
        $body = implode("\n\n", array_filter([
            (string) trans('grievances.discipline.letter_to', ['name' => $this->employeeName((string) $c->employment_id)]),
            (string) trans('grievances.discipline.letter_measure', ['measure' => trans('grievances.discipline.measures.'.$s->kind), 'date' => (string) $s->effective_on]),
            $s->kind === 'suspension' ? (string) trans('grievances.discipline.letter_suspension', ['days' => (int) $s->suspension_days]) : null,
            (string) trans('grievances.discipline.letter_motivation', ['text' => $c->decision_enc === null ? '' : FieldCipher::decrypt((string) $c->decision_enc)]),
        ]));

        return SimplePdf::render((string) trans('grievances.discipline.measure_title', ['number' => $c->number]), $body, (string) trans('grievances.discipline.letter_footer'));
    }

    /**
     * @return array<string, mixed>
     */
    public function present(stdClass $c, bool $full): array
    {
        $type = $c->disciplinary_fault_type_id === null ? null : DB::table('disciplinary_fault_types')->where('id', $c->disciplinary_fault_type_id)->value('name');
        $out = [
            'id' => (string) $c->id, 'number' => (string) $c->number, 'employment_id' => (string) $c->employment_id, 'employee_name' => $this->employeeName((string) $c->employment_id),
            'kind' => (string) $c->kind, 'fault_type_id' => $c->disciplinary_fault_type_id, 'fault_type_name' => $type, 'severity' => $c->severity,
            'internal_rule_reference' => $c->internal_rule_reference, 'incident_on' => $c->incident_on, 'opened_on' => (string) $c->opened_on, 'origin' => (string) $c->origin,
            'status' => (string) $c->status, 'owner_user_id' => $c->owner_user_id, 'charge_notified_on' => $c->charge_notified_on,
            'charge_notification_method' => $c->charge_notification_method, 'charge_document_id' => $c->charge_document_id, 'defense_due_on' => $c->defense_due_on,
            'defense_submitted_on' => $c->defense_submitted_on, 'defense_submitted_by' => $c->defense_submitted_by, 'decided_on' => $c->decided_on,
            'measure_notified_on' => $c->measure_notified_on, 'closed_on' => $c->closed_on,
            'facts' => FieldCipher::decrypt((string) $c->summary_enc),
            'allowed_actions' => array_map(fn (string $a): string => str_replace('_', '-', $a), $this->machine->allowedActions((string) $c->status)),
            'created_at' => (string) $c->created_at, 'updated_at' => (string) $c->updated_at,
        ];
        if ($full) {
            $s = DB::table('disciplinary_sanctions')->where('disciplinary_case_id', $c->id)->orderByDesc('created_at')->first();
            $out += [
                'source_conclusion' => $c->source_conclusion_enc === null ? null : FieldCipher::decrypt((string) $c->source_conclusion_enc),
                'statement' => $c->defense_enc === null ? null : FieldCipher::decrypt((string) $c->defense_enc),
                'decision' => $c->decision_enc === null ? null : FieldCipher::decrypt((string) $c->decision_enc),
                'measure' => $s === null ? null : ['id' => (string) $s->id, 'kind' => (string) $s->kind, 'effective_on' => (string) $s->effective_on,
                    'suspension_days' => $s->suspension_days === null ? null : (int) $s->suspension_days, 'expires_on' => $s->expires_on, 'notified_on' => $s->notified_on,
                    'document_id' => $s->document_id, 'absence_request_id' => $s->absence_request_id, 'detail' => $s->detail_enc === null ? null : FieldCipher::decrypt((string) $s->detail_enc)],
                'events' => DB::table('disciplinary_case_events as ev')->leftJoin('users as u', 'u.id', '=', 'ev.author_user_id')->where('ev.disciplinary_case_id', $c->id)
                    ->orderBy('ev.occurred_on')->orderBy('ev.created_at')->get(['ev.kind', 'ev.occurred_on', 'ev.detail_enc', 'ev.document_id', 'u.display_name'])
                    ->map(fn (stdClass $e): array => ['kind' => (string) $e->kind, 'on' => (string) $e->occurred_on, 'by' => $e->display_name, 'document_id' => $e->document_id,
                        'detail' => $e->detail_enc === null ? null : json_decode(FieldCipher::decrypt((string) $e->detail_enc), true)])->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function ownView(stdClass $c): array
    {
        $s = $c->measure_notified_on === null ? null : DB::table('disciplinary_sanctions')->where('disciplinary_case_id', $c->id)->orderByDesc('created_at')->first();

        return ['id' => (string) $c->id, 'number' => (string) $c->number, 'status' => (string) $c->status, 'charge_notified_on' => $c->charge_notified_on,
            'defense_due_on' => $c->defense_due_on, 'defense_submitted_on' => $c->defense_submitted_on, 'charge_document_id' => $c->charge_document_id,
            'facts' => FieldCipher::decrypt((string) $c->summary_enc), 'internal_rule_reference' => $c->internal_rule_reference,
            'can_submit_defense' => $c->status === 'awaiting_defense' && (string) $c->defense_due_on >= $this->today((string) $c->employment_id),
            'measure' => $s === null ? null : ['kind' => (string) $s->kind, 'effective_on' => (string) $s->effective_on, 'suspension_days' => $s->suspension_days === null ? null : (int) $s->suspension_days]];
    }

    private function find(string $id, string $userId): stdClass
    {
        $q = DB::table('disciplinary_cases')->where('id', Errors::uuid($id) ?? '')->whereNull('deleted_at');
        $this->scoped($q, $userId, 'discipline.cases.view');
        $c = $q->lockForUpdate()->first();
        if ($c === null) {
            throw Errors::notFound();
        }

        return $c;
    }

    private function own(string $id, string $userId): stdClass
    {
        $c = DB::table('disciplinary_cases')->where('id', Errors::uuid($id) ?? '')->whereNull('deleted_at')->whereNotNull('charge_notified_on')
            ->whereIn('employment_id', $this->ownEmployments($userId) ?: ['00000000-0000-0000-0000-000000000000'])->lockForUpdate()->first();
        if ($c === null) {
            throw Errors::notFound();
        }

        return $c;
    }

    private function row(string $id): stdClass
    {
        /** @var stdClass $c */
        $c = DB::table('disciplinary_cases')->where('id', $id)->first();

        return $c;
    }

    private function scoped(Builder $q, string $userId, string $permission): void
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope !== null) {
            [$sql, $bindings] = $scope;
            $q->whereRaw("employment_id IN ({$sql})", $bindings);
        }
    }

    private function assertInScope(string $employmentId, string $userId, string $permission, bool $notFound = false): void
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return;
        }
        [$sql, $bindings] = $scope;
        if (! DB::table('employments')->where('id', $employmentId)->whereRaw("id IN ({$sql})", $bindings)->exists()) {
            throw $notFound ? Errors::notFound() : Errors::invalid('employment_id', 'grievances.discipline.out_of_scope', 'scope');
        }
    }

    private function assertCan(stdClass $c, string $action): void
    {
        if (! $this->machine->can((string) $c->status, $action)) {
            throw Errors::transition((string) $c->status, array_values(array_map(fn (string $a): string => str_replace('_', '-', $a), $this->machine->allowedActions((string) $c->status))), 'grievances.discipline.transition');
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function move(stdClass $c, string $action, array $extra): void
    {
        try {
            $to = $this->machine->getNextState((string) $c->status, $action);
        } catch (InvalidTransitionException) {
            throw Errors::transition((string) $c->status, array_values($this->machine->allowedActions((string) $c->status)), 'grievances.discipline.transition');
        }
        DB::table('disciplinary_cases')->where('id', $c->id)->update(['status' => $to, 'lock_version' => DB::raw('lock_version + 1'), 'updated_at' => now()] + $extra);
        $c->status = $to;
        foreach ($extra as $k => $v) {
            $c->{$k} = $v;
        }
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function event(string $caseId, string $kind, string $on, ?string $userId, array $detail, ?string $documentId = null): void
    {
        DB::table('disciplinary_case_events')->insert(['tenant_id' => TenancyScope::requireTenant(), 'disciplinary_case_id' => $caseId, 'kind' => $kind,
            'occurred_on' => $on, 'detail_enc' => FieldCipher::encrypt((string) json_encode($detail, JSON_THROW_ON_ERROR)), 'document_id' => $documentId, 'author_user_id' => $userId]);
    }

    private function category(): string
    {
        return $this->archive->category('disciplinary', (string) trans('grievances.discipline.category'), 'discipline.cases.view');
    }

    private function nextNumber(string $today): string
    {
        $year = substr($today, 0, 4);
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['disciplinary_cases:'.TenancyScope::requireTenant()]);
        $last = DB::table('disciplinary_cases')->where('number', 'like', "DIS-{$year}-%")->orderByDesc('number')->value('number');
        $n = is_string($last) ? ((int) substr($last, 9)) + 1 : 1;

        return sprintf('DIS-%s-%04d', $year, $n);
    }

    private function employeeName(string $employmentId): string
    {
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)->first(['p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return $p === null ? '' : trim($p->first_names.' '.$p->paternal_surname.' '.($p->maternal_surname ?? ''));
    }

    /**
     * @return list<string>
     */
    private function employeeUsers(string $employmentId): array
    {
        $person = DB::table('employments')->where('id', $employmentId)->value('person_id');

        return array_values($person === null ? [] : DB::table('users')->where('person_id', $person)->whereNull('deleted_at')->pluck('id')->map(fn ($id) => (string) $id)->all());
    }

    /**
     * @return list<string>
     */
    private function ownEmployments(string $userId): array
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');

        return array_values($person === null ? [] : DB::table('employments')->where('person_id', $person)->pluck('id')->map(fn ($id) => (string) $id)->all());
    }

    private function entityOf(string $employmentId): ?string
    {
        $e = DB::table('employments')->where('id', $employmentId)->value('legal_entity_id');

        return $e === null ? null : (string) $e;
    }

    private function today(string $employmentId): string
    {
        return Today::for($this->entityOf($employmentId));
    }
}
