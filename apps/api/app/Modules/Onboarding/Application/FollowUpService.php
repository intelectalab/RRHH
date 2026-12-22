<?php

namespace App\Modules\Onboarding\Application;

use App\Modules\Onboarding\Infrastructure\Models\OnboardingProcess;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingTask;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ONB-5 · Avance y seguimiento del onboarding.
 *
 * - Hitos de seguimiento: al iniciar el proceso se crean a los días del parámetro onboarding.hitos_seguimiento_dias
 *   desde el ingreso (30, 60 y 90 por defecto). El jefe vigente o RRHH registra cada uno con sus notas; el proceso
 *   cierra formalmente con la acción completar (RN-ONB-04).
 * - Atraso: un proceso en curso está atrasado si tiene tareas obligatorias vencidas o hitos vencidos sin registrar;
 *   la causa viaja con el proceso (qué tarea, de quién y cuántos días, o qué hito).
 * - RN-ONB-08: una tarea vencida se recuerda una vez a su responsable y, pasados onboarding.escalamiento_dias, se avisa
 *   una vez al jefe del nuevo colaborador y a RRHH.
 */
final class FollowUpService
{
    public function __construct(
        private readonly ParameterResolver $parameters,
        private readonly MasterData $masterData,
        private readonly Notifier $notifier,
        private readonly OutboxWriter $outbox,
        private readonly AuditLogger $audit,
    ) {}

    /** Crea los hitos del proceso (idempotente: los que ya existen no se tocan). */
    public function createCheckpoints(OnboardingProcess $process): int
    {
        $reference = $process->reference_date?->toDateString();
        if ($reference === null) {
            return 0;
        }
        $created = 0;
        foreach ($this->milestones($process->legal_entity_id) as $days) {
            $exists = DB::table('onboarding_checkpoints')->where('onboarding_process_id', $process->id)->where('day_offset', $days)->exists();
            if (! $exists) {
                DB::table('onboarding_checkpoints')->insert(['tenant_id' => $process->tenant_id, 'onboarding_process_id' => $process->id, 'day_offset' => $days,
                    'due_on' => CarbonImmutable::parse($reference)->addDays($days)->toDateString(), 'status' => 'pending']);
                $created++;
            }
        }

        return $created;
    }

    /**
     * Hitos del proceso.
     *
     * @return list<array<string, mixed>>
     */
    public function checkpoints(OnboardingProcess $process, ?string $today = null): array
    {
        $today ??= LocalDate::string();

        return array_values(DB::table('onboarding_checkpoints')->where('onboarding_process_id', $process->id)->orderBy('day_offset')->get()
            ->map(fn (\stdClass $c): array => [
                'id' => (string) $c->id, 'day_offset' => (int) $c->day_offset, 'due_on' => (string) $c->due_on, 'status' => (string) $c->status,
                'overdue' => $c->status === 'pending' && (string) $c->due_on < $today,
                'held_at' => $c->held_at === null ? null : CarbonImmutable::parse((string) $c->held_at)->toIso8601String(),
                'held_by_name' => $c->held_by_user_id === null ? null : DB::table('users')->where('id', $c->held_by_user_id)->value('display_name'),
                'notes' => $c->notes,
            ])->all());
    }

