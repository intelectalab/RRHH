<?php

namespace App\Modules\Onboarding\Application;

use App\Modules\Onboarding\Domain\OnboardingProcessStateMachine;
use App\Modules\Onboarding\Domain\OnboardingTaskStateMachine;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingProcess;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingTask;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingTemplateTask;
use App\Modules\Onboarding\Infrastructure\Models\PreboardingSubmission;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Labor\MasterData;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ONB-4 · Ejecución del proceso de onboarding (ME-08).
 *
 * - El alta (employee.hired) crea o inicia el proceso sin intervención: toma la plantilla que corresponde
 *   (RN-ONB-01), crea sus tareas con fecha desde el ingreso (RN-ONB-02) y responsable resuelto (RN-ONB-03).
 * - Cada responsable completa sus tareas desde su bandeja de pendientes; el avance es lo completado sobre lo
 *   vigente, ponderado por peso (RN-ONB-05). No se cierra con tareas obligatorias pendientes (RN-ONB-04).
 * - Pausar suspende plazos; reanudar corre las fechas pendientes lo que duró la pausa. Cancelar (o el ingreso
 *   anulado, o el cese) anula las tareas pendientes (RN-ONB-07).
 */
final class ProcessService
{
    public function __construct(
        private readonly OnboardingProcessStateMachine $machine,
        private readonly OnboardingTaskStateMachine $tasks,
        private readonly TemplateService $templates,
        private readonly AssigneeResolver $assignees,
        private readonly MasterData $masterData,
        private readonly OutboxWriter $outbox,
        private readonly AuditLogger $audit,
        private readonly FollowUpService $followUp,
    ) {}

    /**
     * employee.hired · Inicia el proceso de la relación (el del pre-ingreso, si lo hubo) o lo crea para un alta
     * directa. Idempotente: un proceso ya iniciado no se toca.
     *
     * @param  array<string, mixed>  $payload
     */
    public function startForHire(array $payload): ?OnboardingProcess
    {
        $employmentId = (string) ($payload['employment_id'] ?? $payload['employee_id'] ?? '');
        if ($employmentId === '') {
            return null;
        }

        return DB::transaction(function () use ($employmentId, $payload): OnboardingProcess {
            $process = OnboardingProcess::query()->where('kind', 'onboarding')->where('employment_id', $employmentId)->lockForUpdate()->first();
            if ($process instanceof OnboardingProcess && $process->status !== 'preboarding') {
                return $process;
            }
            $hireDate = (string) ($payload['hire_date'] ?? LocalDate::string());
            if (! $process instanceof OnboardingProcess) {
                $process = new OnboardingProcess;
                $process->fill(['kind' => 'onboarding', 'employment_id' => $employmentId, 'person_id' => $payload['person_id'] ?? null,
                    'legal_entity_id' => $payload['legal_entity_id'] ?? null, 'reference_date' => $hireDate, 'status' => 'preboarding'])->save();
            }

            return $this->start($process, $hireDate);
        });
    }

    /** ME-08 · iniciar: plantilla, tareas fechadas con responsable y avance inicial. */
    public function start(OnboardingProcess $process, string $hireDate): OnboardingProcess
    {
        $next = $this->machine->getNextState((string) $process->status, OnboardingProcessStateMachine::START);
        $assignment = $this->masterData->at((string) $process->employment_id, $hireDate) ?? [];
        $template = $this->templates->match([
            'legal_entity_id' => $assignment['legal_entity_id'] ?? $process->legal_entity_id, 'site_id' => $assignment['site_id'] ?? null,
            'org_unit_id' => $assignment['org_unit_id'] ?? null, 'job_profile_id' => $assignment['job_profile_id'] ?? null,
        ]);
        $context = ['employment_id' => $process->employment_id, 'manager_employment_id' => $assignment['manager_employment_id'] ?? null,
            'buddy_employment_id' => $process->buddy_employment_id];
        $created = [];
        if ($template !== null) {
            $base = CarbonImmutable::parse($hireDate);
            foreach (OnboardingTemplateTask::query()->where('onboarding_template_id', $template->id)->orderBy('sort_order')->get() as $t) {
                $task = new OnboardingTask;
                $task->fill([
                    'onboarding_process_id' => $process->id, 'onboarding_template_task_id' => $t->id, 'title' => $t->title,
                    'description' => $t->description, 'task_kind' => $t->task_kind, 'assignee_kind' => $t->assignee_kind,
                    'assignee_user_id' => $this->assignees->resolve((string) $t->assignee_kind, $t->assignee_role_id, $t->config, $context),
                    'offset_days' => (int) $t->offset_days, 'due_on' => $base->addDays((int) $t->offset_days)->toDateString(),
                    'status' => 'pending', 'is_required' => (bool) $t->is_required, 'weight' => (int) $t->weight,
                    'is_compliance' => (bool) $t->is_compliance, 'sort_order' => (int) $t->sort_order,
                ])->save();
                $created[] = $task;
            }
        }
        $process->forceFill(['status' => $next, 'onboarding_template_id' => $template?->id, 'reference_date' => $hireDate,
            'legal_entity_id' => $process->legal_entity_id ?? ($assignment['legal_entity_id'] ?? null), 'started_at' => now()])->save();
        $this->refreshProgress($process);
        // ONB-5 · Hitos de seguimiento (30, 60 y 90 días por defecto) desde el ingreso.
        $this->followUp->createCheckpoints($process->refresh());
        $this->audit->record('onboarding.process.start', 'onboarding_process', (string) $process->id, ['status' => 'preboarding'],
            ['status' => $next, 'template_id' => $template?->id, 'tasks' => count($created)]);
        $this->outbox->record(DomainEventTypes::ONBOARDING_STARTED, 'onboarding_process', (string) $process->id, [
            'process_id' => $process->id, 'employment_id' => $process->employment_id, 'template_id' => $template?->id, 'tasks' => count($created),
        ]);
        foreach ($created as $task) {
            $this->assigned($task);
        }

        return $process->refresh();
    }

