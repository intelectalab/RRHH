<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Modules\Payroll\Application\Loans\LoanDeductions;
use App\Modules\Payroll\Application\Loans\Loans;
use App\Modules\Payroll\Application\Loans\SalaryAdvances;
use App\Modules\Payroll\Application\Loans\WalletPayouts;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * PRE-1 a PRE-3 · Préstamos con cronograma, adelantos, saldo pendiente del trabajador y descuentos programados en
 * un periodo. El alcance (propio, equipo, empresa) se aplica en la consulta: primero se ubica el recurso (404).
 * Capital, cronograma, saldo y montos de adelantos son campos sensibles (config/sensitive_fields.php).
 */
final class LoanController
{
    public function __construct(
        private readonly Loans $loans,
        private readonly SalaryAdvances $advances,
        private readonly LoanDeductions $deductions,
        private readonly WalletPayouts $wallet,
        private readonly DataScope $scope,
        private readonly SensitiveFields $sensitive,
    ) {}

    // ---------- PRE-1 · Préstamos ----------

    public function index(Request $request): JsonResponse
    {
        $q = DB::table('loans AS l')->join('employments AS e', 'e.id', '=', 'l.employment_id')->join('people AS p', 'p.id', '=', 'e.person_id')->whereNull('l.deleted_at');
        $this->scope->applyEmployment($q, $request, 'payroll.loans.view', 'l.employment_id');
        foreach (['employment_id' => 'l.employment_id', 'status' => 'l.status'] as $f => $col) {
            if (is_string($v = $request->query($f)) && $v !== '') {
                $q->where($col, $v);
            }
        }
        $rows = $q->orderByDesc('l.created_at')->limit(1000)->get(['l.*', 'p.first_names', 'p.paternal_surname', 'e.person_id']);
        $data = $rows->map(fn ($l) => $this->loans->present($l, false))->values()->all();

        return $this->list($this->sensitive->presentMany('Loan', $data, $this->permissions($request), 'api', $rows->pluck('person_id')->map(fn ($v) => (string) $v)->all()));
    }

    public function store(Request $request): JsonResponse
    {
        $emp = $request->input('employment_id');
        if (is_string($emp)) {
            $this->employmentInScope($request, $emp, 'payroll.loans.create', 422);
        }

        return $this->one($request, $this->loans->create($request->all(), $this->userId($request)), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->loanInScope($request, $id, 'payroll.loans.view');

        return $this->one($request, $this->loans->show($id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->loanInScope($request, $id, 'payroll.loans.update');

        return $this->one($request, $this->loans->update($id, $request->except(['status', 'employment_id'])));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'approve', 'payroll.loans.approve');
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'reject', 'payroll.loans.reject');
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'cancel', 'payroll.loans.cancel');
    }

    public function disburse(Request $request, string $id): JsonResponse
    {
        $this->loanInScope($request, $id, 'payroll.loans.disburse');
        $data = $request->validate(['disbursed_on' => ['nullable', 'date_format:Y-m-d']]);

        return $this->one($request, $this->loans->disburse($id, $data['disbursed_on'] ?? null));
    }

