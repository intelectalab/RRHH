<?php

namespace App\Modules\Recruiting\Http\Controllers;

use App\Modules\Recruiting\Application\JobPostings;
use App\Modules\Recruiting\Application\JobRequisitions;
use App\Shared\Audit\AuditLogger;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ATS-1 · ATS-2 · Vacantes y su publicación. El alcance por empresa se aplica en la consulta (404 fuera de él). El rango
 * salarial es un campo sensible: sin permiso de sueldos no viaja en la respuesta (config/sensitive_fields.php).
 */
final class JobRequisitionController
{
    public function __construct(
        private readonly JobRequisitions $requisitions,
        private readonly JobPostings $postings,
        private readonly DataScope $scope,
        private readonly SensitiveFields $sensitive,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $q = DB::table('job_requisitions')->whereNull('deleted_at');
        $this->scope->applyLegalEntity($q, $request, 'recruiting.requisitions.view', 'job_requisitions.legal_entity_id');
        foreach (['status', 'position_id', 'legal_entity_id'] as $f) {
            if (is_string($v = $request->query($f)) && $v !== '') {
                $q->where($f, $v);
            }
        }
        if (is_string($term = $request->query('q')) && $term !== '') {
            $q->where(fn ($w) => $w->where('title', 'ilike', '%'.$term.'%')->orWhere('code', 'ilike', '%'.$term.'%'));
        }
        $rows = $q->orderByDesc('created_at')->limit(500)->get()->map(fn ($r) => $this->requisitions->present($r))->values()->all();
        $rows = $this->sensitive->presentMany('JobRequisition', $rows, $this->permissions($request), 'api');

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function store(Request $request): JsonResponse
    {
        $entity = $request->input('legal_entity_id');
        $position = $request->input('position_id');
        if (is_string($position) && preg_match('/^[0-9a-f-]{36}$/i', $position) === 1) {
            $entity = DB::table('positions')->where('id', $position)->value('legal_entity_id') ?? $entity;
        }
        if (is_string($entity) && preg_match('/^[0-9a-f-]{36}$/i', $entity) === 1) {
            $q = DB::table('legal_entities')->where('legal_entities.id', $entity);
            $this->scope->applyLegalEntity($q, $request, 'recruiting.requisitions.create', 'legal_entities.id');
            abort_unless($q->exists(), 422);
        }

        return $this->one($request, $this->requisitions->create($request->all(), $this->userId($request)), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->inScope($request, $id, 'recruiting.requisitions.view');

        return $this->one($request, $this->requisitions->show($id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->inScope($request, $id, 'recruiting.requisitions.update');

        return $this->one($request, $this->requisitions->update($id, $request->except(['status']), $this->userId($request)));
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'submit', 'recruiting.requisitions.submit');
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'approve', 'recruiting.requisitions.approve');
    }

    public function return(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'return', 'recruiting.requisitions.approve');
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'publish', 'recruiting.requisitions.publish');
    }

    public function hold(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'hold', 'recruiting.requisitions.hold');
    }

    public function close(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'close', 'recruiting.requisitions.close');
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'cancel', 'recruiting.requisitions.close');
    }

    // ---------- ATS-3 · Configuración del portal ----------

    public function careerSite(): JsonResponse
    {
        return response()->json(['data' => $this->postings->careerSite()]);
    }

    public function updateCareerSite(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->postings->updateCareerSite($request->all(), $this->userId($request), $this->audit)]);
    }

    private function act(Request $request, string $id, string $action, string $permission): JsonResponse
    {
        $this->inScope($request, $id, $permission);
        $input = $request->only(['reason', 'channels', 'job_boards', 'opens_at', 'closes_on', 'show_salary']);

        return $this->one($request, $this->requisitions->transition($id, $action, $this->userId($request), $input));
    }

    private function inScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('job_requisitions')->where('job_requisitions.id', $id)->whereNull('job_requisitions.deleted_at');
        $this->scope->applyLegalEntity($q, $request, $permission, 'job_requisitions.legal_entity_id');
        abort_unless($q->exists(), 404);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function one(Request $request, array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->sensitive->present('JobRequisition', $data, $this->permissions($request), 'api')], $status);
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
}