    public function completeTask(OnboardingProcess $process, OnboardingTask $task, string $userId, ?string $note): OnboardingTask
    {
        $this->assertRunning($process);
        if ($task->subject_type === 'probation_review') {
            // ONB-6 · La tarea del periodo de prueba se cierra al enviar (o decidir) la evaluación, no a mano.
            throw new AyniException('probation_review_pending', 409, (string) trans('onboarding.probation.complete_via_review'));
        }
        $next = $this->tasks->getNextState((string) $task->status, OnboardingTaskStateMachine::COMPLETE);

        return DB::transaction(function () use ($process, $task, $userId, $note, $next): OnboardingTask {
            $from = (string) $task->status;
            $task->forceFill(['status' => $next, 'completed_at' => now(), 'completed_by_user_id' => $userId, 'completion_note' => $note])->save();
            $progress = $this->refreshProgress($process);
            $this->audit->record('onboarding.task.complete', 'onboarding_task', (string) $task->id, ['status' => $from], ['status' => $next, 'note' => $note]);
            $this->outbox->record(DomainEventTypes::ONBOARDING_TASK_COMPLETED, 'onboarding_process', (string) $process->id, [
                'process_id' => $process->id, 'task_id' => $task->id, 'progress' => $progress,
            ]);

            return $task->refresh();
        });
    }

    public function skipTask(OnboardingProcess $process, OnboardingTask $task, string $reason): OnboardingTask
    {
        $this->assertRunning($process);
        $next = $this->tasks->getNextState((string) $task->status, OnboardingTaskStateMachine::SKIP);

        return DB::transaction(function () use ($process, $task, $reason, $next): OnboardingTask {
            $from = (string) $task->status;
            $task->forceFill(['status' => $next, 'skip_reason' => $reason])->save();
            $this->refreshProgress($process);
            // RN-ONB-09 · Omitir una tarea de cumplimiento deja constancia del motivo.
            $this->audit->record($task->is_compliance ? 'onboarding.task.compliance_skipped' : 'onboarding.task.skip', 'onboarding_task', (string) $task->id,
                ['status' => $from], ['status' => $next], $reason);

            return $task->refresh();
        });
    }

    public function pause(OnboardingProcess $process, string $reason): OnboardingProcess
    {
        return $this->transition($process, OnboardingProcessStateMachine::PAUSE, $reason, ['paused_at' => now(), 'status_reason' => $reason],
            DomainEventTypes::ONBOARDING_PAUSED, ['reason' => $reason]);
    }

    /** Reanudar corre las fechas de las tareas pendientes lo que duró la pausa (ME-08). */
    public function resume(OnboardingProcess $process): OnboardingProcess
    {
        return DB::transaction(function () use ($process): OnboardingProcess {
            $days = $process->paused_at === null ? 0 : (int) CarbonImmutable::parse($process->paused_at)->startOfDay()->diffInDays(now()->startOfDay());
            if ($days > 0) {
                foreach (OnboardingTask::query()->where('onboarding_process_id', $process->id)->whereIn('status', ['pending', 'in_progress'])->whereNotNull('due_on')->get() as $task) {
                    $task->forceFill(['due_on' => CarbonImmutable::parse($task->due_on)->addDays($days)->toDateString()])->save();
                }
            }

            return $this->transition($process, OnboardingProcessStateMachine::RESUME, null, ['paused_at' => null, 'status_reason' => null],
                DomainEventTypes::ONBOARDING_RESUMED, ['shifted_days' => $days]);
        });
    }

