<?php

namespace App\Modules\Offboarding\Application;

use App\Modules\Offboarding\Domain\OffboardingStateMachine;
use App\Modules\Offboarding\Domain\OffboardingTaskStateMachine;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingProcess;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingTask;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Identity\FormerEmployeeAccess;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * OFF-1 a OFF-5 · Proceso de salida (ME-09).
 *
 * - Nace del cese registrado (COL-11, evento offboarding.started; RN-OFF-01) en «Iniciado».
 * - Planificar (Iniciado → En curso) exige la carta, y en un despido la carta de imputación de cargos y un caso
 *   disciplinario cerrado con esa medida o una justificación de RRHH (RN-OFF-07); con reportes directos o aprobaciones
 *   pendientes, un sucesor (RN-OFF-03). Crea las tareas de la plantilla del motivo y del puesto (OFF-2).
 * - La liquidación, los documentos de cese y la desactivación de accesos se completan solos (OFF-4, OFF-5); la
 *   devolución de activos queda abierta mientras haya activos sin devolver (RN-OFF-04).
 * - Con las obligatorias completas y la liquidación sin pagar pasa a «Pendiente de liquidación»; se cierra solo con la
 *   liquidación pagada y los documentos de cese entregados (RN-OFF-06).
 * - El cálculo de la liquidación es de M-LIQ: aquí solo se lee su estado.
 */
final class OffboardingProcesses
{
    public function __construct(
        private readonly OffboardingStateMachine $machine,
        private readonly OffboardingTaskStateMachine $tasks,
        private readonly OffboardingTemplates $templates,
        private readonly FormerEmployeeAccess $access,
        private readonly ParameterResolver $parameters,
        private readonly OutboxWriter $outbox,
        private readonly AuditLogger $audit,
    ) {}

