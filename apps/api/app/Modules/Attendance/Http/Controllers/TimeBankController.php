<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Application\OvertimeReport;
use App\Modules\Attendance\Application\TimeBank;
use App\Shared\Permissions\DataScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * BHO-3 · BHO-5 · Bolsa de horas: movimientos (esquema TimeBankMovement), saldos por persona con sus lotes y
 * vencimientos, la bolsa propia y el reporte de sobretiempo por unidad. Los abonos, usos y pagos al vencer los
 * genera el sistema; aquí solo se registran ajustes manuales con motivo.
 */
final class TimeBankController
{
    public function __construct(
        private readonly TimeBank $bank,
        private readonly OvertimeReport $report,
        private readonly EmploymentClock $clock,
        private readonly DataScope $scope,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.employment_id' => ['sometimes', 'uuid'],
            'filter.kind' => ['sometimes', 'in:credit,debit,expiry,adjustment,payout,reversal'],
            'filter.from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.to' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $filter = $input['filter'] ?? [];
        $query = DB::table('time_bank_entries');
        $this->scope->applyEmployment($query, $request, 'time.time_bank.view', 'time_bank_entries.employment_id');
        $rows = $query->when(isset($filter['employment_id']), fn ($q) => $q->where('employment_id', $filter['employment_id']))
            ->when(isset($filter['kind']), fn ($q) => $q->where('entry_type', $filter['kind']))
            ->when(isset($filter['from']), fn ($q) => $q->where('effective_on', '>=', $filter['from']))
            ->when(isset($filter['to']), fn ($q) => $q->where('effective_on', '<=', $filter['to']))
            ->orderByDesc('effective_on')->orderByDesc('created_at')->limit(1000)->get();

        return response()->json(['data' => $rows->map(fn ($e): array => TimeBank::present($e))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    /** Ajuste manual con motivo: suma o resta minutos; no puede dejar la bolsa en negativo. */
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'employment_id' => ['required', 'uuid'],
            'minutes' => ['required', 'integer', 'between:-100000,100000'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        if ((int) $input['minutes'] === 0) {
            throw ValidationException::withMessages(['minutes' => [(string) trans('attendance.time_bank.zero')]]);
        }
        $employmentId = $this->visible($request, (string) $input['employment_id'], 'time.time_bank.create');
        $row = $this->bank->adjust($employmentId, (int) $input['minutes'], (string) ($input['date'] ?? now('America/Lima')->toDateString()), (string) $input['reason'], $this->userId($request));

        return response()->json(['data' => $row], 201);
    }

    /** Saldo, disponible, lo que vence en 30 días y los lotes con saldo de cada persona con movimientos. */
    public function balances(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.employment_id' => ['sometimes', 'uuid']]);
        $query = DB::table('time_bank_entries');
        $this->scope->applyEmployment($query, $request, 'time.time_bank.view', 'time_bank_entries.employment_id');
        $ids = $query->when(isset($input['filter']['employment_id']), fn ($q) => $q->where('employment_id', $input['filter']['employment_id']))
            ->distinct()->limit(500)->pluck('employment_id')->map(fn ($id): string => (string) $id)->all();
        $names = $this->names($ids);
        $rows = array_map(fn (string $id): array => ['person_name' => $names[$id] ?? null] + $this->bank->summary($id), $ids);
        usort($rows, fn (array $a, array $b): int => strcmp((string) $a['person_name'], (string) $b['person_name']));

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows)]]);
    }

    /** Mi bolsa: saldo, lotes y últimos movimientos propios. */
    public function mine(Request $request): JsonResponse
    {
        $employmentId = $this->clock->own($this->viewerPerson($request));
        $movements = DB::table('time_bank_entries')->where('employment_id', $employmentId)->orderByDesc('effective_on')->orderByDesc('created_at')->limit(200)->get();

        return response()->json(['data' => $this->bank->summary($employmentId) + [
            'movements' => $movements->map(fn ($e): array => TimeBank::present($e))->values()->all(),
        ]]);
    }

    /** BHO-5 · Sobretiempo por unidad, empresa o sede: pagado, compensado, pendiente y movimiento de la bolsa. */
    public function report(Request $request): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'group_by' => ['sometimes', 'in:'.implode(',', OvertimeReport::GROUPS)],
        ]);
        $query = DB::table('employments')->whereNull('employments.deleted_at');
        $this->scope->applyEmployment($query, $request, 'time.overtime_requests.view', 'employments.id');
        $rows = $this->report->build($query, (string) $input['from'], (string) $input['to'], (string) ($input['group_by'] ?? 'org_unit'));

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'from' => $input['from'], 'to' => $input['to'], 'group_by' => $input['group_by'] ?? 'org_unit']]);
    }

    private function visible(Request $request, string $employmentId, string $permission): string
    {
        $visible = DB::table('employments')->where('id', $employmentId);
        $this->scope->applyEmployment($visible, $request, $permission, 'employments.id');
        abort_unless($visible->exists(), 404);

        return $employmentId;
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->whereIn('e.id', $ids)
            ->get(['e.id', 'p.first_names', 'p.paternal_surname'])
            ->mapWithKeys(fn ($r): array => [(string) $r->id => trim($r->first_names.' '.$r->paternal_surname)])->all();
    }

    private function viewerPerson(Request $request): ?string
    {
        $user = $request->user();
        $person = $user === null ? null : DB::table('users')->where('id', $user->getAuthIdentifier())->value('person_id');

        return $person === null ? null : (string) $person;
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