    /**
     * Registra el seguimiento de un hito (el jefe vigente o RRHH).
     *
     * @return array<string, mixed>
     */
    public function hold(OnboardingProcess $process, string $checkpointId, string $userId, ?string $notes): array
    {
        if (! in_array($process->status, ['in_progress', 'paused'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('onboarding.checkpoints.not_running'));
        }

        return DB::transaction(function () use ($process, $checkpointId, $userId, $notes): array {
            $c = DB::table('onboarding_checkpoints')->where('id', $checkpointId)->where('onboarding_process_id', $process->id)->lockForUpdate()->first();
            abort_if($c === null, 404);
            if ($c->status !== 'pending') {
                throw new AyniException('invalid_transition', 409, (string) trans('onboarding.checkpoints.already_held'));
            }
            DB::table('onboarding_checkpoints')->where('id', $c->id)->update(['status' => 'held', 'held_at' => now(), 'held_by_user_id' => $userId, 'notes' => $notes]);
            $this->audit->record('onboarding.checkpoint.hold', 'onboarding_process', (string) $process->id, ['checkpoint' => (int) $c->day_offset, 'status' => 'pending'],
                ['checkpoint' => (int) $c->day_offset, 'status' => 'held']);
            $this->outbox->record(DomainEventTypes::ONBOARDING_CHECKPOINT_HELD, 'onboarding_process', (string) $process->id, [
                'process_id' => $process->id, 'employment_id' => $process->employment_id, 'day_offset' => (int) $c->day_offset,
            ]);

            return collect($this->checkpoints($process))->firstWhere('id', (string) $c->id) ?? [];
        });
    }

    /**
     * Causas de atraso de un proceso en curso: tareas obligatorias vencidas e hitos vencidos sin registrar.
     *
     * @param  Collection<int, OnboardingTask>|null  $tasks
     * @return list<array<string, mixed>>
     */
    public function delayCauses(OnboardingProcess $process, ?Collection $tasks = null, ?string $today = null): array
    {
        if ($process->status !== 'in_progress') {
            return [];
        }
        $today ??= LocalDate::string();
        $tasks ??= OnboardingTask::query()->where('onboarding_process_id', $process->id)->get();
        $causes = [];
        foreach ($tasks as $t) {
            if ($t->is_required && in_array($t->status, ['pending', 'in_progress', 'blocked'], true) && $t->due_on !== null && $t->due_on->toDateString() < $today) {
                $causes[] = ['kind' => 'task', 'task_id' => (string) $t->id, 'title' => (string) $t->title, 'due_on' => $t->due_on->toDateString(),
                    'days' => (int) $t->due_on->startOfDay()->diffInDays(CarbonImmutable::parse($today)),
                    'assignee_name' => $t->assignee_user_id === null ? null : DB::table('users')->where('id', $t->assignee_user_id)->value('display_name'),
                    'assignee_kind' => $t->assignee_kind];
            }
        }
        foreach ($this->checkpoints($process, $today) as $c) {
            if ($c['overdue']) {
                $causes[] = ['kind' => 'checkpoint', 'day_offset' => $c['day_offset'], 'due_on' => $c['due_on'],
                    'days' => (int) CarbonImmutable::parse($c['due_on'])->diffInDays(CarbonImmutable::parse($today))];
            }
        }

        return $causes;
    }

    /**
     * RN-ONB-08 · Recordatorio al responsable y aviso al jefe y a RRHH de las tareas vencidas.
     *
     * @return array{reminded: int, escalated: int}
     */
    public function remindOverdue(string $today): array
    {
        $counts = ['reminded' => 0, 'escalated' => 0];
        $tasks = OnboardingTask::query()->whereIn('status', ['pending', 'in_progress', 'blocked'])->whereNotNull('due_on')->where('due_on', '<', $today)
            ->whereIn('onboarding_process_id', OnboardingProcess::query()->where('kind', 'onboarding')->where('status', 'in_progress')->select('id'))
            ->where(fn ($q) => $q->whereNull('reminded_at')->orWhereNull('escalated_at'))->get();
        foreach ($tasks as $task) {
            $process = OnboardingProcess::query()->whereKey($task->onboarding_process_id)->first();
            if (! $process instanceof OnboardingProcess) {
                continue;
            }
            $days = (int) $task->due_on?->startOfDay()->diffInDays(CarbonImmutable::parse($today));
            $person = $this->personName($process);
            if ($task->reminded_at === null) {
                DB::transaction(function () use ($task, $process, $days, $person): void {
                    $task->forceFill(['reminded_at' => now()])->save();
                    $recipients = $this->assigneeUsers($process, $task);
                    $this->notifier->notify('onboarding.task_overdue', $recipients, ['title' => (string) $task->title, 'employee' => $person, 'days' => $days], 'onboarding_process', (string) $process->id);
                    $this->outbox->record(DomainEventTypes::ONBOARDING_TASK_OVERDUE, 'onboarding_process', (string) $process->id, [
                        'process_id' => $process->id, 'task_id' => $task->id, 'days' => $days,
                    ]);
                });
                $counts['reminded']++;
            }
            $after = max(1, (int) ($this->parameters->value('onboarding.escalamiento_dias', $process->legal_entity_id) ?? 3));
            if ($task->escalated_at === null && $days >= $after) {
                DB::transaction(function () use ($task, $process, $days, $person, $today): void {
                    $task->forceFill(['escalated_at' => now()])->save();
                    $this->notifier->notify('onboarding.task_escalated', $this->escalationUsers($process, $today),
                        ['title' => (string) $task->title, 'employee' => $person, 'days' => $days], 'onboarding_process', (string) $process->id);
                    $this->outbox->record(DomainEventTypes::ONBOARDING_TASK_ESCALATED, 'onboarding_process', (string) $process->id, [
                        'process_id' => $process->id, 'task_id' => $task->id, 'days' => $days,
                    ]);
                });
                $counts['escalated']++;
            }
        }

        return $counts;
    }

    /** ¿Puede el usuario registrar los hitos? El jefe vigente del nuevo colaborador (RRHH entra por su permiso). */
    public function isManager(OnboardingProcess $process, string $userId): bool
    {
        if ($process->employment_id === null) {
            return false;
        }
        $manager = $this->masterData->managerAt((string) $process->employment_id, LocalDate::string());
        if ($manager === null) {
            return false;
        }
        $person = DB::table('employments')->where('id', $manager)->value('person_id');

        return $person !== null && DB::table('users')->where('id', $userId)->value('person_id') === $person;
    }

    /**
     * @return list<int>
     */
    private function milestones(?string $legalEntityId): array
    {
        $value = $this->parameters->value('onboarding.hitos_seguimiento_dias', $legalEntityId);
        $list = is_array($value) ? $value : [30, 60, 90];
        $days = array_values(array_unique(array_filter(array_map('intval', $list), fn (int $d): bool => $d > 0 && $d <= 730)));
        sort($days);

        return $days;
    }

    private function personName(OnboardingProcess $process): string
    {
        $p = $process->person_id === null ? null : DB::table('people')->where('id', $process->person_id)->first(['first_names', 'paternal_surname']);

        return $p === null ? '' : trim($p->first_names.' '.$p->paternal_surname);
    }

    /**
     * @return list<string>
     */
    private function assigneeUsers(OnboardingProcess $process, OnboardingTask $task): array
    {
        if ($task->assignee_user_id !== null) {
            return [(string) $task->assignee_user_id];
        }
        if ($task->assignee_kind === 'new_hire' && $process->person_id !== null) {
            return array_values(DB::table('users')->where('person_id', $process->person_id)->pluck('id')->map(fn ($id): string => (string) $id)->all());
        }

        return [];
    }

    /**
     * Jefe vigente del nuevo colaborador y usuarios con el rol de sistema RRHH.
     *
     * @return list<string>
     */
    private function escalationUsers(OnboardingProcess $process, string $today): array
    {
        $users = [];
        $manager = $process->employment_id === null ? null : $this->masterData->managerAt((string) $process->employment_id, $today);
        if ($manager !== null) {
            $person = DB::table('employments')->where('id', $manager)->value('person_id');
            if ($person !== null) {
                $users = DB::table('users')->where('person_id', $person)->pluck('id')->map(fn ($id): string => (string) $id)->all();
            }
        }
        $hrRole = DB::table('roles')->where('system_role_code', 'rrhh')->value('id');
        if ($hrRole !== null) {
            $users = array_merge($users, $this->notifier->usersWithRole((string) $hrRole));
        }

        return array_values(array_unique($users));
    }
}