    /** RN-OFF-01 · Abre (una sola vez) el proceso del cese registrado. */
    public function open(string $terminationId): ?OffboardingProcess
    {
        $existing = OffboardingProcess::query()->where('termination_id', $terminationId)->first();
        if ($existing !== null) {
            return $existing;
        }
        $t = DB::table('terminations as t')->join('employments as e', 'e.id', '=', 't.employment_id')->where('t.id', $terminationId)
            ->whereNull('t.deleted_at')->first(['t.id', 't.employment_id', 't.last_working_day', 't.status', 'e.person_id']);
        if ($t === null || $t->status === 'cancelled') {
            return null;
        }
        $process = new OffboardingProcess;
        $process->fill(['kind' => 'offboarding', 'employment_id' => $t->employment_id, 'person_id' => $t->person_id, 'termination_id' => $t->id,
            'reference_date' => substr((string) $t->last_working_day, 0, 10), 'status' => 'not_started', 'progress_pct' => 0])->save();
        $this->audit->record('offboarding.process.opened', 'offboarding_process', (string) $process->id, null, ['status' => 'not_started', 'termination_id' => $t->id]);

        return $process;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(OffboardingProcess $process, array $input): OffboardingProcess
    {
        if (in_array($process->status, ['completed', 'cancelled'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('offboarding.process.closed'));
        }
        $employment = (string) $process->employment_id;
        $person = (string) $process->person_id;
        foreach (['letter_document_id', 'charge_letter_document_id'] as $k) {
            if (isset($input[$k]) && ! DB::table('documents')->where('id', $input[$k])->whereNull('deleted_at')
                ->where(fn ($q) => $q->where('employment_id', $employment)->orWhere('owner_person_id', $person))->exists()) {
                throw new AyniException('validation_failed', 422, (string) trans('offboarding.process.document_unknown'), [['field' => $k, 'rule' => 'exists', 'message' => (string) trans('offboarding.process.document_unknown')]]);
            }
        }
        if (isset($input['successor_employment_id']) && ($input['successor_employment_id'] === $employment
            || ! DB::table('employments')->where('id', $input['successor_employment_id'])->whereIn('status', ['active', 'suspended'])->whereNull('deleted_at')->exists())) {
            throw new AyniException('validation_failed', 422, (string) trans('offboarding.process.successor_invalid'), [['field' => 'successor_employment_id', 'rule' => 'exists', 'message' => (string) trans('offboarding.process.successor_invalid')]]);
        }
        if (isset($input['disciplinary_case_id']) && ! DB::table('disciplinary_cases')->where('id', $input['disciplinary_case_id'])->where('employment_id', $employment)->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('offboarding.process.case_unknown'), [['field' => 'disciplinary_case_id', 'rule' => 'exists', 'message' => (string) trans('offboarding.process.case_unknown')]]);
        }
        if (array_key_exists('template_id', $input)) {
            if ($process->status !== 'not_started') {
                throw new AyniException('invalid_transition', 409, (string) trans('offboarding.process.template_locked'));
            }
            if ($input['template_id'] !== null && ! $this->templates->exists((string) $input['template_id'])) {
                throw new AyniException('validation_failed', 422, (string) trans('offboarding.templates.unknown_reference'), [['field' => 'template_id', 'rule' => 'exists', 'message' => (string) trans('offboarding.templates.unknown_reference')]]);
            }
        }

        return DB::transaction(function () use ($process, $input): OffboardingProcess {
            $before = $this->auditView($process);
            $fill = [];
            foreach (['successor_employment_id', 'letter_document_id', 'charge_letter_document_id', 'disciplinary_case_id', 'dismissal_justification'] as $k) {
                if (array_key_exists($k, $input)) {
                    $fill[$k] = $k === 'dismissal_justification' && is_string($input[$k]) ? (trim($input[$k]) === '' ? null : trim($input[$k])) : $input[$k];
                }
            }
            if (array_key_exists('template_id', $input)) {
                $fill['onboarding_template_id'] = $input['template_id'];
            }
            $process->fill($fill)->save();
            if (array_key_exists('is_rehire_eligible', $input)) {
                DB::table('terminations')->where('id', $process->termination_id)->update(['is_rehire_eligible' => $input['is_rehire_eligible'] === null ? null : (bool) $input['is_rehire_eligible'], 'updated_at' => now()]);
            }
            // La justificación del despido es sensible: la auditoría solo deja constancia de que existe.
            $this->audit->record('offboarding.process.updated', 'offboarding_process', (string) $process->id, $before, $this->auditView($process->refresh())
                + (array_key_exists('is_rehire_eligible', $input) ? ['rehire_eligibility_changed' => true] : []));

            return $process;
        });
    }

    /**
     * Lo que falta para planificar (o cerrar) el proceso.
     *
     * @return list<array{code: string, message: string}>
     */
    public function requirements(OffboardingProcess $process, bool $closing = false): array
    {
        $out = [];
        $category = $this->category($process);
        if (in_array($category, ['resignation', 'dismissal', 'mutual_agreement'], true) && $process->letter_document_id === null) {
            $out[] = 'letter_missing';
        }
        if ($category === 'dismissal') {
            // RN-OFF-07 · Procedimiento de despido: carta de imputación de cargos y caso cerrado o justificación.
            if ($process->charge_letter_document_id === null) {
                $out[] = 'charge_letter_missing';
            }
            $caseClosed = $process->disciplinary_case_id !== null && DB::table('disciplinary_cases')->where('id', $process->disciplinary_case_id)
                ->whereIn('status', ['sanctioned', 'closed', 'decided'])->exists();
            if (! $caseClosed && ($process->dismissal_justification === null || trim((string) $process->dismissal_justification) === '')) {
                $out[] = 'dismissal_basis_missing';
            }
        }
        if ($process->successor_employment_id === null && ($this->directReports($process) > 0 || $this->pendingApprovals($process) > 0)) {
            $out[] = 'successor_missing';
        }
        if ($closing) {
            if (OffboardingTask::query()->where('onboarding_process_id', $process->id)->where('is_required', true)->whereNotIn('status', ['done'])->exists()) {
                $out[] = 'tasks_pending';
            }
            if (! $this->settlementPaid($process)) {
                $out[] = 'settlement_unpaid';
            }
            if (! $this->documentsDelivered($process)) {
                $out[] = 'documents_undelivered';
            }
        }

        return array_map(fn (string $c): array => ['code' => $c, 'message' => (string) trans('offboarding.requirements.'.$c)], $out);
    }

    /** Planificar (ME-09): valida, crea las tareas de la plantilla y queda en curso. */
    public function start(OffboardingProcess $process, ?string $userId): OffboardingProcess
    {
        $next = $this->machine->getNextState($process->status, OffboardingStateMachine::START);
        $missing = $this->requirements($process);
        if ($missing !== []) {
            throw new AyniException('offboarding_requirements', 422, (string) trans('offboarding.process.requirements_unmet'),
                array_map(fn (array $m): array => ['field' => $m['code'], 'rule' => 'required', 'message' => $m['message']], $missing));
        }
        $subject = $this->subject($process);
        $template = $process->onboarding_template_id !== null ? $this->templates->find((string) $process->onboarding_template_id) : $this->templates->resolve($subject);
        $surveyDays = (int) ($this->parameters->value('offboarding.encuesta_salida_dias_antes', $subject['legal_entity_id']) ?? 0);
        $definitions = $template !== null ? $this->templates->tasksOf((string) $template->id) : OffboardingTemplates::standard($subject['category'], $surveyDays);

        DB::transaction(function () use ($process, $next, $template, $definitions, $subject): void {
            $reference = CarbonImmutable::parse((string) $process->reference_date);
            foreach ($definitions as $i => $d) {
                [$assigneeUser, $assigneeRole] = $this->assignee($process, $d['assignee_kind'], $d['assignee_role_id'], $subject['manager_employment_id']);
                $task = new OffboardingTask;
                $task->fill([
                    'onboarding_process_id' => $process->id, 'title' => $d['title'] ?? (string) trans('offboarding.task_kinds.'.$d['task_kind']),
                    'task_kind' => $d['task_kind'], 'assignee_user_id' => $assigneeUser, 'assignee_role_id' => $assigneeRole,
                    'due_on' => $reference->addDays($d['offset_days'])->toDateString(), 'status' => 'pending', 'is_required' => $d['is_required'], 'sort_order' => $i,
                    'subject_type' => $d['task_kind'] === 'settlement' ? 'settlement' : null,
                ])->save();
            }
            $process->fill(['status' => $next, 'onboarding_template_id' => $template?->id])->save();
            $pendingAssets = $this->pendingAssets($process);
            if ($pendingAssets > 0) {
                // RN-OFF-04 · Liquidación se entera de los activos sin devolver para el descuento según política y norma.
                $this->outbox->record(DomainEventTypes::OFFBOARDING_ASSETS_PENDING, 'offboarding_process', (string) $process->id, [
                    'process_id' => $process->id, 'employment_id' => $process->employment_id, 'pending_assets' => $pendingAssets,
                ]);
            }
            $this->audit->record('offboarding.process.start', 'offboarding_process', (string) $process->id, ['status' => 'not_started'],
                ['status' => $next, 'template_id' => $template?->id, 'tasks' => count($definitions)]);
        });
        $this->sync($process->refresh(), $userId);

        return $process->refresh();
    }

    /** OFF-2 · Completar una tarea (su responsable o RRHH). */
    public function completeTask(OffboardingProcess $process, OffboardingTask $task, string $userId, bool $canManage, ?string $notes): OffboardingProcess
    {
        $this->assertRunning($process);
        if (! $canManage && ! $this->isAssignee($task, $userId)) {
            throw new AyniException('forbidden', 403, (string) trans('offboarding.tasks.not_assignee'));
        }
        if (in_array($task->task_kind, OffboardingTemplates::AUTOMATIC, true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('offboarding.tasks.automatic'));
        }
        $this->tasks->getNextState($task->status, OffboardingTaskStateMachine::COMPLETE);
        if ($task->task_kind === 'asset_return' && ($pending = $this->pendingAssets($process)) > 0) {
            throw new AyniException('assets_pending', 422, (string) trans('offboarding.tasks.assets_pending', ['count' => $pending]));
        }
        DB::transaction(function () use ($process, $task, $userId, $notes): void {
            $this->markDone($process, $task, $userId, $notes);
        });
        $this->afterTasks($process->refresh());

        return $process->refresh();
    }

    public function skipTask(OffboardingProcess $process, OffboardingTask $task, ?string $reason): OffboardingProcess
    {
        $this->assertRunning($process);
        $next = $this->tasks->getNextState($task->status, OffboardingTaskStateMachine::SKIP);
        if ($task->is_required) {
            throw new AyniException('invalid_transition', 409, (string) trans('offboarding.tasks.required'));
        }
        if ($reason === null || trim($reason) === '') {
            throw new AyniException('validation_failed', 422, (string) trans('offboarding.tasks.reason_required'), [['field' => 'reason', 'rule' => 'required', 'message' => (string) trans('offboarding.tasks.reason_required')]]);
        }
        $from = $task->status;
        $task->forceFill(['status' => $next, 'notes' => trim($reason)])->save();
        $this->audit->record('offboarding.task.skip', 'offboarding_task', (string) $task->id, ['status' => $from], ['status' => $next], $reason);
        $this->afterTasks($process->refresh());

        return $process->refresh();
    }

    /** Cerrar (ME-09): tareas obligatorias, liquidación pagada y documentos de cese entregados (RN-OFF-06). */
    public function complete(OffboardingProcess $process, ?string $userId): OffboardingProcess
    {
        $next = $this->machine->getNextState($process->status, OffboardingStateMachine::COMPLETE);
        $this->sync($process, $userId);
        $process->refresh();
        $missing = $this->requirements($process, true);
        if ($missing !== []) {
            throw new AyniException('offboarding_requirements', 422, (string) trans('offboarding.process.requirements_unmet'),
                array_map(fn (array $m): array => ['field' => $m['code'], 'rule' => 'required', 'message' => $m['message']], $missing));
        }

        return DB::transaction(function () use ($process, $next): OffboardingProcess {
            $from = $process->status;
            $this->reassignApprovals($process);
            $process->fill(['status' => $next, 'completed_at' => now(), 'progress_pct' => 100])->save();
            $this->outbox->record(DomainEventTypes::OFFBOARDING_COMPLETED, 'offboarding_process', (string) $process->id, [
                'process_id' => $process->id, 'employment_id' => $process->employment_id, 'termination_id' => $process->termination_id,
                'category' => $this->category($process),
            ]);
            $this->audit->record('offboarding.process.complete', 'offboarding_process', (string) $process->id, ['status' => $from], ['status' => $next]);

            return $process;
        });
    }

    /**
     * Cancelar (RN-OFF-08): solo con el cese revertido antes de su fecha efectiva; las tareas no ejecutadas se omiten.
     */
    public function cancel(OffboardingProcess $process, ?string $reason): OffboardingProcess
    {
        $next = $this->machine->getNextState($process->status, OffboardingStateMachine::CANCEL);
        $terminationStatus = DB::table('terminations')->where('id', $process->termination_id)->value('status');
        if ($terminationStatus !== 'cancelled') {
            throw new AyniException('invalid_transition', 409, (string) trans('offboarding.process.cancel_needs_reversal'));
        }

        return DB::transaction(function () use ($process, $next, $reason): OffboardingProcess {
            $from = $process->status;
            OffboardingTask::query()->where('onboarding_process_id', $process->id)->whereIn('status', ['pending', 'in_progress', 'blocked'])
                ->update(['status' => 'skipped', 'notes' => (string) trans('offboarding.process.cancelled_task'), 'updated_at' => now()]);
            $process->fill(['status' => $next, 'cancelled_reason' => $reason])->save();
            $this->audit->record('offboarding.process.cancel', 'offboarding_process', (string) $process->id, ['status' => $from], ['status' => $next], $reason);

            return $process;
        });
    }

    /**
     * RN-OFF-02 · OFF-4 · Al hacerse efectivo el cese: pasa al usuario a ex colaborador (salvo otra relación vigente)
     * y lo deja registrado en el proceso. Corre aunque la organización no tenga el módulo de salida: es seguridad.
     */
    public function revokeAccess(string $employmentId, string $terminationDate): void
    {
        $employment = DB::table('employments')->where('id', $employmentId)->first(['person_id', 'legal_entity_id']);
        if ($employment === null) {
            return;
        }
        $days = (int) ($this->parameters->value('offboarding.acceso_ex_colaborador_dias', $employment->legal_entity_id === null ? null : (string) $employment->legal_entity_id) ?? 0);
        $until = CarbonImmutable::parse($terminationDate)->addDays(max(0, $days))->toDateString();
        $result = $this->access->revoke((string) $employment->person_id, $until, 'termination');
        $process = OffboardingProcess::query()->where('employment_id', $employmentId)->whereNotIn('status', ['cancelled'])->orderByDesc('created_at')->first();
        if ($process === null || $process->access_revoked_at !== null) {
            return;
        }
        DB::transaction(function () use ($process, $result): void {
            $process->fill(['access_revoked_at' => now()])->save();
            $this->reassignApprovals($process);
            $this->outbox->record(DomainEventTypes::OFFBOARDING_ACCESS_REVOKED, 'offboarding_process', (string) $process->id, [
                'process_id' => $process->id, 'employment_id' => $process->employment_id, 'outcome' => $result['outcome'], 'user_id' => $result['user_id'],
            ]);
            $this->audit->record('offboarding.process.revoke_access', 'offboarding_process', (string) $process->id, ['access_revoked_at' => null], ['outcome' => $result['outcome']]);
        });
        $this->sync($process->refresh(), null);
    }

    /** RN-OFF-08 · El cese se revirtió: el proceso se cancela solo. */
    public function terminationReverted(string $terminationId): void
    {
        $process = OffboardingProcess::query()->where('termination_id', $terminationId)->whereIn('status', ['not_started', 'in_progress'])->first();
        if ($process !== null) {
            $this->cancel($process, (string) trans('offboarding.process.termination_reverted'));
        }
    }

    /**
     * Completa las tareas automáticas según el estado de liquidación, documentos, accesos y entrevista (OFF-5).
     */
    public function sync(OffboardingProcess $process, ?string $userId): void
    {
        if (! in_array($process->status, ['in_progress', 'pending_settlement'], true)) {
            return;
        }
        $done = [
            'settlement' => $this->settlementPaid($process),
            'termination_documents' => $this->documentsDelivered($process),
            'access_revoke' => $process->access_revoked_at !== null,
            'exit_interview' => DB::table('exit_interviews')->where('termination_id', $process->termination_id)->whereNotNull('conducted_at')->exists(),
        ];
        $changed = false;
        foreach (OffboardingTask::query()->where('onboarding_process_id', $process->id)->whereIn('status', ['pending', 'in_progress', 'blocked'])->get() as $task) {
            if (($done[$task->task_kind] ?? false) === true) {
                DB::transaction(fn () => $this->markDone($process, $task, $userId, null, true));
                $changed = true;
            }
        }
        if ($changed || $process->status === 'in_progress') {
            $this->afterTasks($process->refresh());
        }
    }

    /** Procesos en curso con la encuesta de salida por enviar hoy (RN-OFF-09). */
    public function sendDueSurveys(bool $surveysEnabled): int
    {
        $count = 0;
        $today = CarbonImmutable::now()->toDateString();
        $due = OffboardingTask::query()->join('onboarding_processes as p', 'p.id', '=', 'onboarding_tasks.onboarding_process_id')
            ->where('p.kind', 'offboarding')->whereIn('p.status', ['in_progress', 'pending_settlement'])->whereNull('p.exit_survey_sent_at')
            ->where('onboarding_tasks.task_kind', 'survey')->whereIn('onboarding_tasks.status', ['pending', 'in_progress'])
            ->where('onboarding_tasks.due_on', '<=', $today)->get(['onboarding_tasks.*']);
        foreach ($due as $task) {
            $process = OffboardingProcess::query()->find($task->onboarding_process_id);
            if (! $process instanceof OffboardingProcess) {
                continue;
            }
            if (! $surveysEnabled) {
                // Sin el módulo de encuestas la tarea queda para que RRHH la haga por fuera.
                continue;
            }
            DB::transaction(function () use ($process, $task, $today): void {
                $process->fill(['exit_survey_sent_at' => now()])->save();
                $this->outbox->record(DomainEventTypes::OFFBOARDING_EXIT_SURVEY_REQUESTED, 'offboarding_process', (string) $process->id, [
                    'process_id' => $process->id, 'employment_id' => $process->employment_id, 'person_id' => $process->person_id, 'send_on' => $today,
                ]);
                $this->markDone($process, $task, null, null, true);
            });
            $this->afterTasks($process->refresh());
            $count++;
        }

        return $count;
    }

    public function isAssignee(OffboardingTask $task, string $userId): bool
    {
        if ($task->assignee_user_id !== null) {
            return $task->assignee_user_id === $userId;
        }

        return $task->assignee_role_id !== null && DB::table('user_roles')->where('user_id', $userId)->where('role_id', $task->assignee_role_id)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', now()->toDateString()))->exists();
    }

    public function category(OffboardingProcess $process): string
    {
        return (string) (DB::table('terminations as t')->join('termination_reasons as r', 'r.id', '=', 't.termination_reason_id')
            ->where('t.id', $process->termination_id)->value('r.category') ?? 'other');
    }

    public function settlementPaid(OffboardingProcess $process): bool
    {
        return DB::table('settlements')->where('employment_id', $process->employment_id)->whereNull('deleted_at')
            ->whereIn('status', ['paid', 'documents_delivered'])->exists();
    }

    /** Documentos de cese generados y todos firmados o entregados (LIQ-4). */
    public function documentsDelivered(OffboardingProcess $process): bool
    {
        $docs = DB::table('termination_documents')->where('employment_id', $process->employment_id)->get(['status', 'delivered_at']);
        if ($docs->isEmpty()) {
            return false;
        }

        return $docs->every(fn ($d): bool => $d->status === 'signed' || $d->delivered_at !== null);
    }

    public function pendingAssets(OffboardingProcess $process): int
    {
        return DB::table('asset_assignments')->where('employment_id', $process->employment_id)->where('status', 'active')->whereNull('returned_on')->count();
    }

    /**
     * ACT-3 · Activos por devolver en la salida (código, nombre y fecha de entrega), para la tarea de devolución.
     *
     * @return list<array{assignment_id: string, asset_id: string, code: string, name: string, assigned_on: string}>
     */
    public function assetsToReturn(OffboardingProcess $process): array
    {
        return array_values(DB::table('asset_assignments as aa')->join('assets as a', 'a.id', '=', 'aa.asset_id')->where('aa.employment_id', $process->employment_id)
            ->where('aa.status', 'active')->whereNull('aa.returned_on')->orderBy('aa.assigned_on')->get(['aa.id', 'aa.asset_id', 'a.code', 'a.name', 'aa.assigned_on'])
            ->map(fn ($r): array => ['assignment_id' => (string) $r->id, 'asset_id' => (string) $r->asset_id, 'code' => (string) $r->code, 'name' => (string) $r->name,
                'assigned_on' => substr((string) $r->assigned_on, 0, 10)])->all());
    }

    public function directReports(OffboardingProcess $process): int
    {
        $today = CarbonImmutable::now()->toDateString();

        return DB::table('employment_assignments as a')->join('employments as e', 'e.id', '=', 'a.employment_id')
            ->where('a.manager_employment_id', $process->employment_id)->whereIn('e.status', ['active', 'suspended', 'pending', 'terminating'])
            ->where(fn ($q) => $q->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $today))->distinct()->count('a.employment_id');
    }

