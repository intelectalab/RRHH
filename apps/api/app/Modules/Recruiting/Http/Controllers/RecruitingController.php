<?php

namespace App\Modules\Recruiting\Http\Controllers;

use App\Modules\Recruiting\Application\Applications;
use App\Modules\Recruiting\Application\Candidates;
use App\Modules\Recruiting\Application\Pipelines;
use App\Modules\Recruiting\Application\RecruitingMetrics;
use App\Modules\Recruiting\Application\RecruitingScope;
use App\Modules\Recruiting\Application\TalentPools;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * ATS-5 a ATS-7 · ATS-9 · Tablero, postulaciones, ficha del candidato, base de talento, plantillas de proceso,
 * costos e indicadores. El alcance (empresa y, para el jefe solicitante, solo sus vacantes) se aplica en la consulta;
 * fuera de él, 404. La pretensión salarial y los ajustes razonables son campos sensibles (config/sensitive_fields.php).
 */
final class RecruitingController
{
    public function __construct(
        private readonly Applications $applications,
        private readonly Candidates $candidates,
        private readonly Pipelines $pipelines,
        private readonly TalentPools $pools,
        private readonly RecruitingMetrics $metrics,
        private readonly RecruitingScope $scope,
        private readonly SensitiveFields $sensitive,
    ) {}

    // ---------- Plantillas de proceso ----------

    public function pipelines(): JsonResponse
    {
        $rows = $this->pipelines->list();

        return response()->json(['data' => $rows, 'meta' => self::meta(count($rows))]);
    }

    public function showPipeline(string $id): JsonResponse
    {
        abort_unless(self::uuid($id), 404);

        return response()->json(['data' => $this->pipelines->show($id)]);
    }

