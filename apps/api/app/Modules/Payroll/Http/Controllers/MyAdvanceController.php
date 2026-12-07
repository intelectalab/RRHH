<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Modules\Payroll\Application\Loans\SalaryAdvances;
use App\Shared\Exceptions\AyniException;
use App\Shared\SelfService\OwnEmployments;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * PRE-4 · Adelanto de sueldo desde el portal: el colaborador ve cuánto puede pedir (días devengados × tope de la
 * política − lo ya otorgado), lo pide y, dentro del tope y de la frecuencia, queda aprobado sin revisión manual.
 * Solo sobre sus propias relaciones (RN-ESS-01: otra responde 404); una relación de solo lectura no pide.
 */
final class MyAdvanceController
{
    public function __construct(
        private readonly SalaryAdvances $advances,
        private readonly OwnEmployments $own,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $ids = array_map(fn (array $e): string => $e['id'], $this->own->list($this->userId($request)));
        $rows = DB::table('salary_advances')->whereIn('employment_id', $ids)->whereNull('deleted_at')->orderByDesc('created_at')->limit(240)->get();

        return response()->json(['data' => $rows->map(fn ($a) => $this->advances->present($a))->values()->all()]);
    }

    public function available(Request $request): JsonResponse
    {
        $data = $request->validate(['employment_id' => ['sometimes', 'nullable', 'uuid'], 'period_code' => ['sometimes', 'nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $emp = $this->employment($request, $data['employment_id'] ?? null);
        $period = (string) ($data['period_code'] ?? CarbonImmutable::now()->format('Y-m'));

        return response()->json(['data' => ['employment_id' => $emp['id']] + $this->advances->available($emp['id'], $emp['legal_entity_id'], $period)]);
    }

    public function store(Request $request): JsonResponse
    {
        $emp = $this->employment($request, $request->input('employment_id'));
        if ($emp['read_only']) {
            throw new AyniException('read_only_employment', 422, (string) trans('payroll.advances.read_only'));
        }
        $input = $request->only(['amount', 'channel', 'period_code']);
        $created = $this->advances->create(['employment_id' => $emp['id'], 'kind' => 'earned_wage'] + $input, $this->userId($request));

        return response()->json(['data' => $created], 201);
    }

    /**
     * @return array{id: string, person_id: string, legal_entity_id: string, legal_entity_name: string|null, employee_code: string, status: string, hire_date: string, termination_date: string|null, read_only: bool}
     */
    private function employment(Request $request, mixed $requested): array
    {
        $emp = $this->own->pick($this->userId($request), $requested);
        if ($emp === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $emp;
    }

    private function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