    public function pendingApprovals(OffboardingProcess $process): int
    {
        $user = $this->userOf((string) $process->person_id);

        return $user === null ? 0 : DB::table('workflow_tasks')->where('assignee_user_id', $user)->where('status', 'pending')->count();
    }

    private function markDone(OffboardingProcess $process, OffboardingTask $task, ?string $userId, ?string $notes, bool $bySystem = false): void
    {
        $from = $task->status;
        $task->forceFill(['status' => 'done', 'completed_at' => now(), 'completed_by_user_id' => $bySystem ? null : $userId,
            'notes' => $notes ?? $task->notes])->save();
        $this->outbox->record(DomainEventTypes::OFFBOARDING_TASK_COMPLETED, 'offboarding_process', (string) $process->id, [
            'process_id' => $process->id, 'task_id' => $task->id, 'employment_id' => $process->employment_id, 'task_kind' => $task->task_kind, 'by_system' => $bySystem,
        ]);
        $this->audit->record('offboarding.task.complete', 'offboarding_task', (string) $task->id, ['status' => $from], ['status' => 'done', 'by_system' => $bySystem]);
    }

    /** Avance y «esperar liquidación» (sistema) cuando las obligatorias quedaron completas. */
    private function afterTasks(OffboardingProcess $process): void
    {
        $all = OffboardingTask::query()->where('onboarding_process_id', $process->id)->get(['status', 'is_required', 'task_kind']);
        $total = $all->count();
        $finished = $all->whereIn('status', ['done', 'skipped'])->count();
        $progress = $total === 0 ? 0 : (int) floor($finished * 100 / $total);
        $fill = ['progress_pct' => $progress];
        // La tarea de liquidación es justamente la que se espera: no cuenta para pasar a «pendiente de liquidación».
        $requiredOpen = $all->where('is_required', true)->where('task_kind', '!=', 'settlement')->where('status', '!=', 'done')->count();
        if ($process->status === 'in_progress' && $total > 0 && $requiredOpen === 0 && ! $this->settlementPaid($process)) {
            $fill['status'] = $this->machine->getNextState('in_progress', OffboardingStateMachine::WAIT_SETTLEMENT);
            $this->audit->record('offboarding.process.wait_settlement', 'offboarding_process', (string) $process->id, ['status' => 'in_progress'], ['status' => $fill['status']]);
        }
        $process->fill($fill)->save();
    }

