<?php

namespace App\Modules\Payroll\Application\Accounting;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Integrations\Sync\ConnectorGateway;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PRV-3 · Exportación contable configurable: el formato (columnas, separador, decimales, fecha, cabecera y nivel
 * de detalle) se define como dato, sin programar. El asiento sale a un archivo o al ERP por el puerto
 * (RN-PRV-08: con idempotencia, vía outbox, y se registra la referencia que devuelve el ERP). Exportar exige que
 * el asiento cuadre y esté completo (RN-PRV-01); un asiento exportado que luego se modifica (periodo reabierto)
 * queda marcado para reenvío y se corrige con reversa (RN-PRV-06, RN-PRV-07).
 */
final class AccountingExports
{
    /** Columnas disponibles: las de detalle solo en el formato de detalle. */
    public const FIELDS = ['entry_date', 'period', 'entry_id', 'description', 'account_code', 'account_name', 'cost_center_code', 'debit', 'credit', 'currency', 'concept_code', 'concept_name'];

    public const DETAIL_FIELDS = ['concept_code', 'concept_name'];

    public const DATE_FORMATS = ['Y-m-d', 'd/m/Y', 'Ymd', 'd-m-Y'];

    public const DELIMITERS = [',', ';', '|', 'tab'];

    public function __construct(
        private readonly JournalEntries $entries,
        private readonly FileService $files,
        private readonly IntegrationManager $integrations,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly ConnectorGateway $gateway,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function templates(?string $legalEntityId): array
    {
        $q = DB::table('accounting_export_templates')->whereNull('deleted_at')
            ->when($legalEntityId !== null, fn ($w) => $w->where(fn ($x) => $x->whereNull('legal_entity_id')->orWhere('legal_entity_id', $legalEntityId)));

        return array_values($q->orderByDesc('is_default')->orderBy('name')->get()->map(fn ($t) => $this->presentTemplate($t))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function saveTemplate(?string $id, array $input): array
    {
        $data = $this->validateTemplate($input, $id === null);

        return DB::transaction(function () use ($id, $data): array {
            if (($data['is_default'] ?? false) === true) {
                DB::table('accounting_export_templates')->whereNull('deleted_at')->when($id !== null, fn ($q) => $q->where('id', '<>', $id))
                    ->where(fn ($w) => array_key_exists('legal_entity_id', $data) && $data['legal_entity_id'] !== null ? $w->where('legal_entity_id', $data['legal_entity_id']) : $w->whereNull('legal_entity_id'))
                    ->update(['is_default' => false]);
            }
            $row = $data;
            if (isset($row['columns'])) {
                $row['columns'] = json_encode($row['columns']);
            }
            if ($id === null) {
                $id = (string) DB::table('accounting_export_templates')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $row);
                $this->audit->record('accounting_export_template.created', 'accounting_export_template', $id, null, $data);
            } else {
                $before = DB::table('accounting_export_templates')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
                if ($before === null) {
                    throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
                }
                DB::table('accounting_export_templates')->where('id', $id)->update($row);
                $this->audit->record('accounting_export_template.updated', 'accounting_export_template', $id, $this->presentTemplate($before), $data);
            }

            $saved = DB::table('accounting_export_templates')->where('id', $id)->first();
            if ($saved === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }

            return $this->presentTemplate($saved);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validateTemplate(array $input, bool $creating): array
    {
        $errors = [];
        $out = [];
        $rules = [
            'name' => fn ($v) => is_string($v) && trim($v) !== '',
            'format' => fn ($v) => in_array($v, ['csv', 'txt'], true),
            'delimiter' => fn ($v) => in_array($v, self::DELIMITERS, true),
            'decimal_separator' => fn ($v) => in_array($v, ['.', ','], true),
            'date_format' => fn ($v) => in_array($v, self::DATE_FORMATS, true),
            'include_header' => fn ($v) => is_bool($v),
            'layout' => fn ($v) => in_array($v, ['detail', 'summary'], true),
            'is_default' => fn ($v) => is_bool($v),
            'legal_entity_id' => fn ($v) => $v === null || (is_string($v) && DB::table('legal_entities')->where('id', $v)->exists()),
        ];
        $required = ['name', 'delimiter', 'decimal_separator', 'date_format', 'columns'];
        foreach ($rules as $field => $ok) {
            if (! array_key_exists($field, $input)) {
                if ($creating && in_array($field, $required, true)) {
                    $errors[$field] = [(string) trans('validation.required', ['attribute' => $field])];
                }

                continue;
            }
            if (! $ok($input[$field])) {
                $errors[$field] = [(string) trans('validation.in', ['attribute' => $field])];

                continue;
            }
            $out[$field] = is_string($input[$field]) ? trim($input[$field]) : $input[$field];
        }
        if (array_key_exists('columns', $input)) {
            $cols = $input['columns'];
            $layout = $out['layout'] ?? 'summary';
            $valid = is_array($cols) && $cols !== [] && array_is_list($cols);
            $clean = [];
            foreach ($valid ? $cols : [] as $c) {
                $field = is_array($c) ? ($c['field'] ?? null) : null;
                if (! is_string($field) || ! in_array($field, self::FIELDS, true) || ($layout === 'summary' && in_array($field, self::DETAIL_FIELDS, true))) {
                    $valid = false;
                    break;
                }
                $clean[] = ['field' => $field, 'header' => is_string($c['header'] ?? null) && $c['header'] !== '' ? (string) $c['header'] : $field];
            }
            if (! $valid) {
                $errors['columns'] = [(string) trans('payroll.accounting.invalid_columns')];
            } else {
                $out['columns'] = $clean;
            }
        } elseif ($creating) {
            $errors['columns'] = [(string) trans('validation.required', ['attribute' => 'columns'])];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentTemplate(\stdClass $t): array
    {
        return ['id' => (string) $t->id, 'legal_entity_id' => $t->legal_entity_id === null ? null : (string) $t->legal_entity_id, 'name' => (string) $t->name,
            'format' => (string) $t->format, 'delimiter' => (string) $t->delimiter, 'decimal_separator' => (string) $t->decimal_separator,
            'date_format' => (string) $t->date_format, 'include_header' => (bool) $t->include_header, 'layout' => (string) $t->layout,
            'columns' => json_decode((string) $t->columns, true), 'is_default' => (bool) $t->is_default];
    }

    /**
     * Exporta el asiento (archivo o API). Con la misma clave de idempotencia devuelve la misma exportación.
     *
     * @return array<string, mixed>
     */
    public function export(string $entryId, ?string $templateId, string $channel, ?string $idempotencyKey, ?string $userId): array
    {
        if (! in_array($channel, ['file', 'api'], true)) {
            throw ValidationException::withMessages(['channel' => [(string) trans('validation.in', ['attribute' => 'channel'])]]);
        }
        if ($idempotencyKey !== null && ($prev = DB::table('accounting_exports')->where('journal_entry_id', $entryId)->where('idempotency_key', $idempotencyKey)->value('id')) !== null) {
            return $this->presentExport((string) $prev);
        }

        return DB::transaction(function () use ($entryId, $templateId, $channel, $idempotencyKey, $userId): array {
            $e = $this->entries->lockExportable($entryId, 'export');
            $entry = $this->entries->show($entryId);
            $tenant = TenancyScope::requireTenant();
            $template = null;
            $fileId = null;
            if ($channel === 'file') {
                $template = $templateId === null
                    ? DB::table('accounting_export_templates')->whereNull('deleted_at')->where('is_default', true)
                        ->where(fn ($w) => $w->where('legal_entity_id', $e->legal_entity_id)->orWhereNull('legal_entity_id'))->orderByRaw('legal_entity_id IS NULL')->first()
                    : DB::table('accounting_export_templates')->whereNull('deleted_at')->where('id', $templateId)->first();
                if ($template === null) {
                    throw ValidationException::withMessages(['template_id' => [(string) trans('payroll.accounting.template_required')]]);
                }
                $content = $this->render($entry, $this->presentTemplate($template));
                $name = sprintf('asiento-%s-%s.%s', $entry['period'], substr($entryId, 0, 8), (string) $template->format);
                $fileId = (string) $this->files->upload($content, $name, $template->format === 'csv' ? 'text/csv' : 'text/plain', $tenant, $userId)->id;
            }
            $hash = hash('sha256', (string) json_encode($entry['lines']));
            $exportId = (string) DB::table('accounting_exports')->insertGetId(['tenant_id' => $tenant, 'legal_entity_id' => $e->legal_entity_id,
                'journal_entry_id' => $entryId, 'format' => $template === null ? 'api' : (string) $template->format, 'stored_file_id' => $fileId,
                'status' => 'generated', 'exported_by_user_id' => $userId, 'accounting_export_template_id' => $template?->id,
                'channel' => $channel, 'idempotency_key' => $idempotencyKey, 'entry_snapshot_hash' => $hash]);
            DB::table('journal_entries')->where('id', $entryId)->update(['status' => $e->status === 'posted' ? 'posted' : 'exported', 'exported_at' => now(), 'resend_required' => false]);
            $this->audit->record('journal_entry.exported', 'journal_entry', $entryId, ['status' => (string) $e->status, 'resend_required' => (bool) $e->resend_required],
                ['status' => 'exported', 'export_id' => $exportId, 'channel' => $channel]);
            $this->outbox->record(DomainEventTypes::ACCOUNTING_ENTRY_EXPORTED, 'journal_entry', $entryId, ['journal_entry_id' => $entryId, 'export_id' => $exportId, 'channel' => $channel]);

            return $this->presentExport($exportId);
        });
    }

    /**
     * Envío al ERP (consumidor del evento de exportación por API). Idempotente: la clave es la exportación.
     */
    public function deliver(string $exportId): void
    {
        $x = DB::table('accounting_exports')->where('id', $exportId)->first();
        if ($x === null || $x->channel !== 'api' || in_array((string) $x->status, ['acknowledged'], true)) {
            return;
        }
        $entry = $this->entries->show((string) $x->journal_entry_id);
        // INT-2 · Con un ERP o sistema contable conectado (de la empresa o de toda la organización) el asiento va por su
        // conector y la exportación queda marcada con la integración; sin conexión, el adaptador por defecto.
        $integration = $this->gateway->active(['erp', 'accounting'], $x->legal_entity_id === null ? null : (string) $x->legal_entity_id);
        try {
            if ($integration !== null) {
                DB::table('accounting_exports')->where('id', $exportId)->update(['integration_id' => $integration]);
                $res = $this->gateway->context($integration)->push('journal_entries', [['key' => $exportId] + $entry], 'journal-export-'.$exportId)[0] ?? null;
                $r = ['accepted' => $res !== null && $res['ok'], 'reference' => $res['external_id'] ?? null, 'message' => (string) ($res['error'] ?? 'ok')];
            } else {
                $r = $this->integrations->accountingErp()->send($entry, 'journal-export-'.$exportId);
            }
        } catch (Throwable $e) {
            DB::table('accounting_exports')->where('id', $exportId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);

            throw $e;
        }
        DB::transaction(function () use ($x, $exportId, $r): void {
            DB::table('accounting_exports')->where('id', $exportId)->update(['status' => $r['accepted'] ? 'acknowledged' : 'failed',
                'external_reference' => $r['reference'], 'error' => $r['accepted'] ? null : $r['message']]);
            if ($r['accepted']) {
                DB::table('journal_entries')->where('id', $x->journal_entry_id)->update(['status' => 'posted', 'posted_at' => now(), 'external_reference' => $r['reference']]);
                $this->audit->record('journal_entry.posted', 'journal_entry', (string) $x->journal_entry_id, ['status' => 'exported'], ['status' => 'posted', 'external_reference' => $r['reference']]);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $tpl
     */
    public function render(array $entry, array $tpl): string
    {
        $rows = [];
        if ($tpl['layout'] === 'detail') {
            $names = DB::table('accounting_accounts')->pluck('name', 'code');
            $byCc = DB::table('journal_entry_lines AS l')->leftJoin('cost_centers AS cc', 'cc.id', '=', 'l.cost_center_id')->leftJoin('payroll_concepts AS c', 'c.id', '=', 'l.payroll_concept_id')
                ->where('l.journal_entry_id', $entry['id'])->groupBy('l.account_code', 'cc.code', 'c.code', 'c.name')->orderBy('l.account_code')->orderBy('cc.code')->orderBy('c.code')
                ->selectRaw('l.account_code, cc.code AS cc, c.code, c.name, SUM(l.debit) AS debit, SUM(l.credit) AS credit')->get();
            foreach ($byCc as $r) {
                $rows[] = ['account_code' => (string) $r->account_code, 'account_name' => (string) ($names[$r->account_code] ?? ''), 'cost_center_code' => (string) ($r->cc ?? ''),
                    'debit' => (string) $r->debit, 'credit' => (string) $r->credit, 'concept_code' => (string) ($r->code ?? ''), 'concept_name' => (string) ($r->name ?? '')];
            }
        } else {
            foreach ($entry['lines'] as $l) {
                $rows[] = ['account_code' => $l['account_code'], 'account_name' => (string) ($l['account_name'] ?? ''), 'cost_center_code' => (string) ($l['cost_center_code'] ?? ''),
                    'debit' => $l['debit']['amount'], 'credit' => $l['credit']['amount'], 'concept_code' => '', 'concept_name' => ''];
            }
        }
        $sep = $tpl['delimiter'] === 'tab' ? "\t" : (string) $tpl['delimiter'];
        $date = CarbonImmutable::parse((string) $entry['entry_date'])->format((string) $tpl['date_format']);
        $out = [];
        if ($tpl['include_header']) {
            $out[] = implode($sep, array_map(fn ($c) => $this->cell((string) $c['header'], $sep), $tpl['columns']));
        }
        foreach ($rows as $r) {
            $values = ['entry_date' => $date, 'period' => (string) $entry['period'], 'entry_id' => (string) $entry['id'], 'description' => (string) ($entry['description'] ?? ''),
                'currency' => (string) $entry['currency'], 'debit' => $this->number($r['debit'], (string) $tpl['decimal_separator']),
                'credit' => $this->number($r['credit'], (string) $tpl['decimal_separator'])] + $r;
            $out[] = implode($sep, array_map(fn ($c) => $this->cell((string) ($values[$c['field']] ?? ''), $sep), $tpl['columns']));
        }

        return implode("\r\n", $out)."\r\n";
    }

    private function number(string $v, string $decimal): string
    {
        $s = (string) BigDecimal::of($v)->toScale(2);

        return $decimal === ',' ? str_replace('.', ',', $s) : $s;
    }

    private function cell(string $v, string $sep): string
    {
        return str_contains($v, $sep) || str_contains($v, '"') || str_contains($v, "\n") ? '"'.str_replace('"', '""', $v).'"' : $v;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(string $entryId): array
    {
        return array_values(DB::table('accounting_exports')->where('journal_entry_id', $entryId)->orderBy('created_at')->pluck('id')
            ->map(fn ($id) => $this->presentExport((string) $id))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function presentExport(string $id): array
    {
        $x = DB::table('accounting_exports')->where('id', $id)->first();
        if ($x === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return ['id' => (string) $x->id, 'journal_entry_id' => $x->journal_entry_id === null ? null : (string) $x->journal_entry_id,
            'channel' => (string) $x->channel, 'format' => (string) $x->format, 'status' => (string) $x->status,
            'template_id' => $x->accounting_export_template_id === null ? null : (string) $x->accounting_export_template_id,
            'stored_file_id' => $x->stored_file_id === null ? null : (string) $x->stored_file_id, 'external_reference' => $x->external_reference,
            'integration_id' => $x->integration_id === null ? null : (string) $x->integration_id, 'error' => $x->error, 'exported_by_user_id' => $x->exported_by_user_id === null ? null : (string) $x->exported_by_user_id,
            'created_at' => CarbonImmutable::parse((string) $x->created_at)->toIso8601String()];
    }

    /**
     * @return array{name: string, mime: string, contents: string}
     */
    public function download(string $exportId, ?string $userId): array
    {
        $x = DB::table('accounting_exports')->where('id', $exportId)->first();
        if ($x === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        if ($x->stored_file_id === null) {
            throw new AyniException('no_file', 409, (string) trans('payroll.accounting.no_file'));
        }

        return $this->files->contentsForDownload((string) $x->stored_file_id, null, $userId);
    }
}
