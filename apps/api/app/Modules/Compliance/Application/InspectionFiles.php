<?php

namespace App\Modules\Compliance\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Files\FileService;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use ZipArchive;

/**
 * CUM-6 · Expediente de inspección SUNAFIL (E-02). Se pide para uno o varios trabajadores y un rango de fechas en una
 * sola acción; se arma en segundo plano (evento inspection_file.requested) con los permisos de quien lo pidió: una
 * sección que esa persona no puede ver no entra y queda anotada como retenida (no se enmascara en el paquete).
 *
 * Piezas por sección: contratos, boletas y su constancia de entrega, registro de asistencia por mes, documentos de SST
 * del legajo, constancias de depósito de CTS y pólizas que lo cubren. Lo que debería existir y no está (una boleta del
 * mes, un mes sin registro de asistencia, un contrato sin documento) queda como faltante. El paquete lleva un índice
 * con la fecha y la huella SHA-256 de cada pieza; la generación se asienta en el libro con la huella del manifiesto.
 */
final class InspectionFiles
{
    public const MAX_EMPLOYMENTS = 200;

    public function __construct(
        private readonly ComplianceAccess $access,
        private readonly ComplianceLedger $ledger,
        private readonly PermissionResolver $permissions,
        private readonly FileService $files,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = $this->base()->whereIn('d.legal_entity_id', $this->access->entities($userId, 'compliance.inspection_files.view') ?: ['00000000-0000-0000-0000-000000000000']);
        if (is_string($filters['legal_entity_id'] ?? null) && $filters['legal_entity_id'] !== '') {
            $q->where('d.legal_entity_id', $filters['legal_entity_id']);
        }

        return array_values($q->orderByDesc('d.created_at')->get()->map(fn (\stdClass $d): array => $this->present($d, false))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        return $this->present($this->find($userId, $id, 'compliance.inspection_files.view'), true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, array $input): array
    {
        $ids = $input['employment_ids'] ?? (isset($input['employment_id']) ? [$input['employment_id']] : null);
        if (! is_array($ids) || $ids === [] || count($ids) > self::MAX_EMPLOYMENTS) {
            throw ComplianceAccess::invalid('employment_ids', (string) trans('compliance.errors.employments', ['max' => self::MAX_EMPLOYMENTS]));
        }
        $ids = array_values(array_unique(array_filter($ids, 'is_string')));
        $from = $this->date($input['period_from'] ?? null, 'period_from');
        $to = $this->date($input['period_to'] ?? null, 'period_to');
        if ($to < $from || CarbonImmutable::parse($from)->diffInMonths(CarbonImmutable::parse($to)) > 72) {
            throw ComplianceAccess::invalid('period_to', (string) trans('compliance.errors.period_range'));
        }
        $employments = DB::table('employments')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'legal_entity_id']);
        $entities = $employments->pluck('legal_entity_id')->unique()->values();
        if ($employments->count() !== count($ids) || $entities->count() !== 1) {
            throw ComplianceAccess::invalid('employment_ids', (string) trans('compliance.errors.employments_entity'));
        }
        $entity = (string) $entities->first();
        if (! $this->access->reachesEntity($userId, 'compliance.inspection_files.create', $entity)) {
            throw ComplianceAccess::notFound();
        }
        if (! $this->access->reachesEmployments($userId, 'compliance.inspection_files.create', $ids)) {
            throw ComplianceAccess::notFound();
        }
        $title = is_string($input['title'] ?? null) && trim($input['title']) !== '' ? mb_substr(trim($input['title']), 0, 200)
            : (string) trans('compliance.inspection.default_title', ['from' => $from, 'to' => $to]);
        $caseId = is_string($input['inspection_case_id'] ?? null) ? $input['inspection_case_id'] : null;

        $id = DB::transaction(function () use ($userId, $entity, $ids, $from, $to, $title, $caseId): string {
            $id = (string) DB::table('inspection_dossiers')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $entity,
                'inspection_case_id' => $caseId, 'title' => $title, 'period_from' => $from, 'period_to' => $to, 'status' => 'building',
                'dossier_scope' => json_encode(['employment_ids' => $ids]), 'generated_by_user_id' => $userId]);
            $this->outbox->record(DomainEventTypes::INSPECTION_FILE_REQUESTED, 'inspection_file', $id, ['inspection_file_id' => $id, 'requested_by_user_id' => $userId]);
            $this->audit->record('compliance.inspection_file_requested', 'InspectionFile', $id, null, ['employment_ids' => $ids, 'period_from' => $from, 'period_to' => $to]);

            return $id;
        });

        return $this->show($userId, $id);
    }

    /**
     * Arma el expediente (segundo plano). Idempotente: solo toma expedientes en construcción.
     */
    public function build(string $id): void
    {
        $d = DB::table('inspection_dossiers')->where('id', $id)->first();
        if ($d === null || (string) $d->status !== 'building') {
            return;
        }
        $userId = (string) $d->generated_by_user_id;
        $perms = $this->permissions->for($userId);
        $scope = json_decode((string) $d->dossier_scope, true);
        $ids = is_array($scope) && is_array($scope['employment_ids'] ?? null) ? $scope['employment_ids'] : [];
        $from = (string) $d->period_from;
        $to = (string) $d->period_to;
        $sections = [
            'contracts' => $perms->has('contracts.contracts.view'),
            'payslips' => $perms->has('payroll.payslips.view'),
            'certificates' => $perms->has('payroll.payslips.view'),
            'attendance' => $perms->has('time.attendance_days.view'),
            'safety' => $perms->has('documents.documents.view'),
            'insurance' => $perms->has('documents.documents.view'),
        ];
        try {
            $pieces = [];
            foreach ($ids as $employmentId) {
                $pieces = array_merge($pieces, $this->collect((string) $employmentId, $from, $to, $sections));
            }
            $this->package($d, $pieces, array_keys(array_filter($sections, fn (bool $v): bool => ! $v)), $userId);
        } catch (\Throwable $e) {
            report($e);
            DB::table('inspection_dossiers')->where('id', $id)->update(['status' => 'failed']);
        }
    }

    /** @return array{url: string, expires_in: int} */
    public function download(string $userId, string $id): array
    {
        $d = $this->find($userId, $id, 'compliance.inspection_files.view');
        if ($d->stored_file_id === null || ! in_array((string) $d->status, ['ready', 'exported'], true)) {
            throw ComplianceAccess::conflict('inspection_file_not_ready', (string) trans('compliance.errors.inspection_not_ready'));
        }
        $ttl = (int) config('files.signed_url_ttl_seconds', 300);
        $url = $this->files->getSignedUrl((string) $d->stored_file_id, TenancyScope::requireTenant(), $userId, $ttl);
        if ((string) $d->status === 'ready') {
            DB::table('inspection_dossiers')->where('id', $id)->update(['status' => 'exported']);
        }

        return ['url' => $url, 'expires_in' => $ttl];
    }

    /**
     * @param  array<string, bool>  $sections
     * @return list<array<string, mixed>>
     */
    private function collect(string $employmentId, string $from, string $to, array $sections): array
    {
        $e = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)
            ->first(['e.id', 'e.hire_date', 'e.termination_date', 'p.first_names', 'p.paternal_surname']);
        if ($e === null) {
            return [];
        }
        $name = trim(((string) $e->first_names).' '.((string) $e->paternal_surname));
        $start = max($from, (string) $e->hire_date);
        $end = min($to, (string) ($e->termination_date ?? $to), LocalDate::string());
        $months = [];
        for ($m = CarbonImmutable::parse($start)->startOfMonth(); $start <= $end && $m->toDateString() <= $end; $m = $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }
        $out = [];
        $piece = fn (string $section, ?string $documentId, ?string $sourceType, ?string $sourceId, ?string $period, ?string $date, string $title, bool $missing = false, ?string $content = null): array => [
            'employment_id' => $employmentId, 'person' => $name, 'section' => $section, 'document_id' => $documentId, 'source_type' => $sourceType,
            'source_id' => $sourceId, 'period_code' => $period, 'date' => $date, 'title' => $title, 'is_missing' => $missing, 'content' => $content];

        if ($sections['contracts']) {
            $contracts = DB::table('contracts')->where('employment_id', $employmentId)->whereNull('deleted_at')->where('valid_from', '<=', $to)
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))->orderBy('valid_from')->get(['id', 'number', 'document_id', 'valid_from']);
            foreach ($contracts as $c) {
                $out[] = $piece('contracts', $c->document_id, 'contract', (string) $c->id, null, (string) $c->valid_from,
                    (string) trans('compliance.inspection.contract', ['number' => (string) ($c->number ?? '')]), $c->document_id === null);
            }
            if ($contracts->isEmpty()) {
                $out[] = $piece('contracts', null, 'contract', null, null, null, (string) trans('compliance.inspection.no_contract'), true);
            }
        }
        if ($sections['payslips']) {
            $slips = DB::table('payslips as s')->join('payroll_periods as pp', 'pp.id', '=', 's.payroll_period_id')->where('s.employment_id', $employmentId)
                ->where('s.status', '<>', 'voided')->where('pp.ends_on', '>=', $from)->where('pp.starts_on', '<=', $to)
                ->orderBy('pp.starts_on')->get(['s.id', 's.number', 's.document_id', 's.kind', 'pp.starts_on', 'pp.payment_date']);
            $covered = [];
            foreach ($slips as $s) {
                $period = substr((string) $s->starts_on, 0, 7);
                if ($s->kind === 'regular') {
                    $covered[$period] = true;
                }
                $out[] = $piece('payslips', $s->document_id, 'payslip', (string) $s->id, $period, (string) ($s->payment_date ?? $s->starts_on),
                    (string) trans('compliance.inspection.payslip', ['number' => (string) $s->number]), $s->document_id === null);
                if ($sections['certificates']) {
                    $delivery = DB::table('payslip_deliveries')->where('payslip_id', $s->id)->first(['id', 'status', 'published_at', 'acknowledged_at', 'evidence_document_id', 'channel']);
                    $out[] = $delivery === null
                        ? $piece('certificates', null, 'payslip_delivery', null, $period, null, (string) trans('compliance.inspection.delivery_missing', ['number' => (string) $s->number]), true)
                        : $piece('certificates', $delivery->evidence_document_id, 'payslip_delivery', (string) $delivery->id, $period,
                            substr((string) ($delivery->acknowledged_at ?? $delivery->published_at ?? ''), 0, 10) ?: null,
                            (string) trans('compliance.inspection.delivery', ['number' => (string) $s->number, 'status' => (string) $delivery->status]), false,
                            $delivery->evidence_document_id === null ? json_encode(['payslip' => (string) $s->number, 'channel' => $delivery->channel, 'status' => $delivery->status,
                                'published_at' => $delivery->published_at, 'acknowledged_at' => $delivery->acknowledged_at], JSON_UNESCAPED_UNICODE) ?: null : null);
                }
            }
            foreach ($months as $month) {
                if (! isset($covered[$month])) {
                    $out[] = $piece('payslips', null, 'payslip', null, $month, null, (string) trans('compliance.inspection.payslip_missing', ['period' => $month]), true);
                }
            }
            if ($sections['certificates']) {
                foreach (DB::table('cts_deposits')->where('employment_id', $employmentId)->whereBetween('due_on', [$from, $to])->get(['id', 'period_code', 'deposited_on', 'statement_document_id', 'status']) as $c) {
                    $out[] = $piece('certificates', $c->statement_document_id, 'cts_deposit', (string) $c->id, (string) $c->period_code, $c->deposited_on,
                        (string) trans('compliance.inspection.cts', ['period' => (string) $c->period_code]), $c->deposited_on === null);
                }
            }
        }
        if ($sections['attendance']) {
            foreach ($months as $month) {
                $start = $month.'-01';
                $days = DB::table('attendance_days')->where('employment_id', $employmentId)->whereBetween('work_date', [$start, CarbonImmutable::parse($start)->endOfMonth()->toDateString()])
                    ->orderBy('work_date')->get(['work_date', 'status', 'first_in_at', 'last_out_at', 'worked_minutes', 'overtime_minutes']);
                $csv = "fecha,estado,ingreso,salida,minutos_trabajados,minutos_sobretiempo\n";
                foreach ($days as $a) {
                    $csv .= implode(',', [(string) $a->work_date, (string) $a->status, (string) $a->first_in_at, (string) $a->last_out_at, (string) $a->worked_minutes, (string) $a->overtime_minutes])."\n";
                }
                $out[] = $piece('attendance', null, 'attendance_month', null, $month, $days->isEmpty() ? null : (string) $days->last()->work_date,
                    (string) trans('compliance.inspection.attendance', ['period' => $month]), $days->isEmpty(), $days->isEmpty() ? null : $csv);
            }
        }
        if ($sections['safety']) {
            $docs = DB::table('documents as d')->join('document_categories as c', 'c.id', '=', 'd.document_category_id')->where('d.employment_id', $employmentId)
                ->whereNull('d.deleted_at')->where(fn ($q) => $q->where('c.code', 'like', 'sst%')->orWhere('c.code', 'like', 'epp%')->orWhere('d.subject_type', 'like', 'sst%'))
                ->where(fn ($q) => $q->whereNull('d.issued_on')->orWhereBetween('d.issued_on', [$from, $to]))->get(['d.id', 'd.title', 'd.issued_on']);
            foreach ($docs as $doc) {
                $out[] = $piece('safety', (string) $doc->id, 'document', (string) $doc->id, null, $doc->issued_on, (string) $doc->title);
            }
        }
        if ($sections['insurance']) {
            foreach (DB::table('insurance_policy_members as m')->join('insurance_policies as p', 'p.id', '=', 'm.insurance_policy_id')->where('m.employment_id', $employmentId)
                ->where('m.covered_from', '<=', $to)->where(fn ($q) => $q->whereNull('m.covered_to')->orWhere('m.covered_to', '>=', $from))
                ->get(['m.id', 'm.covered_from', 'p.kind', 'p.policy_number', 'p.document_id']) as $m) {
                $out[] = $piece('insurance', $m->document_id, 'insurance_policy_member', (string) $m->id, null, (string) $m->covered_from,
                    (string) trans('compliance.inspection.insurance', ['kind' => (string) trans('compliance.policy_kinds.'.$m->kind), 'number' => (string) $m->policy_number]));
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $pieces
     * @param  list<string>  $withheld
     */
    private function package(\stdClass $d, array $pieces, array $withheld, string $userId): void
    {
        $tenant = TenancyScope::requireTenant();
        $tmp = (string) tempnam(sys_get_temp_dir(), 'exp');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $index = [];
        $n = 0;
        foreach ($pieces as &$p) {
            $n++;
            $contents = null;
            $ext = 'pdf';
            if (! $p['is_missing'] && $p['document_id'] !== null) {
                $file = DB::table('documents as d')->join('document_versions as v', 'v.id', '=', 'd.current_version_id')->where('d.id', $p['document_id'])->value('v.stored_file_id');
                if ($file !== null) {
                    $f = $this->files->contentsForDownload((string) $file, $tenant, $userId);
                    $contents = $f['contents'];
                    $ext = pathinfo($f['name'], PATHINFO_EXTENSION) ?: 'pdf';
                }
            } elseif (! $p['is_missing'] && $p['content'] !== null) {
                $contents = (string) $p['content'];
                $ext = $p['section'] === 'attendance' ? 'csv' : 'json';
            }
            $path = null;
            $sha = null;
            if ($contents !== null) {
                $path = sprintf('%s/%03d-%s.%s', $p['section'], $n, preg_replace('/[^a-z0-9]+/', '-', mb_strtolower((string) $p['title'])), $ext);
                $zip->addFromString($path, $contents);
                $sha = hash('sha256', $contents);
            }
            $p['sha256'] = $sha;
            $index[] = ['n' => $n, 'section' => $p['section'], 'employment_id' => $p['employment_id'], 'worker' => $p['person'], 'title' => $p['title'],
                'date' => $p['date'], 'period' => $p['period_code'], 'file' => $path, 'sha256' => $sha, 'missing' => $p['is_missing'] || ($contents === null && $p['document_id'] !== null)];
        }
        unset($p);
        $manifest = ['inspection_file_id' => (string) $d->id, 'title' => (string) $d->title, 'period_from' => (string) $d->period_from, 'period_to' => (string) $d->period_to,
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'withheld_sections' => $withheld, 'hash_algorithm' => 'SHA-256', 'items' => $index];
        $canonical = ComplianceLedger::canonical($manifest);
        $manifestSha = hash('sha256', $canonical);
        $zip->addFromString('indice.json', $canonical);
        $csv = "n,seccion,trabajador,documento,fecha,periodo,archivo,sha256,faltante\n";
        foreach ($index as $i) {
            $csv .= implode(',', array_map(fn ($v): string => '"'.str_replace('"', '""', (string) (is_bool($v) ? ($v ? 'si' : 'no') : $v)).'"',
                [$i['n'], $i['section'], $i['worker'], $i['title'], $i['date'], $i['period'], $i['file'], $i['sha256'], $i['missing']]))."\n";
        }
        $zip->addFromString('indice.csv', $csv);
        $zip->close();
        $contents = (string) file_get_contents($tmp);
        @unlink($tmp);
        $stored = $this->files->upload($contents, 'expediente-'.substr((string) $d->id, 0, 8).'.zip', 'application/zip', $tenant, $userId, 'confidential');

        DB::transaction(function () use ($d, $pieces, $withheld, $stored, $manifestSha, $index, $userId, $tenant): void {
            foreach ($pieces as $p) {
                DB::table('inspection_dossier_items')->insert(['tenant_id' => $tenant, 'inspection_dossier_id' => $d->id, 'employment_id' => $p['employment_id'],
                    'section' => $p['section'], 'document_id' => $p['document_id'], 'source_type' => $p['source_type'], 'source_id' => $p['source_id'],
                    'period_code' => $p['period_code'], 'is_missing' => $p['is_missing']]);
            }
            $scope = json_decode((string) $d->dossier_scope, true);
            $scope = (is_array($scope) ? $scope : []) + ['withheld_sections' => $withheld, 'manifest_sha256' => $manifestSha, 'package_sha256' => $stored->sha256,
                'items' => count($index), 'missing' => count(array_filter($index, fn (array $i): bool => (bool) $i['missing']))];
            DB::table('inspection_dossiers')->where('id', $d->id)->update(['status' => 'ready', 'stored_file_id' => $stored->id, 'generated_at' => now(), 'dossier_scope' => json_encode($scope)]);
            $this->ledger->append('inspection:'.$d->legal_entity_id, 'inspection_file.generated', 'inspection_file', (string) $d->id,
                ['manifest_sha256' => $manifestSha, 'package_sha256' => (string) $stored->sha256, 'items' => count($index), 'withheld_sections' => $withheld,
                    'period_from' => (string) $d->period_from, 'period_to' => (string) $d->period_to], 'user', $userId);
            $this->outbox->record(DomainEventTypes::INSPECTION_FILE_GENERATED, 'inspection_file', (string) $d->id,
                ['inspection_file_id' => (string) $d->id, 'legal_entity_id' => (string) $d->legal_entity_id, 'manifest_sha256' => $manifestSha]);
            $this->audit->record('compliance.inspection_file_generated', 'InspectionFile', (string) $d->id, null, ['manifest_sha256' => $manifestSha, 'items' => count($index)]);
        });
    }

    private function date(mixed $v, string $field): string
    {
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw ComplianceAccess::invalid($field, (string) trans('compliance.errors.date'));
        }

        return $v;
    }

    private function find(string $userId, string $id, string $permission): \stdClass
    {
        $d = $this->base()->where('d.id', $id)->first();
        if ($d === null || ! $this->access->reachesEntity($userId, $permission, (string) $d->legal_entity_id)) {
            throw ComplianceAccess::notFound();
        }

        return $d;
    }

    private function base(): Builder
    {
        return DB::table('inspection_dossiers as d')->join('legal_entities as le', 'le.id', '=', 'd.legal_entity_id')->leftJoin('users as u', 'u.id', '=', 'd.generated_by_user_id')
            ->select(['d.*', 'le.legal_name', 'u.display_name as generated_by_name']);
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $d, bool $withItems): array
    {
        $scope = json_decode((string) $d->dossier_scope, true);
        $scope = is_array($scope) ? $scope : [];
        $out = ['id' => (string) $d->id, 'legal_entity_id' => (string) $d->legal_entity_id, 'legal_entity_name' => (string) $d->legal_name, 'title' => (string) $d->title,
            'period_from' => (string) $d->period_from, 'period_to' => (string) $d->period_to, 'status' => (string) $d->status,
            'employment_ids' => array_values((array) ($scope['employment_ids'] ?? [])), 'withheld_sections' => array_values((array) ($scope['withheld_sections'] ?? [])),
            'items_count' => (int) ($scope['items'] ?? 0), 'missing_count' => (int) ($scope['missing'] ?? 0), 'manifest_sha256' => $scope['manifest_sha256'] ?? null,
            'package_sha256' => $scope['package_sha256'] ?? null, 'generated_by_user_id' => $d->generated_by_user_id, 'generated_by_name' => $d->generated_by_name,
            'generated_at' => $d->generated_at === null ? null : (string) $d->generated_at, 'created_at' => (string) $d->created_at];
        if ($withItems) {
            $out['items'] = DB::table('inspection_dossier_items as i')->leftJoin('documents as doc', 'doc.id', '=', 'i.document_id')->where('i.inspection_dossier_id', $d->id)
                ->orderBy('i.created_at')->orderBy('i.id')->get(['i.id', 'i.employment_id', 'i.section', 'i.document_id', 'doc.title as document_title', 'i.source_type', 'i.period_code', 'i.is_missing'])
                ->map(fn (\stdClass $i): array => ['id' => (string) $i->id, 'employment_id' => $i->employment_id, 'section' => (string) $i->section, 'document_id' => $i->document_id,
                    'document_title' => $i->document_title, 'source_type' => $i->source_type, 'period_code' => $i->period_code, 'is_missing' => (bool) $i->is_missing])->all();
        }

        return $out;
    }
}