    private function assertRunning(OffboardingProcess $process): void
    {
        if (! in_array($process->status, ['in_progress', 'pending_settlement'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('offboarding.process.not_running'));
        }
    }

    /**
     * RN-OFF-03 · Las aprobaciones pendientes del saliente pasan al sucesor (queda de quién venían).
     */
    private function reassignApprovals(OffboardingProcess $process): void
    {
        if ($process->successor_employment_id === null) {
            return;
        }
        $from = $this->userOf((string) $process->person_id);
        $successorPerson = DB::table('employments')->where('id', $process->successor_employment_id)->value('person_id');
        $to = $successorPerson === null ? null : $this->userOf((string) $successorPerson);
        if ($from === null || $to === null) {
            return;
        }
        $moved = DB::table('workflow_tasks')->where('assignee_user_id', $from)->where('status', 'pending')
            ->update(['assignee_user_id' => $to, 'delegated_from_user_id' => $from, 'updated_at' => now()]);
        if ($moved > 0) {
            $this->audit->record('offboarding.process.reassign_approvals', 'offboarding_process', (string) $process->id, ['assignee_user_id' => $from], ['assignee_user_id' => $to, 'count' => $moved]);
        }
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function assignee(OffboardingProcess $process, string $kind, ?string $roleId, ?string $managerEmployment): array
    {
        $roleByCode = fn (string $code): ?string => ($id = DB::table('roles')->where('system_role_code', $code)->whereNull('deleted_at')->value('id')) === null ? null : (string) $id;
        switch ($kind) {
            case 'new_hire':
                return [$this->userOf((string) $process->person_id), null];
            case 'manager':
                $person = $managerEmployment === null ? null : DB::table('employments')->where('id', $managerEmployment)->value('person_id');
                $user = $person === null ? null : $this->userOf((string) $person);

                return $user !== null ? [$user, null] : [null, $roleByCode('rrhh')];
            case 'buddy':
                $person = $process->successor_employment_id === null ? null : DB::table('employments')->where('id', $process->successor_employment_id)->value('person_id');
                $user = $person === null ? null : $this->userOf((string) $person);

                return $user !== null ? [$user, null] : [null, $roleByCode('rrhh')];
            case 'it':
                return [null, $roleByCode('admin_empresa')];
            case 'role':
                return [null, $roleId];
            default:
                return [null, $roleByCode('rrhh')];
        }
    }

    private function userOf(string $personId): ?string
    {
        $id = DB::table('users')->where('person_id', $personId)->whereNull('deleted_at')->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * @return array{category: string, legal_entity_id: string|null, site_id: string|null, org_unit_id: string|null, job_profile_id: string|null, manager_employment_id: string|null}
     */
    private function subject(OffboardingProcess $process): array
    {
        $date = substr((string) $process->reference_date, 0, 10);
        $a = DB::table('employment_assignments')->where('employment_id', $process->employment_id)->where('valid_from', '<=', $date)
            ->orderByDesc('valid_from')->first(['site_id', 'org_unit_id', 'job_profile_id', 'manager_employment_id']);
        $entity = DB::table('employments')->where('id', $process->employment_id)->value('legal_entity_id');
        $str = fn ($v): ?string => $v === null ? null : (string) $v;

        return ['category' => $this->category($process), 'legal_entity_id' => $str($entity), 'site_id' => $str($a->site_id ?? null),
            'org_unit_id' => $str($a->org_unit_id ?? null), 'job_profile_id' => $str($a->job_profile_id ?? null), 'manager_employment_id' => $str($a->manager_employment_id ?? null)];
    }

    /**
     * @return array<string, mixed>
     */
    private function auditView(OffboardingProcess $p): array
    {
        return ['successor_employment_id' => $p->successor_employment_id, 'letter_document_id' => $p->letter_document_id,
            'charge_letter_document_id' => $p->charge_letter_document_id, 'disciplinary_case_id' => $p->disciplinary_case_id,
            'has_dismissal_justification' => $p->dismissal_justification !== null, 'template_id' => $p->onboarding_template_id];
    }
}