    public function refinance(Request $request, string $id): JsonResponse
    {
        $this->loanInScope($request, $id, 'payroll.loans.update');
        $data = $request->validate(['installments' => ['required', 'integer'], 'first_due_on' => ['nullable', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:500']]);

        return $this->one($request, $this->loans->refinance($id, (int) $data['installments'], $data['first_due_on'] ?? null, $data['reason'], $this->userId($request)), 201);
    }

    public function prepay(Request $request, string $id): JsonResponse
    {
        $this->loanInScope($request, $id, 'payroll.loans.update');
        $data = $request->validate(['payment_reference' => ['required', 'string', 'max:120'], 'reason' => ['nullable', 'string', 'max:500']]);

        return $this->one($request, $this->loans->prepay($id, $data['payment_reference'], $data['reason'] ?? null));
    }

    private function act(Request $request, string $id, string $action, string $permission): JsonResponse
    {
        $this->loanInScope($request, $id, $permission);
        $data = $request->validate(['reason' => [$action === 'reject' ? 'required' : 'nullable', 'string', 'max:500']]);

        return $this->one($request, $this->loans->transition($id, $action, $this->userId($request), $data['reason'] ?? null));
    }

    // ---------- PRE-2 · Adelantos ----------

    public function advances(Request $request): JsonResponse
    {
        $q = DB::table('salary_advances AS a')->join('employments AS e', 'e.id', '=', 'a.employment_id')->whereNull('a.deleted_at');
        $this->scope->applyEmployment($q, $request, 'payroll.salary_advances.view', 'a.employment_id');
        foreach (['employment_id' => 'a.employment_id', 'status' => 'a.status', 'period_code' => 'a.period_code'] as $f => $col) {
            if (is_string($v = $request->query($f)) && $v !== '') {
                $q->where($col, $v);
            }
        }
        $rows = $q->orderByDesc('a.created_at')->limit(1000)->get(['a.*', 'e.person_id']);
        $data = $rows->map(fn ($a) => $this->advances->present($a))->values()->all();

        return $this->list($this->sensitive->presentMany('SalaryAdvance', $data, $this->permissions($request), 'api', $rows->pluck('person_id')->map(fn ($v) => (string) $v)->all()));
    }

    public function storeAdvance(Request $request): JsonResponse
    {
        $emp = $request->input('employment_id');
        if (is_string($emp)) {
            $this->employmentInScope($request, $emp, 'payroll.salary_advances.create', 422);
        }

        return $this->oneAdvance($request, $this->advances->create($request->all(), $this->userId($request)), 201);
    }

    public function advance(Request $request, string $id): JsonResponse
    {
        $this->advanceInScope($request, $id, 'payroll.salary_advances.view');

        return $this->oneAdvance($request, $this->advances->show($id));
    }

    public function approveAdvance(Request $request, string $id): JsonResponse
    {
        return $this->actAdvance($request, $id, 'approve', 'payroll.salary_advances.approve');
    }

    public function rejectAdvance(Request $request, string $id): JsonResponse
    {
        return $this->actAdvance($request, $id, 'reject', 'payroll.salary_advances.reject');
    }

    public function cancelAdvance(Request $request, string $id): JsonResponse
    {
        return $this->actAdvance($request, $id, 'cancel', 'payroll.salary_advances.cancel');
    }

    public function payAdvance(Request $request, string $id): JsonResponse
    {
        $this->advanceInScope($request, $id, 'payroll.salary_advances.pay');
        // PRE-5 · Un adelanto por billetera no se marca pagado a mano: se ordena el pago y lo confirma el proveedor.
        if (DB::table('salary_advances')->where('id', $id)->value('payout_channel') === 'wallet') {
            return $this->oneAdvance($request, $this->wallet->request($id, $this->userId($request)));
        }
        $data = $request->validate(['payment_reference' => ['required', 'string', 'max:120']]);

        return $this->oneAdvance($request, $this->advances->transition($id, 'pay', $this->userId($request), null, $data['payment_reference']));
    }

    private function actAdvance(Request $request, string $id, string $action, string $permission): JsonResponse
    {
        $this->advanceInScope($request, $id, $permission);
        $data = $request->validate(['reason' => [$action === 'reject' ? 'required' : 'nullable', 'string', 'max:500']]);

        return $this->oneAdvance($request, $this->advances->transition($id, $action, $this->userId($request), $data['reason'] ?? null));
    }

    public function balance(Request $request, string $employmentId): JsonResponse
    {
        $this->employmentInScope($request, $employmentId, 'payroll.salary_advances.view', 404);
        $person = (string) DB::table('employments')->where('id', $employmentId)->value('person_id');
        $data = $this->advances->balance($employmentId);
        // Regla 7 · Leer saldos de un trabajador deja registro de acceso.
        $this->sensitive->present('SalaryAdvance', ['amount' => $data['total']], $this->permissions($request), 'api', $person);

        return response()->json(['data' => $data]);
    }

    // ---------- PRE-3 · Descuentos del periodo ----------

    public function periodDeductions(Request $request, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('payroll_periods')->join('payroll_groups', 'payroll_groups.id', '=', 'payroll_periods.payroll_group_id')->where('payroll_periods.id', $id);
        $this->scope->applyLegalEntity($q, $request, 'payroll.loans.view', 'payroll_groups.legal_entity_id');
        abort_unless($q->exists(), 404);

        return response()->json(['data' => $this->deductions->forPeriod($id)]);
    }

    // ---------- Ayudantes ----------

    private function loanInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('loans')->where('loans.id', $id)->whereNull('loans.deleted_at');
        $this->scope->applyEmployment($q, $request, $permission, 'loans.employment_id');
        abort_unless($q->exists(), 404);
    }

    private function advanceInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('salary_advances')->where('salary_advances.id', $id)->whereNull('salary_advances.deleted_at');
        $this->scope->applyEmployment($q, $request, $permission, 'salary_advances.employment_id');
        abort_unless($q->exists(), 404);
    }

    private function employmentInScope(Request $request, string $id, string $permission, int $status): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, $status);
        $q = DB::table('employments')->where('employments.id', $id);
        $this->scope->applyEmployment($q, $request, $permission, 'employments.id');
        abort_unless($q->exists(), $status);
    }

    /**
     * @param  array<string, mixed>  $loan
     */
    private function one(Request $request, array $loan, int $status = 200): JsonResponse
    {
        $person = (string) DB::table('employments')->where('id', $loan['employment_id'])->value('person_id');

        return response()->json(['data' => $this->sensitive->present('Loan', $loan, $this->permissions($request), 'api', $person)], $status);
    }

    /**
     * @param  array<string, mixed>  $advance
     */
    private function oneAdvance(Request $request, array $advance, int $status = 200): JsonResponse
    {
        $person = (string) DB::table('employments')->where('id', $advance['employment_id'])->value('person_id');

        return response()->json(['data' => $this->sensitive->present('SalaryAdvance', $advance, $this->permissions($request), 'api', $person)], $status);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function list(array $rows): JsonResponse
    {
        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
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
