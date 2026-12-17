<?php

namespace App\Modules\Recruiting\Http\Controllers;

use App\Modules\Recruiting\Application\ExternalAssessments;
use App\Modules\Recruiting\Application\RecruitingScope;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** INT-7 · Evaluaciones externas y verificaciones de antecedentes en la ficha del candidato. */
final class ExternalAssessmentController
{
    public function __construct(private readonly ExternalAssessments $assessments, private readonly RecruitingScope $scope) {}

    public function index(Request $request, string $id): JsonResponse
    {
        $this->scope->assertCandidate($request, $id, 'integrations.assessments.view');
        $rows = $this->assessments->forCandidate($id, true);
        // Regla 7: leer el resultado (dato sensible) deja constancia en el registro de accesos.
        $read = array_values(array_filter($rows, fn (array $r): bool => $r['result'] !== null));
        if ($read !== []) {
            $u = $request->user();
            DB::table('data_access_logs')->insert(array_map(fn (array $r): array => ['tenant_id' => TenancyScope::requireTenant(), 'user_id' => $u === null ? null : (string) $u->getAuthIdentifier(),
                'access_kind' => 'api', 'data_category' => 'other', 'subject_person_id' => null, 'entity_type' => 'ExternalAssessment', 'entity_id' => $r['id'],
                'fields' => '{result}', 'ip' => $request->ip(), 'occurred_at' => now()->format('Y-m-d H:i:s.uP')], $read));
        }

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $this->scope->assertCandidate($request, $id, 'integrations.assessments.request');
        $u = $request->user();
        abort_if($u === null, 401);

        return response()->json(['data' => $this->assessments->request($id, $request->all(), (string) $u->getAuthIdentifier())], 201);
    }
}