    /** RN-ONB-04 · Cerrar exige todas las tareas obligatorias completas. */
    public function complete(OnboardingProcess $process): OnboardingProcess
    {
        $this->machine->getNextState((string) $process->status, OnboardingProcessStateMachine::COMPLETE);
        $pending = OnboardingTask::query()->where('onboarding_process_id', $process->id)->where('is_required', true)->whereIn('status', ['pending', 'in_progress', 'blocked'])->count();
        if ($pending > 0) {
            throw new AyniException('required_tasks_pending', 422, (string) trans('onboarding.processes.required_pending', ['count' => $pending]));
        }

        return $this->transition($process, OnboardingProcessStateMachine::COMPLETE, null, ['completed_at' => now()],
            DomainEventTypes::ONBOARDING_COMPLETED, ['employment_id' => $process->employment_id]);
    }

    /** RN-ONB-07 · Cancelar anula las tareas pendientes y cierra el acceso de pre-ingreso. */
    public function cancel(OnboardingProcess $process, string $reason): OnboardingProcess
    {
        return DB::transaction(function () use ($process, $reason): OnboardingProcess {
            OnboardingTask::query()->where('onboarding_process_id', $process->id)->whereIn('status', ['pending', 'in_progress', 'blocked'])
                ->update(['status' => 'skipped', 'skip_reason' => $reason, 'updated_at' => now()]);
            PreboardingSubmission::query()->where('onboarding_process_id', $process->id)
                ->update(['session_token_hash' => null, 'session_expires_at' => null, 'code_hash' => null, 'expires_at' => now(), 'updated_at' => now()]);

            return $this->transition($process, OnboardingProcessStateMachine::CANCEL, $reason, ['cancelled_at' => now(), 'status_reason' => $reason],
                DomainEventTypes::ONBOARDING_CANCELLED, ['reason' => $reason]);
        });
    }

    /**
     * RN-ONB-05 · ONB-5 · Avance ponderado por peso sobre las tareas obligatorias vigentes (las omitidas no cuentan); si
     * la plantilla no marca ninguna como obligatoria, sobre todas.
     */
    public function refreshProgress(OnboardingProcess $process): int
    {
        $rows = OnboardingTask::query()->where('onboarding_process_id', $process->id)->where('status', '!=', 'skipped')->get(['status', 'weight', 'is_required']);
        if ($rows->contains(fn (OnboardingTask $t): bool => (bool) $t->is_required)) {
            $rows = $rows->filter(fn (OnboardingTask $t): bool => (bool) $t->is_required);
        }
        $total = (int) $rows->sum('weight');
        $done = (int) $rows->where('status', 'done')->sum('weight');
        $pct = $total === 0 ? 0 : intdiv($done * 100, $total);
        if ((int) $process->progress_pct !== $pct) {
            $process->forceFill(['progress_pct' => $pct])->save();
        }

        return $pct;
    }

    private function assertRunning(OnboardingProcess $process): void
    {
        if ($process->status !== 'in_progress') {
            throw new InvalidTransitionException((string) $process->status, $this->machine->allowedActions((string) $process->status), (string) trans('onboarding.processes.not_running'));
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $payload
     */
    private function transition(OnboardingProcess $process, string $action, ?string $reason, array $changes, string $event, array $payload): OnboardingProcess
    {
        $from = (string) $process->status;
        $next = $this->machine->getNextState($from, $action);

        return DB::transaction(function () use ($process, $action, $reason, $changes, $event, $payload, $from, $next): OnboardingProcess {
            $process->forceFill(['status' => $next] + $changes)->save();
            $this->audit->record('onboarding.process.'.$action, 'onboarding_process', (string) $process->id, ['status' => $from], ['status' => $next], $reason);
            $this->outbox->record($event, 'onboarding_process', (string) $process->id, ['process_id' => $process->id] + $payload);

            return $process->refresh();
        });
    }

    private function assigned(OnboardingTask $task): void
    {
        if ($task->assignee_user_id === null) {
            return;
        }
        $this->outbox->record(DomainEventTypes::ONBOARDING_TASK_ASSIGNED, 'onboarding_task', (string) $task->id, [
            'process_id' => $task->onboarding_process_id, 'task_id' => $task->id, 'assignee_user_id' => $task->assignee_user_id,
            'due_on' => $task->due_on?->toDateString(),
        ]);
    }
}
