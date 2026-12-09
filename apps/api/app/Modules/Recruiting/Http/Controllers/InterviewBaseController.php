<?php

namespace App\Modules\Recruiting\Http\Controllers;

use App\Modules\Recruiting\Application\InterviewScope;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Base de los controladores de entrevistas y ofertas: alcance por empresa de la vacante (en la consulta, 404 fuera de
 * él) y, para quien solo ve lo asignado, únicamente lo suyo.
 */
abstract class InterviewBaseController
{
    public function __construct(
        protected readonly DataScope $scope,
        protected readonly InterviewScope $assigned,
    ) {}

    /** Entrevistas visibles: alcance por empresa de la vacante y, con alcance asignado, solo las propias. */
    protected function interviewQuery(Request $request, string $permission): Builder
    {
        $q = DB::table('interviews as i')->join('applications as a', 'a.id', '=', 'i.application_id')
            ->join('job_requisitions as j', 'j.id', '=', 'a.job_requisition_id')->whereNull('i.deleted_at')->select('i.*');
        if ($this->assigned->onlyAssigned($this->userId($request), $permission)) {
            // «○» · Solo lo asignado: las entrevistas donde participa o las de sus vacantes, en cualquier empresa.
            $q->whereIn('i.id', $this->assigned->assignedInterviews($this->userId($request)));
        } else {
            $this->scope->applyLegalEntity($q, $request, $permission, 'j.legal_entity_id');
        }

        return $q;
    }

    protected function assertInterviewInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 && $this->interviewQuery($request, $permission)->where('i.id', $id)->exists(), 404);
    }

    protected function assertRequisitionInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('job_requisitions')->where('job_requisitions.id', $id)->whereNull('job_requisitions.deleted_at');
        $this->scope->applyLegalEntity($q, $request, $permission, 'job_requisitions.legal_entity_id');
        abort_unless($q->exists(), 404);
    }

    protected function assertApplicationInScope(Request $request, mixed $id, string $permission): void
    {
        if (! is_string($id) || preg_match('/^[0-9a-f-]{36}$/i', $id) !== 1) {
            return; // el caso de uso responde 422
        }
        $q = DB::table('applications as a')->join('job_requisitions as j', 'j.id', '=', 'a.job_requisition_id')->where('a.id', $id);
        $this->scope->applyLegalEntity($q, $request, $permission, 'j.legal_entity_id');
        if (! $q->exists() && DB::table('applications')->where('id', $id)->exists()) {
            abort(404);
        }
    }

    protected function permissions(Request $request): EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions ? $p : new EffectivePermissions([], [], []);
    }

    protected function userId(Request $request): string
    {
        $u = $request->user();

        return $u === null ? '' : (string) $u->getAuthIdentifier();
    }

    protected function origin(Request $request): string
    {
        return $request->getSchemeAndHttpHost();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    protected function page(array $rows): JsonResponse
    {
        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }
}
