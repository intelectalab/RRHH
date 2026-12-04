<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Modules\Payroll\Application\Accounting\AccountingExports;
use App\Modules\Payroll\Application\Accounting\JournalEntries;
use App\Modules\Payroll\Application\Accounting\LaborCostReport;
use App\Modules\Payroll\Application\Accounting\ProvisionRuns;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Permissions\SensitiveFields;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * PRV-1 a PRV-4 · Provisiones mensuales, asientos contables con su detalle, exportación configurable y reporte de
 * costo laboral. El alcance por empresa se aplica en la consulta (primero 404 y luego los datos). Los montos por
 * trabajador exigen el permiso de sueldos (people.employments.salary.view): sin él solo viajan totales.
 */
final class AccountingController
{
    private const SALARY = 'people.employments.salary.view';

    public function __construct(
        private readonly ProvisionRuns $provisions,
        private readonly JournalEntries $entries,
        private readonly AccountingExports $exports,
        private readonly LaborCostReport $laborCost,
        private readonly DataScope $scope,
        private readonly PermissionResolver $resolver,
        private readonly SensitiveFields $sensitive,
    ) {}

    // ---------- PRV-1 · Provisiones ----------

    public function provisionRuns(Request $request): JsonResponse
    {
        $q = DB::table('provision_runs')->orderByDesc('period_code')->orderBy('legal_entity_id');
        $this->scope->applyLegalEntity($q, $request, 'payroll.provisions.view', 'provision_runs.legal_entity_id');
        foreach (['legal_entity_id', 'period_code', 'status'] as $f) {
            if (is_string($v = $request->query($f)) && $v !== '') {
                $q->where($f, $v);
            }
        }
        $rows = $q->limit(500)->get()->map(fn ($r) => $this->provisions->present($r))->values()->all();

        return $this->list($rows);
    }

