<?php

namespace App\Modules\Compensation\Http\Controllers;

use App\Modules\Compensation\Application\CompensationAccess;
use App\Modules\Compensation\Application\PayEquity;
use App\Shared\Exceptions\AyniException;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * COM-7 · COM-8 · Igualdad salarial: cuadro de categorías, política salarial con acuse y reporte de brecha.
 * Los promedios del reporte son datos de sueldo: su lectura queda en el registro de accesos (regla 7).
 */
final class PayEquityController
{
    public function __construct(
        private readonly PayEquity $equity,
        private readonly CompensationAccess $access,
    ) {}

    public function categoryChart(): JsonResponse
    {
        return response()->json(['data' => $this->equity->categoryChart()]);
    }

    public function policies(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.legal_entity_id' => ['sometimes', 'uuid'], 'filter.status' => ['sometimes', 'in:draft,published,archived']]);
        $f = $input['filter'] ?? [];
        $rows = DB::table('salary_policies')->whereNull('deleted_at')
            ->when(isset($f['legal_entity_id']), fn ($q) => $q->where('legal_entity_id', $f['legal_entity_id']))
            ->when(isset($f['status']), fn ($q) => $q->where('status', $f['status']))
            ->orderByDesc('version')->get()->map(fn (\stdClass $p): array => $this->equity->presentPolicy($p))->all();

        return response()->json(['data' => array_values($rows)]);
    }

    public function storePolicy(Request $request): JsonResponse
    {
        $input = $request->validate($this->policyRules(true));

        return response()->json(['data' => $this->equity->presentPolicy($this->equity->createPolicy($input))], 201);
    }

    public function updatePolicy(Request $request, string $id): JsonResponse
    {
        $policy = $this->equity->findPolicy($id);
        $input = $request->validate($this->policyRules(false));

        return response()->json(['data' => $this->equity->presentPolicy($this->equity->updatePolicy($policy, $input))]);
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return response()->json(['data' => $this->equity->presentPolicy($this->equity->publish($this->equity->findPolicy($id), $userId))]);
    }

