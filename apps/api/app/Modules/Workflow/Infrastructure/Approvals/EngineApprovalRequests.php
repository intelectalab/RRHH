<?php

namespace App\Modules\Workflow\Infrastructure\Approvals;

use App\Modules\Workflow\Application\ApprovalEngine;
use App\Modules\Workflow\Application\ApprovalRequestPresenter;
use App\Modules\Workflow\Infrastructure\Models\ApprovalRequest;
use App\Modules\Workflow\Infrastructure\Models\WorkflowStep;
use App\Modules\Workflow\Infrastructure\Models\WorkflowTask;
use App\Shared\Time\LocalDate;
use App\Shared\Workflow\ApprovalRequests;
use Illuminate\Support\Facades\DB;

/**
 * POS-3 · Implementación del puerto ApprovalRequests con el motor de aprobaciones (WFL-2).
 */
final class EngineApprovalRequests implements ApprovalRequests
{
    /** Estados en los que la aprobación sigue abierta y se puede cancelar. */
    private const OPEN = ['pending', 'running', 'escalated'];

    public function __construct(private readonly ApprovalEngine $engine, private readonly ApprovalRequestPresenter $presenter) {}

    public function start(string $subjectType, string $subjectId, string $requesterUserId, array $context = []): string
    {
        return $this->engine->start($subjectType, $subjectId, $requesterUserId, $context)->id;
    }

    public function cancel(string $approvalRequestId, ?string $reason): void
    {
        $request = ApprovalRequest::query()->find($approvalRequestId);
        if ($request instanceof ApprovalRequest && in_array((string) $request->status, self::OPEN, true)) {
            $this->engine->cancel($request, $reason);
        }
    }

    public function summary(string $approvalRequestId): ?array
    {
        $request = ApprovalRequest::query()->find($approvalRequestId);
        if (! $request instanceof ApprovalRequest) {
            return null;
        }
        $step = $request->current_step_id === null ? null : WorkflowStep::query()->whereKey($request->current_step_id)->first(['name', 'sort_order']);
        $names = [];
        if (in_array((string) $request->status, self::OPEN, true)) {
            $tasks = WorkflowTask::query()->where('workflow_instance_id', $request->id)->where('status', 'pending')->get();
            foreach ($tasks as $task) {
                if ($task->assignee_user_id !== null) {
                    $names[] = (string) DB::table('users')->where('id', $task->assignee_user_id)->value('display_name');
                } elseif ($task->assignee_role_id !== null) {
                    $names[] = (string) DB::table('roles')->where('id', $task->assignee_role_id)->value('name');
                }
            }
        }

        return [
            'id' => $request->id,
            'status' => (string) $request->status,
            'level' => $step === null ? null : (int) $step->sort_order,
            'level_name' => $step === null ? null : (string) $step->name,
            'pending_approvers' => array_values(array_unique(array_filter($names, fn (string $n) => $n !== ''))),
        ];
    }

    public function pendingFor(string $userId, string $subjectType): array
    {
        $query = ApprovalRequest::query()->where('subject_type', $subjectType)->whereIn('status', self::OPEN);
        // El mismo filtro que la bandeja «para mí» del centro de aprobaciones (sin aprobar lo propio).
        $this->presenter->applyScope($query, $userId, null, true);

        return array_values($query->orderBy('created_at')->get(['id', 'subject_id'])
            ->map(fn (ApprovalRequest $r): array => ['approval_request_id' => (string) $r->id, 'subject_id' => (string) $r->subject_id])->all());
    }

    public function pendingCountFor(string $userId): int
    {
        $query = ApprovalRequest::query()->whereIn('status', self::OPEN);
        $this->presenter->applyScope($query, $userId, null, true);

        return $query->count();
    }

    public function decide(string $approvalRequestId, string $userId, string $decision, ?string $comment): string
    {
        $request = ApprovalRequest::query()->findOrFail($approvalRequestId);

        return (string) $this->engine->decide($request, $userId, $decision, $comment)->status;
    }

    public function pendingApprovers(string $approvalRequestId): array
    {
        $request = ApprovalRequest::query()->find($approvalRequestId);
        if (! $request instanceof ApprovalRequest || ! in_array((string) $request->status, self::OPEN, true)) {
            return [];
        }
        $today = LocalDate::string();
        $users = [];
        foreach (WorkflowTask::query()->where('workflow_instance_id', $request->id)->where('workflow_step_id', $request->current_step_id)->where('status', 'pending')->get() as $task) {
            if ($task->assignee_user_id !== null) {
                $users[] = (string) $task->assignee_user_id;
            } elseif ($task->assignee_role_id !== null) {
                $users = array_merge($users, DB::table('user_roles')->where('role_id', $task->assignee_role_id)
                    ->where(fn ($v) => $v->whereNull('valid_from')->orWhere('valid_from', '<=', $today))
                    ->where(fn ($v) => $v->whereNull('valid_to')->orWhere('valid_to', '>=', $today))
                    ->pluck('user_id')->map(fn ($id): string => (string) $id)->all());
            }
        }

        return array_values(array_diff(array_unique($users), [(string) $request->started_by_user_id]));
    }
}
