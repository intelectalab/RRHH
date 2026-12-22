<?php

namespace App\Modules\Compensation\Http\Controllers;

use App\Modules\Compensation\Application\CompensationAccess;
use App\Modules\Compensation\Application\TotalCompensation;
use App\Shared\Exceptions\AyniException;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\LocalDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * COM-1 · Compensación total con historia. Los montos son sueldo: exigen el permiso de compensaciones (regla 6) y
 * cada lectura queda en el registro de accesos (regla 7). El propio colaborador la ve solo si la política lo permite.
 */
final class TotalCompensationController
{
    public function __construct(
        private readonly TotalCompensation $total,
        private readonly CompensationAccess $access,
        private readonly ParameterResolver $parameters,
    ) {}

    public function show(Request $request, string $employmentId): JsonResponse
    {
        $input = $request->validate(['as_of' => ['sometimes', 'date_format:Y-m-d']]);
        $userId = $this->access->userId($request);
        $employment = $this->access->requireEmployment($userId, 'people.compensations.view', $employmentId);
        $data = $this->total->of($employmentId, (string) ($input['as_of'] ?? LocalDate::string()));
        $this->access->logAccess($userId, 'TotalCompensation', $employmentId, (string) $employment->person_id, ['base_salary', 'components', 'annual_paid', 'history']);

        return response()->json(['data' => $data]);
    }

    public function mine(Request $request): JsonResponse
    {
        $this->access->requireModule();
        $input = $request->validate(['as_of' => ['sometimes', 'date_format:Y-m-d']]);
        $userId = $this->access->userId($request);
        $own = $this->access->ownEmployments($userId);
        $rows = [];
        foreach ($own as $employmentId) {
            $entity = DB::table('employments')->where('id', $employmentId)->value('legal_entity_id');
            if ($this->parameters->value('compensaciones.colaborador_ve_compensacion_total', $entity === null ? null : (string) $entity) !== true) {
                continue;
            }
            $rows[] = $this->total->of($employmentId, (string) ($input['as_of'] ?? LocalDate::string()));
        }
        if ($own !== [] && $rows === []) {
            throw new AyniException('business_rule_violated', 422, (string) trans('compensation.total.not_allowed'), [], ['rule' => 'compensaciones.colaborador_ve_compensacion_total']);
        }

        return response()->json(['data' => $rows]);
    }
}