    public function communications(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.salary_policy_id' => ['sometimes', 'uuid'],
            'filter.employment_id' => ['sometimes', 'uuid'],
            'filter.acknowledged' => ['sometimes', 'in:0,1,true,false'],
            'filter.trigger_kind' => ['sometimes', 'in:hire,position_change,salary_change,policy_update'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $userId = $this->access->userId($request);
        $f = $input['filter'] ?? [];
        $q = $this->communicationQuery()
            ->when(isset($f['salary_policy_id']), fn ($w) => $w->where('c.salary_policy_id', $f['salary_policy_id']))
            ->when(isset($f['employment_id']), fn ($w) => $w->where('c.employment_id', $f['employment_id']))
            ->when(isset($f['trigger_kind']), fn ($w) => $w->where('c.trigger_kind', $f['trigger_kind']))
            ->when(isset($f['acknowledged']), fn ($w) => in_array($f['acknowledged'], ['1', 'true'], true) ? $w->whereNotNull('c.acknowledged_at') : $w->whereNull('c.acknowledged_at'));
        $this->access->applyScope($q, $userId, 'compensation.pay_equity.view', 'c.employment_id');
        $total = (clone $q)->count();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);
        $rows = $q->orderByDesc('c.communicated_at')->forPage($page, $perPage)->get()->map(fn (\stdClass $c): array => $this->equity->presentCommunication($c))->all();

        return response()->json(['data' => array_values($rows), 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]]);
    }

    public function myCommunications(Request $request): JsonResponse
    {
        $this->access->requireModule();
        $userId = $this->access->userId($request);
        $rows = $this->communicationQuery()->whereIn('c.employment_id', $this->access->ownEmployments($userId))
            ->orderByRaw('c.acknowledged_at IS NOT NULL')->orderByDesc('c.communicated_at')->get()
            ->map(fn (\stdClass $c): array => $this->equity->presentCommunication($c))->all();

        return response()->json(['data' => array_values($rows)]);
    }

    public function acknowledge(Request $request, string $id): JsonResponse
    {
        $this->access->requireModule();
        $userId = $this->access->userId($request);
        // Primero el recurso (404 si no es propio o es de otra organización), luego la validación.
        if (! DB::table('salary_policy_communications')->where('id', $id)->whereIn('employment_id', $this->access->ownEmployments($userId))->exists()) {
            throw new AyniException('not_found', 404, (string) trans('compensation.equity.communication_not_found'));
        }
        $input = $request->validate(['full_name' => ['required', 'string', 'min:3', 'max:200']]);
        $c = $this->equity->acknowledge($id, $this->access->ownEmployments($userId), (string) $input['full_name'], $request->ip(), $request->userAgent());

        return response()->json(['data' => $this->equity->presentCommunication($c)]);
    }

    public function liveReport(Request $request): JsonResponse
    {
        $input = $request->validate(['legal_entity_id' => ['required', 'uuid'], 'as_of' => ['sometimes', 'date_format:Y-m-d']]);
        $userId = $this->access->userId($request);
        $data = $this->equity->compute((string) $input['legal_entity_id'], (string) ($input['as_of'] ?? LocalDate::string()));
        $this->access->logAccess($userId, 'PayEquityReport', null, null, ['avg_salary', 'median_salary', 'gap_pct']);

        return response()->json(['data' => $data]);
    }

    public function reports(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.legal_entity_id' => ['sometimes', 'uuid']]);
        $f = $input['filter'] ?? [];
        $rows = DB::table('pay_equity_reports')->when(isset($f['legal_entity_id']), fn ($q) => $q->where('legal_entity_id', $f['legal_entity_id']))
            ->orderByDesc('reference_date')->get()->map(fn (\stdClass $r): array => $this->equity->presentReport($r, false))->all();

        return response()->json(['data' => array_values($rows)]);
    }

    public function storeReport(Request $request): JsonResponse
    {
        $input = $request->validate([
            'legal_entity_id' => ['required', 'uuid'],
            'reference_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $userId = $this->access->userId($request);
        $report = $this->equity->createReport($input, $userId);
        $this->access->logAccess($userId, 'PayEquityReport', (string) $report->id, null, ['avg_salary', 'median_salary', 'gap_pct']);

        return response()->json(['data' => $this->equity->presentReport($report, true)], 201);
    }

    public function showReport(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        $report = $this->equity->findReport($id);
        $this->access->logAccess($userId, 'PayEquityReport', (string) $report->id, null, ['avg_salary', 'median_salary', 'gap_pct']);

        return response()->json(['data' => $this->equity->presentReport($report, true)]);
    }

    public function justifyLine(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);
        if (! DB::table('pay_equity_report_lines')->where('id', $id)->exists()) {
            throw new AyniException('not_found', 404, (string) trans('compensation.equity.report_not_found'));
        }
        $input = $request->validate([
            'justification' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'objective_criteria' => ['sometimes', 'array'],
            'objective_criteria.*' => ['in:experience,education,tenure,performance,responsibility,market,other'],
            'correction_plan' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'correction_due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        if (! array_key_exists('justification', $input) && ! array_key_exists('correction_plan', $input)) {
            throw new AyniException('validation_failed', 422, (string) trans('compensation.equity.justification_or_plan'), [['field' => 'justification', 'rule' => 'required_without', 'message' => (string) trans('compensation.equity.justification_or_plan')]]);
        }
        $line = $this->equity->justify($id, $input, $userId);

        return response()->json(['data' => $this->equity->presentReport($this->equity->findReport((string) $line->pay_equity_report_id), true)]);
    }

    public function finalize(Request $request, string $id): JsonResponse
    {
        $userId = $this->access->userId($request);

        return response()->json(['data' => $this->equity->presentReport($this->equity->finalize($this->equity->findReport($id), $userId), true)]);
    }

    private function communicationQuery(): Builder
    {
        return DB::table('salary_policy_communications as c')->join('salary_policies as s', 's.id', '=', 'c.salary_policy_id')
            ->join('employments as e', 'e.id', '=', 'c.employment_id')->join('people as p', 'p.id', '=', 'e.person_id')
            ->select(['c.*', 's.title as policy_title', 's.version as policy_version', 's.criteria as policy_criteria',
                DB::raw("concat_ws(' ', p.first_names, p.paternal_surname, p.maternal_surname) as full_name")]);
    }

    /**
     * @return array<string, mixed>
     */
    private function policyRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'legal_entity_id' => [$creating ? 'required' : 'prohibited', 'uuid'],
            'title' => [$req, 'string', 'min:3', 'max:200'],
            'criteria' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'document_id' => ['sometimes', 'nullable', 'uuid', 'exists:documents,id'],
            'valid_from' => [$req, 'date_format:Y-m-d'],
        ];
    }
}