    public function storePipeline(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->pipelines->create($request->all(), $this->userId($request))], 201);
    }

    public function updatePipeline(Request $request, string $id): JsonResponse
    {
        abort_unless(self::uuid($id), 404);

        return response()->json(['data' => $this->pipelines->update($id, $request->all(), $this->userId($request))]);
    }

    // ---------- Tablero, postulaciones y acciones ----------

    public function board(Request $request, string $id): JsonResponse
    {
        $this->scope->assertRequisition($request, $id, 'recruiting.applications.view');

        return response()->json(['data' => $this->applications->board($id)]);
    }

    public function rejectionReasons(): JsonResponse
    {
        return response()->json(['data' => $this->applications->rejectionReasons()]);
    }

    public function applications(Request $request): JsonResponse
    {
        $q = DB::table('applications AS a')->join('job_requisitions AS r', 'r.id', '=', 'a.job_requisition_id')->whereNull('a.deleted_at');
        $this->scope->apply($q, $request, 'recruiting.applications.view');
        foreach (['requisition_id' => 'a.job_requisition_id', 'candidate_id' => 'a.candidate_id', 'status' => 'a.status'] as $f => $col) {
            $v = $request->query($f);
            if (is_string($v) && $v !== '') {
                abort_if($f !== 'status' && ! self::uuid($v), 422);
                $q->where($col, $v);
            }
        }
        if ($request->query('flagged') === 'true') {
            $q->where('a.flagged_for_review', true);
        }
        $rows = $q->orderByDesc('a.applied_at')->limit(500)->get(['a.*'])->map(fn ($a) => $this->applications->present($a))->values()->all();
        $rows = $this->sensitive->presentMany('Application', $rows, $this->permissions($request), 'api');

        return response()->json(['data' => $rows, 'meta' => self::meta(count($rows))]);
    }

    public function showApplication(Request $request, string $id): JsonResponse
    {
        $this->scope->assertApplication($request, $id, 'recruiting.applications.view');

        return $this->application($request, $this->applications->show($id));
    }

    public function storeApplication(Request $request): JsonResponse
    {
        $req = $request->input('requisition_id', $request->input('job_requisition_id'));
        abort_unless(is_string($req) && self::uuid($req), 422);
        $this->scope->assertRequisition($request, $req, 'recruiting.applications.create');

        return $this->application($request, $this->applications->addCandidate($request->all(), (string) $this->userId($request)), 201);
    }

    public function startReview(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'start-review', 'recruiting.applications.move_stage');
    }

    public function moveStage(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'move-stage', 'recruiting.applications.move_stage');
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'reject', 'recruiting.applications.reject');
    }

    public function withdraw(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'withdraw', 'recruiting.applications.withdraw');
    }

    private function act(Request $request, string $id, string $action, string $permission): JsonResponse
    {
        $this->scope->assertApplication($request, $id, $permission);

        return $this->application($request, $this->applications->transition($id, $action, $this->userId($request),
            $request->only(['stage_id', 'note', 'reason_code', 'message', 'reason'])));
    }

    // ---------- Ficha del candidato ----------

    public function candidates(Request $request): JsonResponse
    {
        $q = DB::table('candidates AS c')->whereNull('c.deleted_at');
        $userId = (string) $this->userId($request);
        if ($this->scope->assignedOnly($userId, 'recruiting.candidates.view')) {
            $q->whereExists(function (Builder $e) use ($request): void {
                $e->from('applications AS a')->join('job_requisitions AS r', 'r.id', '=', 'a.job_requisition_id')->whereColumn('a.candidate_id', 'c.id')->whereNull('a.deleted_at');
                $this->scope->apply($e, $request, 'recruiting.candidates.view');
            });
        }
        $term = $request->query('q');
        if (is_string($term) && trim($term) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($term)).'%';
            $q->where(fn (Builder $w) => $w->whereRaw("concat_ws(' ', c.first_names, c.surnames) ilike ?", [$like])->orWhere('c.email', 'ilike', $like));
        }
        $source = $request->query('source');
        if (is_string($source) && in_array($source, Candidates::SOURCES, true)) {
            $q->where('c.source', $source);
        }
        $rows = $q->orderByDesc('c.updated_at')->limit(500)->get(['c.*'])->map(fn ($c) => $this->candidates->present($c))->values()->all();
        $rows = $this->sensitive->presentMany('Candidate', $rows, $this->permissions($request), 'api');

        return response()->json(['data' => $rows, 'meta' => self::meta(count($rows))]);
    }

    public function showCandidate(Request $request, string $id): JsonResponse
    {
        $this->scope->assertCandidate($request, $id, 'recruiting.candidates.view');

        return $this->candidate($request, $this->candidates->present($this->candidates->find($id), true, $this->userId($request)));
    }

    public function storeCandidate(Request $request): JsonResponse
    {
        return $this->candidate($request, $this->candidates->create($request->all(), $this->userId($request)), 201);
    }

    public function updateCandidate(Request $request, string $id): JsonResponse
    {
        $this->scope->assertCandidate($request, $id, 'recruiting.candidates.update');
        $this->candidates->update($id, $request->except(['anonymized', 'anonymized_at', 'retention_until', 'person_id', 'employment_id', 'is_internal']), $this->userId($request));

        return $this->candidate($request, $this->candidates->present($this->candidates->find($id), true, $this->userId($request)));
    }

    public function addNote(Request $request, string $id): JsonResponse
    {
        $this->scope->assertCandidate($request, $id, 'recruiting.candidates.view');

        return $this->candidate($request, $this->candidates->addNote($id, $request->all(), (string) $this->userId($request)), 201);
    }

    public function anonymize(Request $request, string $id): JsonResponse
    {
        $this->scope->assertCandidate($request, $id, 'recruiting.candidates.anonymize');
        $reason = is_string($request->input('reason')) ? trim((string) $request->input('reason')) : '';
        abort_if($reason === '', 422, (string) trans('recruiting.candidates.reason_required'));

        return $this->candidate($request, $this->candidates->anonymize($id, $this->userId($request), $reason));
    }

    // ---------- Base de talento ----------

    public function talentSearch(Request $request): JsonResponse
    {
        $rows = $this->candidates->searchTalent($request->query());
        $rows = $this->sensitive->presentMany('Candidate', $rows, $this->permissions($request), 'api');

        return response()->json(['data' => $rows, 'meta' => self::meta(count($rows))]);
    }

    public function pools(): JsonResponse
    {
        $rows = $this->pools->list();

        return response()->json(['data' => $rows, 'meta' => self::meta(count($rows))]);
    }

    public function showPool(string $id): JsonResponse
    {
        return response()->json(['data' => $this->pools->show($id)]);
    }

    public function storePool(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->pools->create($request->all(), $this->userId($request))], 201);
    }

    public function updatePool(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->pools->update($id, $request->all(), $this->userId($request))]);
    }

    public function deletePool(string $id): Response
    {
        $this->pools->delete($id);

        return response()->noContent();
    }

    public function addPoolMembers(Request $request, string $id): JsonResponse
    {
        $ids = $request->input('candidate_ids');

        return response()->json(['data' => $this->pools->addMembers($id, is_array($ids) ? $ids : [], $this->userId($request))]);
    }

    public function removePoolMember(string $id, string $candidateId): JsonResponse
    {
        abort_unless(self::uuid($candidateId), 404);

        return response()->json(['data' => $this->pools->removeMember($id, $candidateId)]);
    }

    // ---------- Costos e indicadores ----------

    public function costs(Request $request, string $id): JsonResponse
    {
        $this->scope->assertRequisition($request, $id, 'recruiting.requisitions.view');

        return response()->json(['data' => $this->metrics->costs($id)]);
    }

    public function addCost(Request $request, string $id): JsonResponse
    {
        $this->scope->assertRequisition($request, $id, 'recruiting.requisitions.update');

        return response()->json(['data' => $this->metrics->addCost($id, $request->all(), $this->userId($request))], 201);
    }

    public function metrics(Request $request): JsonResponse
    {
        foreach (['requisition_id', 'recruiter_user_id'] as $f) {
            $v = $request->query($f);
            abort_if(is_string($v) && $v !== '' && ! self::uuid($v), 422);
        }
        $q = $this->scope->apply(DB::table('job_requisitions AS r'), $request, 'recruiting.requisitions.view');

        return response()->json(['data' => $this->metrics->compute($q, $request->query())]);
    }

    // ---------- Ayudantes ----------

    /**
     * @param  array<string, mixed>  $data
     */
    private function application(Request $request, array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->sensitive->present('Application', $data, $this->permissions($request), 'api')], $status);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function candidate(Request $request, array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->sensitive->present('Candidate', $data, $this->permissions($request), 'api', $data['person_id'] ?? null)], $status);
    }

    private function permissions(Request $request): EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions ? $p : new EffectivePermissions([], [], []);
    }

    private function userId(Request $request): ?string
    {
        $u = $request->user();

        return $u === null ? null : (string) $u->getAuthIdentifier();
    }

    private static function uuid(string $v): bool
    {
        return preg_match('/^[0-9a-f-]{36}$/i', $v) === 1;
    }

    /**
     * @return array{total: int, page: int, per_page: int, next_cursor: null}
     */
    private static function meta(int $n): array
    {
        return ['total' => $n, 'page' => 1, 'per_page' => max(1, $n), 'next_cursor' => null];
    }
}