    public function calculateProvisions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'legal_entity_id' => ['required', 'uuid'],
            'period_code' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'payroll_period_id' => ['nullable', 'uuid'],
        ]);
        $q = DB::table('legal_entities')->where('id', $data['legal_entity_id']);
        $this->scope->applyLegalEntity($q, $request, 'payroll.accounting_entries.create', 'legal_entities.id');
        abort_unless($q->exists(), 422, (string) trans('validation.exists', ['attribute' => 'legal_entity_id']));
        $run = $this->provisions->calculate($data['legal_entity_id'], $data['period_code'], $data['payroll_period_id'] ?? null, $this->userId($request));

        return response()->json(['data' => $run], 201);
    }

    public function provisionRun(Request $request, string $id): JsonResponse
    {
        $this->provisionRunInScope($request, $id, 'payroll.provisions.view');

        return response()->json(['data' => $this->provisions->show($id)]);
    }

    public function reconciliation(Request $request, string $id): JsonResponse
    {
        $this->provisionRunInScope($request, $id, 'payroll.provisions.view');
        $visible = $this->can($request, self::SALARY) ? $this->visible($request, 'payroll.provisions.view') : null;

        return response()->json(['data' => $this->provisions->reconciliation($id, $visible)]);
    }

    public function provisions(Request $request): JsonResponse
    {
        $q = DB::table('provision_lines AS l')->join('provision_runs AS r', 'r.id', '=', 'l.provision_run_id')
            ->join('employments AS e', 'e.id', '=', 'l.employment_id')->join('people AS p', 'p.id', '=', 'e.person_id');
        $this->scope->applyEmployment($q, $request, 'payroll.provisions.view', 'l.employment_id');
        foreach (['legal_entity_id' => 'r.legal_entity_id', 'period' => 'r.period_code', 'kind' => 'l.kind', 'employment_id' => 'l.employment_id', 'provision_run_id' => 'l.provision_run_id'] as $f => $col) {
            if (is_string($v = $request->query($f)) && $v !== '') {
                $q->where($col, $v);
            }
        }
        $rows = $q->orderByDesc('r.period_code')->orderBy('e.employee_code')->orderBy('l.kind')->limit(2000)
            ->get(['l.*', 'r.legal_entity_id', 'r.period_code', 'e.person_id', 'e.employee_code', 'p.first_names', 'p.paternal_surname']);
        $m = fn ($v, $c) => $v === null ? null : ['amount' => (string) BigDecimal::of((string) $v)->toScale(2), 'currency' => (string) $c];
        // Los montos opcionales sin valor no viajan (el contrato no los admite nulos).
        $data = $rows->map(fn ($l) => array_filter(['id' => (string) $l->id, 'provision_run_id' => (string) $l->provision_run_id, 'legal_entity_id' => (string) $l->legal_entity_id,
            'period' => (string) $l->period_code, 'kind' => (string) $l->kind, 'employment_id' => (string) $l->employment_id,
            'employee_name' => trim($l->first_names.' '.$l->paternal_surname), 'employee_code' => $l->employee_code,
            'cost_center_id' => $l->cost_center_id === null ? null : (string) $l->cost_center_id,
            'amount' => $m($l->amount, $l->currency), 'accumulated_amount' => $m($l->accumulated_amount, $l->currency),
            'previous_accumulated' => $m($l->previous_accumulated, $l->currency), 'paid_amount' => $m($l->paid_amount, $l->currency),
            'adjustment_amount' => $m($l->adjustment_amount, $l->currency)], fn ($v) => $v !== null))->values()->all();
        $persons = $rows->map(fn ($l) => (string) $l->person_id)->values()->all();

        return $this->list($this->sensitive->presentMany('Provision', $data, $this->permissions($request), 'api', $persons));
    }

    // ---------- PRV-2 · Asientos ----------

    public function entries(Request $request): JsonResponse
    {
        $q = DB::table('journal_entries')->orderByDesc('period_code')->orderByDesc('created_at');
        $this->scope->applyLegalEntity($q, $request, 'payroll.accounting_entries.view', 'journal_entries.legal_entity_id');
        foreach (['legal_entity_id' => 'legal_entity_id', 'period' => 'period_code', 'status' => 'status', 'source' => 'source', 'payroll_period_id' => 'payroll_period_id'] as $f => $col) {
            if (is_string($v = $request->query($f)) && $v !== '') {
                $q->where($col, $v);
            }
        }
        $rows = $q->limit(500)->get()->map(fn ($e) => $this->entries->present($e, false) + ['lines' => []])->values()->all();

        return $this->list($rows);
    }

    public function storeEntry(Request $request): JsonResponse
    {
        $data = $request->validate([
            'payroll_period_id' => ['required_without:provision_run_id', 'nullable', 'uuid'],
            'provision_run_id' => ['required_without:payroll_period_id', 'nullable', 'uuid'],
            'regenerate' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['payroll_period_id'])) {
            $q = DB::table('payroll_periods')->join('payroll_groups', 'payroll_groups.id', '=', 'payroll_periods.payroll_group_id')->where('payroll_periods.id', $data['payroll_period_id']);
            $this->scope->applyLegalEntity($q, $request, 'payroll.accounting_entries.create', 'payroll_groups.legal_entity_id');
            abort_unless($q->exists(), 404);
            $entry = $this->entries->fromPayrollPeriod($data['payroll_period_id'], $this->userId($request), (bool) ($data['regenerate'] ?? false));
        } else {
            $this->provisionRunInScope($request, (string) $data['provision_run_id'], 'payroll.accounting_entries.create');
            $entry = DB::transaction(fn () => $this->entries->fromProvisionRun((string) $data['provision_run_id'], $this->userId($request)));
        }

        return response()->json(['data' => $entry], 201);
    }

    public function entry(Request $request, string $id): JsonResponse
    {
        $this->entryInScope($request, $id, 'payroll.accounting_entries.view');

        return response()->json(['data' => $this->entries->show($id)]);
    }

    public function drilldown(Request $request, string $id): JsonResponse
    {
        $this->entryInScope($request, $id, 'payroll.accounting_entries.view');
        $account = $request->query('account_code');
        $cc = $request->query('cost_center_id');
        $visible = $this->can($request, self::SALARY) ? $this->visible($request, 'payroll.accounting_entries.view') : null;
        $out = $this->entries->drilldown($id, is_string($account) && $account !== '' ? $account : null, is_string($cc) && $cc !== '' ? $cc : null, $visible);
        if ($visible !== null && $out['employments'] !== []) {
            // Regla 7 · Leer montos por trabajador deja registro de acceso.
            $persons = DB::table('employments')->whereIn('id', array_column($out['employments'], 'employment_id'))->pluck('person_id', 'id');
            $this->sensitive->presentMany('Provision', array_map(fn ($r) => ['amount' => $r['debit']], $out['employments']), $this->permissions($request), 'api',
                array_map(fn ($r) => (string) ($persons[$r['employment_id']] ?? ''), $out['employments']));
        }

        return response()->json(['data' => $out]);
    }

    public function post(Request $request, string $id): JsonResponse
    {
        $this->entryInScope($request, $id, 'payroll.accounting_entries.post');
        $data = $request->validate(['external_reference' => ['nullable', 'string', 'max:120']]);

        return response()->json(['data' => $this->entries->post($id, $data['external_reference'] ?? null)]);
    }

    public function reverse(Request $request, string $id): JsonResponse
    {
        $this->entryInScope($request, $id, 'payroll.accounting_entries.create');
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => $this->entries->reverse($id, $this->userId($request), $data['reason'])], 201);
    }

    // ---------- PRV-3 · Exportación ----------

    public function export(Request $request, string $id): JsonResponse
    {
        $this->entryInScope($request, $id, 'payroll.accounting_entries.export');
        $data = $request->validate(['channel' => ['sometimes', 'in:file,api'], 'template_id' => ['nullable', 'uuid']]);
        $key = $request->header('Idempotency-Key');
        $out = $this->exports->export($id, $data['template_id'] ?? null, $data['channel'] ?? 'file', is_string($key) && $key !== '' ? $key : null, $this->userId($request));

        return response()->json(['data' => $this->entries->show($id) + ['export' => $out]]);
    }

    public function exportHistory(Request $request, string $id): JsonResponse
    {
        $this->entryInScope($request, $id, 'payroll.accounting_entries.view');

        return $this->list($this->exports->history($id));
    }

    public function download(Request $request, string $id): Response
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('accounting_exports')->where('id', $id);
        $this->scope->applyLegalEntity($q, $request, 'payroll.accounting_entries.export', 'accounting_exports.legal_entity_id');
        abort_unless($q->exists(), 404);
        $file = $this->exports->download($id, $this->userId($request));

        return response($file['contents'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.$file['name'].'"']);
    }

    public function templates(Request $request): JsonResponse
    {
        $entity = $request->query('legal_entity_id');

        return $this->list($this->exports->templates(is_string($entity) && $entity !== '' ? $entity : null));
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->exports->saveTemplate(null, $request->all())], 201);
    }

    public function updateTemplate(Request $request, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        abort_unless(DB::table('accounting_export_templates')->where('id', $id)->whereNull('deleted_at')->exists(), 404);

        return response()->json(['data' => $this->exports->saveTemplate($id, $request->all())]);
    }

    // ---------- PRV-4 · Costo laboral ----------

    public function laborCost(Request $request): JsonResponse
    {
        $data = $request->validate(['legal_entity_id' => ['required', 'uuid'], 'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $q = DB::table('legal_entities')->where('id', $data['legal_entity_id']);
        $this->scope->applyLegalEntity($q, $request, 'payroll.accounting_entries.view', 'legal_entities.id');
        abort_unless($q->exists(), 404);
        $visible = $this->can($request, self::SALARY) ? $this->visible($request, 'payroll.accounting_entries.view') : null;
        $out = $this->laborCost->report($data['legal_entity_id'], $data['period'], $visible);
        if (! empty($out['by_employment'])) {
            $persons = DB::table('employments')->whereIn('id', array_column($out['by_employment'], 'employment_id'))->pluck('person_id', 'id');
            $this->sensitive->presentMany('Provision', array_map(fn ($r) => ['amount' => $r['total']], $out['by_employment']), $this->permissions($request), 'api',
                array_map(fn ($r) => (string) ($persons[$r['employment_id']] ?? ''), $out['by_employment']));
        }

        return response()->json(['data' => $out]);
    }

    // ---------- Ayudantes ----------

    private function provisionRunInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('provision_runs')->where('id', $id);
        $this->scope->applyLegalEntity($q, $request, $permission, 'provision_runs.legal_entity_id');
        abort_unless($q->exists(), 404);
    }

    private function entryInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('journal_entries')->where('id', $id);
        $this->scope->applyLegalEntity($q, $request, $permission, 'journal_entries.legal_entity_id');
        abort_unless($q->exists(), 404);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function list(array $rows): JsonResponse
    {
        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    /**
     * @return list<string>
     */
    private function visible(Request $request, string $permission): array
    {
        $query = DB::table('employments');
        $this->scope->applyEmployment($query, $request, $permission, 'employments.id');

        return array_values($query->pluck('employments.id')->map(fn ($v): string => (string) $v)->all());
    }

    private function can(Request $request, string $permission): bool
    {
        $userId = $this->userId($request);

        return $userId !== null && $this->resolver->for($userId)->has($permission);
    }

    private function userId(Request $request): ?string
    {
        $u = $request->user();

        return $u === null ? null : (string) $u->getAuthIdentifier();
    }

    private function permissions(Request $request): EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions ? $p : new EffectivePermissions([], [], []);
    }
}
