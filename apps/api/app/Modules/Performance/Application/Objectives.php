<?php

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Domain\ObjectiveProgress;
use App\Modules\Performance\Domain\ObjectiveStateMachine;
use App\Modules\Performance\Infrastructure\Models\GoalCycle;
use App\Modules\Performance\Infrastructure\Models\KeyResult;
use App\Modules\Performance\Infrastructure\Models\Objective;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * OKR-1 · OKR-2 · OKR-3 · OKR-4 · Objetivos y resultados clave (M-OKR, ME-27).
 *
 * - Nivel corporativo o de unidad: solo quien administra objetivos de empresa (performance.objectives.manage_company).
 *   Individual: de una relación de su alcance (el colaborador, las propias).
 * - Visibilidad (RN-OKR-07): público para todos los que ven objetivos; «equipo» y privado solo para su dueño, su línea de
 *   jefes y RRHH (equipo además para la misma unidad). Con alcance de organización se ve todo.
 * - Avance: lo calcula el servidor desde los resultados clave (RN-OKR-01, RN-OKR-02); el navegador no calcula (regla 11).
 * - Aprobación del jefe para los individuales si el ciclo la exige; la meta o el peso de uno aprobado se cambia con
 *   change-target, que guarda el historial (RN-OKR-04). Ciclo cerrado: no admite avances (RN-OKR-05).
 * - «Sin actualizar» (RN-OKR-06): activo o en riesgo cuya última actualización es más antigua que la frecuencia del ciclo
 *   o del parámetro objetivos.frecuencia_actualizacion_dias.
 */
final class Objectives
{
    public const VIEW = 'performance.objectives.view';

    public const MANAGE_COMPANY = 'performance.objectives.manage_company';

    private const OPEN = ['draft', 'pending_approval', 'active', 'at_risk'];

    private const ACTION_SLUG = [
        ObjectiveStateMachine::SUBMIT => 'submit', ObjectiveStateMachine::APPROVE => 'approve', ObjectiveStateMachine::RETURN => 'return',
        ObjectiveStateMachine::CHECK_IN => 'check-in', ObjectiveStateMachine::MARK_AT_RISK => 'mark-at-risk',
        ObjectiveStateMachine::CHANGE_TARGET => 'change-target', ObjectiveStateMachine::CLOSE => 'close', ObjectiveStateMachine::CANCEL => 'cancel',
    ];

    private const ACTION_PERMISSION = [
        ObjectiveStateMachine::SUBMIT => 'performance.objectives.update', ObjectiveStateMachine::APPROVE => 'performance.objectives.activate',
        ObjectiveStateMachine::RETURN => 'performance.objectives.activate', ObjectiveStateMachine::CHECK_IN => 'performance.objectives.check_in',
        ObjectiveStateMachine::MARK_AT_RISK => 'performance.objectives.check_in', ObjectiveStateMachine::CHANGE_TARGET => 'performance.objectives.update',
        ObjectiveStateMachine::CLOSE => 'performance.objectives.close', ObjectiveStateMachine::CANCEL => 'performance.objectives.close',
    ];

    public function __construct(
        private readonly PerformanceAccess $access,
        private readonly ObjectiveStateMachine $machine,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
        private readonly ParameterResolver $parameters,
    ) {}

    /**
     * Objetivos que el usuario puede ver (RN-OKR-07).
     *
     * @return Builder<Objective>
     */
    public function visible(string $userId): Builder
    {
        $query = Objective::query();
        $scope = $this->access->scope($userId, self::VIEW);
        if ($scope === null) {
            return $query;
        }
        [$sql, $bindings] = $scope;
        $own = $this->access->ownEmployments($userId);
        $units = array_values(array_filter(array_map(fn (string $e): ?string => $this->access->currentUnit($e), $own)));

        return $query->where(function ($w) use ($sql, $bindings, $own, $units): void {
            $w->where('goals.visibility', 'public')
                ->orWhereIn('goals.owner_employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own)
                ->orWhereRaw("goals.owner_employment_id IN ({$sql})", $bindings);
            if ($units !== []) {
                $w->orWhere(fn ($t) => $t->where('goals.visibility', 'team')->where(fn ($u) => $u->whereIn('goals.org_unit_id', $units)
                    ->orWhereIn('goals.owner_employment_id', DB::table('employment_assignments')->whereIn('org_unit_id', $units)
                        ->where('valid_from', '<=', LocalDate::string())->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', LocalDate::string()))
                        ->select('employment_id'))));
            }
        });
    }

    public function find(string $userId, string $id): Objective
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $goal = $this->visible($userId)->whereKey($id)->first();
        abort_unless($goal instanceof Objective, 404);

        return $goal;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(string $userId, array $input): Objective
    {
        $level = (string) $input['level'];
        $cycle = $this->cycle((string) $input['goal_cycle_id']);
        if ($cycle->status === 'closed') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.objectives.cycle_closed'));
        }
        $owner = $input['owner_employment_id'] ?? null;
        if ($level === 'individual') {
            $owner ??= $this->access->ownEmployments($userId)[0] ?? null;
            if ($owner === null) {
                throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.owner_required'));
            }
            $this->assertEmployment((string) $owner);
            if (! $this->access->reaches($userId, 'performance.objectives.create', (string) $owner)) {
                abort(404);
            }
        } else {
            $this->assertManagesCompany($userId);
            if ($level === 'org_unit' && empty($input['org_unit_id'])) {
                throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.unit_required'));
            }
        }
        $this->assertUnit($input['org_unit_id'] ?? null);
        $parent = $this->assertParent($userId, $input['parent_goal_id'] ?? null, (string) $cycle->id, null);

        return DB::transaction(function () use ($input, $level, $cycle, $owner, $parent): Objective {
            $goal = new Objective;
            $goal->fill([
                'goal_cycle_id' => $cycle->id, 'level' => $level, 'parent_goal_id' => $parent,
                'owner_employment_id' => $level === 'individual' ? $owner : ($input['owner_employment_id'] ?? null),
                'org_unit_id' => $input['org_unit_id'] ?? ($level === 'individual' && $owner !== null ? $this->access->currentUnit((string) $owner) : null),
                'title' => $input['title'], 'description' => $input['description'] ?? null,
                'weight' => isset($input['weight']) ? (string) $input['weight'] : null,
                'visibility' => $input['visibility'] ?? 'public', 'starts_on' => $input['starts_on'] ?? $cycle->starts_on,
                'due_on' => $input['due_on'] ?? $cycle->ends_on, 'status' => 'draft', 'progress_pct' => '0',
            ])->save();
            foreach ((array) ($input['key_results'] ?? []) as $i => $kr) {
                $this->storeKeyResult($goal, (array) $kr, $i);
            }
            $this->recalculate($goal);
            $this->audit->record('performance.objective.created', 'goal', (string) $goal->id, null, $this->snapshot($goal));

            return $goal->refresh();
        });
    }

    /**
     * Edición: título, descripción, visibilidad, alineación y fechas en cualquier estado abierto; el peso solo en borrador
     * (de uno aprobado se cambia con change-target, RN-OKR-04).
     *
     * @param  array<string, mixed>  $input
     */
    public function update(string $userId, Objective $goal, array $input): Objective
    {
        $this->assertCanAct($userId, $goal, 'performance.objectives.update');
        if (! in_array($goal->status, self::OPEN, true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.objectives.not_editable'));
        }
        if ($goal->status !== 'draft' && (array_key_exists('weight', $input) || array_key_exists('key_results', $input) || array_key_exists('level', $input) || array_key_exists('owner_employment_id', $input) || array_key_exists('goal_cycle_id', $input))) {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.objectives.use_change_target'));
        }
        if (array_key_exists('parent_goal_id', $input)) {
            $input['parent_goal_id'] = $this->assertParent($userId, $input['parent_goal_id'], (string) $goal->goal_cycle_id, (string) $goal->id);
        }
        $before = $this->snapshot($goal);
        unset($input['key_results'], $input['level'], $input['goal_cycle_id'], $input['owner_employment_id']);
        if (isset($input['weight'])) {
            $input['weight'] = (string) $input['weight'];
        }
        $this->assertUnit($input['org_unit_id'] ?? null);
        $goal->fill($input)->save();
        $this->audit->record('performance.objective.updated', 'goal', (string) $goal->id, $before, $this->snapshot($goal));

        return $goal->refresh();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function addKeyResult(string $userId, Objective $goal, array $input): KeyResult
    {
        $this->assertCanAct($userId, $goal, 'performance.objectives.update');
        $this->assertDraft($goal);

        return DB::transaction(function () use ($goal, $input): KeyResult {
            $kr = $this->storeKeyResult($goal, $input, KeyResult::query()->where('goal_id', $goal->id)->count());
            $this->recalculate($goal);
            $this->audit->record('performance.key_result.created', 'key_result', (string) $kr->id, null, $this->keyResultView($kr));

            return $kr;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateKeyResult(string $userId, Objective $goal, string $krId, array $input): KeyResult
    {
        $this->assertCanAct($userId, $goal, 'performance.objectives.update');
        $this->assertDraft($goal);
        $kr = $this->keyResult($goal, $krId);
        $before = $this->keyResultView($kr);
        $data = $this->keyResultData($input + ['metric_kind' => $kr->metric_kind], false);
        $kr->fill($data);
        $kr->progress_pct = ObjectiveProgress::keyResult((string) $kr->metric_kind, $this->num($kr->start_value), $this->num($kr->target_value), $this->num($kr->current_value), $kr->milestones);
        $kr->save();
        $this->recalculate($goal);
        $this->audit->record('performance.key_result.updated', 'key_result', (string) $kr->id, $before, $this->keyResultView($kr));

        return $kr->refresh();
    }

    public function submit(string $userId, Objective $goal): Objective
    {
        $this->assertCanAct($userId, $goal, 'performance.objectives.update');
        $this->machine->getNextState((string) $goal->status, ObjectiveStateMachine::SUBMIT);
        $cycle = $this->cycle((string) $goal->goal_cycle_id);
        if ($cycle->status === 'closed') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.objectives.cycle_closed'));
        }
        $krs = KeyResult::query()->where('goal_id', $goal->id)->get();
        if ($krs->isEmpty() || $krs->contains(fn (KeyResult $k): bool => $k->metric_kind === 'milestone' ? empty($k->milestones) : ($k->metric_kind !== 'boolean' && $k->target_value === null))) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.key_results_required'));
        }
        // RN-OKR-03 · Con pesos, los individuales de la persona en el ciclo deben sumar 100.
        if ($goal->level === 'individual' && (bool) $cycle->uses_weights) {
            $total = (string) Objective::query()->where('goal_cycle_id', $cycle->id)->where('owner_employment_id', $goal->owner_employment_id)
                ->where('level', 'individual')->whereNotIn('status', ['cancelled'])->sum('weight');
            if (ObjectiveProgress::compare($total, '100') !== 0) {
                throw new AyniException('weights_not_100', 422, (string) trans('performance.objectives.weights_not_100', ['total' => (string) $this->num($total)]));
            }
        }
        $needsApproval = $goal->level === 'individual' && (bool) $cycle->requires_approval;

        return DB::transaction(function () use ($userId, $goal, $needsApproval): Objective {
            $from = (string) $goal->status;
            $goal->status = $needsApproval ? 'pending_approval' : 'active';
            $goal->return_reason = null;
            if (! $needsApproval) {
                $goal->approved_by_user_id = $userId;
                $goal->approved_at = now();
            }
            $goal->save();
            $this->audit->record('performance.objective.submit', 'goal', (string) $goal->id, ['status' => $from], ['status' => $goal->status]);
            $this->outbox->record(DomainEventTypes::OBJECTIVE_CREATED, 'goal', (string) $goal->id, ['goal_id' => (string) $goal->id, 'level' => (string) $goal->level, 'status' => (string) $goal->status]);
            if ($needsApproval && $goal->owner_employment_id !== null) {
                $this->notifier->notify('objectives.approval_requested', $this->access->managerUsers((string) $goal->owner_employment_id),
                    ['employee' => (string) $this->access->personName((string) $goal->owner_employment_id), 'objective' => (string) $goal->title], 'goal', (string) $goal->id);
            }

            return $goal->refresh();
        });
    }

    public function approve(string $userId, Objective $goal): Objective
    {
        $this->assertApprover($userId, $goal);
        $next = $this->machine->getNextState((string) $goal->status, ObjectiveStateMachine::APPROVE);

        return DB::transaction(function () use ($userId, $goal, $next): Objective {
            $from = (string) $goal->status;
            $goal->fill(['status' => $next, 'approved_by_user_id' => $userId, 'approved_at' => now(), 'return_reason' => null])->save();
            $this->audit->record('performance.objective.approve', 'goal', (string) $goal->id, ['status' => $from], ['status' => $next]);
            $this->outbox->record(DomainEventTypes::OBJECTIVE_APPROVED, 'goal', (string) $goal->id, ['goal_id' => (string) $goal->id, 'approved_by_user_id' => $userId]);

            return $goal->refresh();
        });
    }

    public function returnToDraft(string $userId, Objective $goal, string $reason): Objective
    {
        $this->assertApprover($userId, $goal);
        $next = $this->machine->getNextState((string) $goal->status, ObjectiveStateMachine::RETURN);
        $from = (string) $goal->status;
        $goal->fill(['status' => $next, 'return_reason' => $reason])->save();
        $this->audit->record('performance.objective.return', 'goal', (string) $goal->id, ['status' => $from], ['status' => $next, 'reason' => $reason]);

        return $goal->refresh();
    }

    public function markAtRisk(string $userId, Objective $goal, string $comment): Objective
    {
        $this->assertCanAct($userId, $goal, 'performance.objectives.check_in');
        $next = $this->machine->getNextState((string) $goal->status, ObjectiveStateMachine::MARK_AT_RISK);

        return DB::transaction(function () use ($goal, $next, $comment): Objective {
            $from = (string) $goal->status;
            $goal->status = $next;
            $goal->save();
            $this->audit->record('performance.objective.mark_at_risk', 'goal', (string) $goal->id, ['status' => $from], ['status' => $next, 'comment' => $comment]);
            $this->atRisk($goal, $comment);

            return $goal->refresh();
        });
    }

    /**
     * RN-OKR-04 · Cambiar meta o peso de un objetivo aprobado: vuelve a aprobación (o queda activo si no la requiere) y
     * guarda lo anterior y lo propuesto en goal_revisions.
     *
     * @param  array<string, mixed>  $input
     */
    public function changeTarget(string $userId, Objective $goal, array $input): Objective
    {
        $this->assertCanAct($userId, $goal, 'performance.objectives.update');
        $this->machine->getNextState((string) $goal->status, ObjectiveStateMachine::CHANGE_TARGET);
        $cycle = $this->cycle((string) $goal->goal_cycle_id);
        if ($cycle->status === 'closed') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.objectives.cycle_closed'));
        }
        $changes = (array) ($input['key_results'] ?? []);
        if (! array_key_exists('weight', $input) && $changes === []) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.nothing_to_change'));
        }
        $needsApproval = $goal->level === 'individual' && (bool) $cycle->requires_approval;

        return DB::transaction(function () use ($userId, $goal, $input, $changes, $needsApproval): Objective {
            $previous = ['weight' => $this->num($goal->weight), 'key_results' => []];
            $proposed = ['weight' => array_key_exists('weight', $input) ? $this->num($input['weight']) : $this->num($goal->weight), 'key_results' => []];
            foreach ($changes as $change) {
                $change = (array) $change;
                $kr = $this->keyResult($goal, (string) ($change['id'] ?? ''));
                $previous['key_results'][] = ['id' => (string) $kr->id, 'target_value' => $this->num($kr->target_value), 'weight' => $this->num($kr->weight)];
                if (array_key_exists('target_value', $change)) {
                    $kr->target_value = $change['target_value'] === null ? null : (string) $change['target_value'];
                }
                if (array_key_exists('weight', $change)) {
                    $kr->weight = $change['weight'] === null ? null : (string) $change['weight'];
                }
                $kr->progress_pct = ObjectiveProgress::keyResult((string) $kr->metric_kind, $this->num($kr->start_value), $this->num($kr->target_value), $this->num($kr->current_value), $kr->milestones);
                $kr->save();
                $proposed['key_results'][] = ['id' => (string) $kr->id, 'target_value' => $this->num($kr->target_value), 'weight' => $this->num($kr->weight)];
            }
            $revision = (int) $goal->revision + 1;
            DB::table('goal_revisions')->insert([
                'tenant_id' => $goal->tenant_id, 'goal_id' => $goal->id, 'revision' => $revision,
                'previous' => json_encode($previous), 'proposed' => json_encode($proposed),
                'reason' => (string) $input['reason'], 'changed_by_user_id' => $userId,
            ]);
            $from = (string) $goal->status;
            if (array_key_exists('weight', $input)) {
                $goal->weight = $input['weight'] === null ? null : (string) $input['weight'];
            }
            $goal->revision = $revision;
            $goal->status = $needsApproval ? 'pending_approval' : $from;
            $goal->save();
            $this->recalculate($goal);
            $this->audit->record('performance.objective.change_target', 'goal', (string) $goal->id, ['status' => $from] + $previous, ['status' => $goal->status] + $proposed);
            $this->outbox->record(DomainEventTypes::OBJECTIVE_CREATED, 'goal', (string) $goal->id, ['goal_id' => (string) $goal->id, 'level' => (string) $goal->level, 'status' => (string) $goal->status]);
            if ($needsApproval && $goal->owner_employment_id !== null) {
                $this->notifier->notify('objectives.approval_requested', $this->access->managerUsers((string) $goal->owner_employment_id),
                    ['employee' => (string) $this->access->personName((string) $goal->owner_employment_id), 'objective' => (string) $goal->title], 'goal', (string) $goal->id);
            }

            return $goal->refresh();
        });
    }

    /**
     * OKR-2 · OKR-4 · Registro de avance de un resultado clave (RN-OKR-05: no con el ciclo cerrado).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function checkIn(string $userId, Objective $goal, array $input): array
    {
        $this->assertCanAct($userId, $goal, 'performance.objectives.check_in');
        $cycle = $this->cycle((string) $goal->goal_cycle_id);
        if ($cycle->status === 'closed') {
            throw new AyniException('cycle_closed', 409, (string) trans('performance.objectives.cycle_closed'));
        }
        $next = $this->machine->getNextState((string) $goal->status, ObjectiveStateMachine::CHECK_IN);
        $kr = $this->keyResult($goal, (string) $input['key_result_id']);
        if ($kr->metric_kind === 'milestone') {
            if (! isset($input['milestones']) || ! is_array($input['milestones'])) {
                throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.milestones_required'));
            }
        } elseif (! array_key_exists('value', $input) || $input['value'] === null) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.value_required'));
        }
        if (isset($input['evidence_document_id']) && ! DB::table('documents')->where('id', $input['evidence_document_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.evidence_unknown'));
        }
        $today = LocalDate::string();

        return DB::transaction(function () use ($userId, $goal, $kr, $input, $next, $today): array {
            $before = ['progress_pct' => (string) $goal->progress_pct, 'status' => (string) $goal->status];
            if ($kr->metric_kind === 'milestone') {
                $kr->milestones = array_values(array_map(fn ($m): array => ['title' => (string) ($m['title'] ?? ''), 'done' => (bool) ($m['done'] ?? false)], (array) $input['milestones']));
                $kr->current_value = (string) count(array_filter($kr->milestones, fn (array $m): bool => $m['done']));
            } else {
                $kr->current_value = (string) $input['value'];
            }
            $kr->progress_pct = ObjectiveProgress::keyResult((string) $kr->metric_kind, $this->num($kr->start_value), $this->num($kr->target_value), $this->num($kr->current_value), $kr->milestones);
            $kr->status = ObjectiveProgress::compare((string) $kr->progress_pct, '100') >= 0 ? 'done' : (($input['confidence'] ?? null) === 'low' ? 'at_risk' : 'on_track');
            $kr->save();
            $checkinId = (string) DB::table('goal_checkins')->insertGetId([
                'tenant_id' => $goal->tenant_id, 'goal_id' => $goal->id, 'key_result_id' => $kr->id, 'author_user_id' => $userId,
                'value' => $kr->current_value, 'progress_pct' => $kr->progress_pct, 'confidence' => $input['confidence'] ?? null,
                'comment' => $input['comment'] ?? null, 'checked_on' => $today,
                'evidence_document_id' => $input['evidence_document_id'] ?? null, 'evidence_url' => $input['evidence_url'] ?? null,
            ]);
            $this->recalculate($goal);
            // Confianza baja: el sistema lo marca en riesgo; una actualización con confianza media o alta lo devuelve a activo.
            $status = ($input['confidence'] ?? null) === 'low' ? 'at_risk' : $next;
            $goal->fill(['last_checkin_on' => $today, 'confidence' => $input['confidence'] ?? $goal->confidence, 'status' => $status, 'stale_reminded_on' => null])->save();
            $this->audit->record('performance.objective.check_in', 'goal', (string) $goal->id, $before, ['progress_pct' => (string) $goal->progress_pct, 'status' => $status, 'key_result_id' => (string) $kr->id, 'value' => (string) $kr->current_value]);
            $this->outbox->record(DomainEventTypes::OBJECTIVE_UPDATED, 'goal', (string) $goal->id, ['goal_id' => (string) $goal->id, 'progress_pct' => (string) $goal->progress_pct]);
            if ($status === 'at_risk' && $before['status'] !== 'at_risk') {
                $this->atRisk($goal, (string) ($input['comment'] ?? trans('performance.objectives.low_confidence')));
            }

            return ['check_in_id' => $checkinId, 'objective' => $goal->refresh()];
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function close(string $userId, Objective $goal, array $input): Objective
    {
        $this->assertCanAct($userId, $goal, 'performance.objectives.close');
        $next = $this->machine->getNextState((string) $goal->status, ObjectiveStateMachine::CLOSE);

        return DB::transaction(fn (): Objective => $this->closeGoal($goal, $next, isset($input['final_score']) ? (string) $input['final_score'] : null, $input['closing_comment'] ?? null));
    }

    public function cancel(string $userId, Objective $goal, string $reason): Objective
    {
        $this->assertCanAct($userId, $goal, 'performance.objectives.close');
        $next = $this->machine->getNextState((string) $goal->status, ObjectiveStateMachine::CANCEL);

        return DB::transaction(function () use ($goal, $next, $reason): Objective {
            $from = (string) $goal->status;
            $goal->fill(['status' => $next, 'cancel_reason' => $reason, 'closed_at' => now()])->save();
            $this->audit->record('performance.objective.cancel', 'goal', (string) $goal->id, ['status' => $from], ['status' => $next, 'reason' => $reason]);
            $this->outbox->record(DomainEventTypes::OBJECTIVE_CANCELLED, 'goal', (string) $goal->id, ['goal_id' => (string) $goal->id, 'reason' => $reason]);

            return $goal->refresh();
        });
    }

    /**
     * RN-OKR-05 · Cierre del ciclo: los activos o en riesgo se cierran con su avance; los que no llegaron a aprobarse se
     * cancelan con el motivo del cierre.
     */
    public function closeCycle(string $userId, GoalCycle $cycle): void
    {
        foreach (Objective::query()->where('goal_cycle_id', $cycle->id)->whereIn('status', self::OPEN)->get() as $goal) {
            if (in_array($goal->status, ['active', 'at_risk'], true)) {
                $this->closeGoal($goal, 'closed', null, (string) trans('performance.objectives.closed_with_cycle'));
            } else {
                $from = (string) $goal->status;
                $reason = (string) trans('performance.objectives.cancelled_with_cycle');
                $goal->fill(['status' => 'cancelled', 'cancel_reason' => $reason, 'closed_at' => now()])->save();
                $this->audit->record('performance.objective.cancel', 'goal', (string) $goal->id, ['status' => $from], ['status' => 'cancelled', 'reason' => $reason]);
                $this->outbox->record(DomainEventTypes::OBJECTIVE_CANCELLED, 'goal', (string) $goal->id, ['goal_id' => (string) $goal->id, 'reason' => $reason]);
            }
        }
        $cycle->fill(['status' => 'closed', 'closed_at' => now(), 'closed_by_user_id' => $userId])->save();
    }

    /**
     * RN-OKR-06 · ¿Sin actualizar? Activo o en riesgo cuya última actualización (o aprobación) supera la frecuencia.
     */
    public function staleDays(Objective $goal, ?GoalCycle $cycle = null, ?string $today = null): ?int
    {
        if (! in_array($goal->status, ['active', 'at_risk'], true)) {
            return null;
        }
        $cycle ??= GoalCycle::query()->whereKey($goal->goal_cycle_id)->first();
        if ($cycle === null || $cycle->status === 'closed') {
            return null;
        }
        $frequency = $this->frequency($cycle, $goal->owner_employment_id === null ? null : (string) $goal->owner_employment_id);
        $since = $goal->last_checkin_on ?? ($goal->approved_at === null ? $goal->created_at : CarbonImmutable::parse($goal->approved_at)->toDateString());
        $days = (int) CarbonImmutable::parse((string) $since)->startOfDay()->diffInDays(CarbonImmutable::parse($today ?? LocalDate::string()));

        return $days > $frequency ? $days : null;
    }

    public function frequency(GoalCycle $cycle, ?string $ownerEmployment): int
    {
        if ($cycle->checkin_frequency_days !== null) {
            return (int) $cycle->checkin_frequency_days;
        }
        $entity = $ownerEmployment === null ? null : DB::table('employments')->where('id', $ownerEmployment)->value('legal_entity_id');

        return (int) ($this->parameters->value('objetivos.frecuencia_actualizacion_dias', $entity === null ? null : (string) $entity) ?? 14);
    }

    /**
     * @return array<string, mixed>
     */
    public function view(string $userId, Objective $goal, bool $detail = false): array
    {
        $cycle = $goal->goal_cycle_id === null ? null : GoalCycle::query()->whereKey($goal->goal_cycle_id)->first();
        $krs = KeyResult::query()->where('goal_id', $goal->id)->orderBy('sort_order')->orderBy('created_at')->get();
        $row = [
            'id' => (string) $goal->id,
            'goal_cycle_id' => $goal->goal_cycle_id,
            'cycle_name' => $cycle?->name,
            'level' => (string) $goal->level,
            'owner_employment_id' => $goal->owner_employment_id,
            'owner_name' => $this->access->personName($goal->owner_employment_id === null ? null : (string) $goal->owner_employment_id),
            'org_unit_id' => $goal->org_unit_id,
            'org_unit_name' => $goal->org_unit_id === null ? null : DB::table('org_units')->where('id', $goal->org_unit_id)->value('name'),
            'parent_goal_id' => $goal->parent_goal_id,
            'parent_title' => $goal->parent_goal_id === null ? null : Objective::query()->whereKey($goal->parent_goal_id)->value('title'),
            'title' => (string) $goal->title,
            'description' => $goal->description,
            'weight' => $this->num($goal->weight),
            'progress_pct' => (string) $goal->progress_pct,
            'status' => (string) $goal->status,
            'visibility' => (string) $goal->visibility,
            'starts_on' => $this->date($goal->starts_on),
            'due_on' => $this->date($goal->due_on),
            'confidence' => $goal->confidence,
            'last_checkin_on' => $this->date($goal->last_checkin_on),
            'stale' => $this->staleDays($goal, $cycle) !== null,
            'approved_at' => $goal->approved_at === null ? null : CarbonImmutable::parse($goal->approved_at)->toIso8601String(),
            'return_reason' => $goal->return_reason,
            'final_score' => $this->num($goal->final_score),
            'closing_comment' => $goal->closing_comment,
            'closed_at' => $goal->closed_at === null ? null : CarbonImmutable::parse($goal->closed_at)->toIso8601String(),
            'cancel_reason' => $goal->cancel_reason,
            'revision' => (int) $goal->revision,
            'key_results' => $krs->map(fn (KeyResult $k): array => $this->keyResultView($k))->values()->all(),
            'allowed_actions' => $this->allowedActions($userId, $goal),
            'created_at' => $goal->created_at === null ? null : CarbonImmutable::parse($goal->created_at)->toIso8601String(),
            'updated_at' => $goal->updated_at === null ? null : CarbonImmutable::parse($goal->updated_at)->toIso8601String(),
        ];
        if ($detail) {
            $row['revisions'] = DB::table('goal_revisions')->where('goal_id', $goal->id)->orderBy('revision')->get()
                ->map(fn ($r): array => ['revision' => (int) $r->revision, 'previous' => json_decode((string) $r->previous, true), 'proposed' => json_decode((string) $r->proposed, true),
                    'reason' => (string) $r->reason, 'created_at' => CarbonImmutable::parse($r->created_at)->toIso8601String()])->values()->all();
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function checkIns(Objective $goal): array
    {
        return array_values(DB::table('goal_checkins as c')->leftJoin('key_results as k', 'k.id', '=', 'c.key_result_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.author_user_id')
            ->where('c.goal_id', $goal->id)->orderByDesc('c.created_at')->limit(200)
            ->get(['c.id', 'c.key_result_id', 'k.title as key_result_title', 'c.value', 'c.progress_pct', 'c.confidence', 'c.comment', 'c.checked_on', 'c.evidence_url', 'c.evidence_document_id', 'u.display_name', 'c.created_at'])
            ->map(fn ($c): array => [
                'id' => (string) $c->id, 'key_result_id' => $c->key_result_id, 'key_result_title' => $c->key_result_title,
                'value' => $this->num($c->value), 'progress_pct' => $this->num($c->progress_pct), 'confidence' => $c->confidence,
                'comment' => $c->comment, 'checked_on' => $this->date($c->checked_on), 'evidence_url' => $c->evidence_url,
                'evidence_document_id' => $c->evidence_document_id, 'author_name' => $c->display_name,
                'created_at' => CarbonImmutable::parse($c->created_at)->toIso8601String(),
            ])->all());
    }

    /**
     * OKR-3 · Árbol de alineación de un ciclo: raíces (corporativos o sin superior visible) con sus aportes, y la lista de
     * objetivos de unidad o individuales sin alinear.
     *
     * @return array{nodes: list<array<string, mixed>>, unaligned: list<array<string, mixed>>}
     */
    public function tree(string $userId, string $cycleId): array
    {
        $cycle = $this->cycle($cycleId);
        $goals = $this->visible($userId)->where('goal_cycle_id', $cycle->id)->where('status', '!=', 'cancelled')->orderBy('level')->orderBy('title')->get();
        $byId = [];
        foreach ($goals as $g) {
            $byId[(string) $g->id] = $g;
        }
        $children = [];
        foreach ($goals as $g) {
            $parent = $g->parent_goal_id === null ? null : (string) $g->parent_goal_id;
            $children[$parent !== null && isset($byId[$parent]) ? $parent : ''][] = $g;
        }
        $node = function (Objective $g) use (&$node, $children, $cycle): array {
            return [
                'id' => (string) $g->id, 'title' => (string) $g->title, 'level' => (string) $g->level, 'status' => (string) $g->status,
                'progress_pct' => (string) $g->progress_pct, 'owner_name' => $this->access->personName($g->owner_employment_id === null ? null : (string) $g->owner_employment_id),
                'org_unit_name' => $g->org_unit_id === null ? null : DB::table('org_units')->where('id', $g->org_unit_id)->value('name'),
                'aligned' => $g->level === 'company' || $g->parent_goal_id !== null,
                'stale' => $this->staleDays($g, $cycle) !== null,
                'children' => array_map($node, $children[(string) $g->id] ?? []),
            ];
        };
        $roots = array_map($node, $children[''] ?? []);
        $unaligned = array_values(array_map(fn (Objective $g): array => ['id' => (string) $g->id, 'title' => (string) $g->title, 'level' => (string) $g->level,
            'owner_name' => $this->access->personName($g->owner_employment_id === null ? null : (string) $g->owner_employment_id), 'status' => (string) $g->status],
            array_filter($goals->all(), fn (Objective $g): bool => $g->level !== 'company' && $g->parent_goal_id === null)));

        return ['nodes' => $roots, 'unaligned' => $unaligned];
    }

    /**
     * OKR-4 · Tablero por unidad: objetivos visibles del ciclo agrupados por la unidad del objetivo o de su dueño.
     *
     * @return array{units: list<array<string, mixed>>, totals: array<string, mixed>, stale: list<array<string, mixed>>}
     */
    public function dashboard(string $userId, string $cycleId, ?string $unitId): array
    {
        $cycle = $this->cycle($cycleId);
        $goals = $this->visible($userId)->where('goal_cycle_id', $cycle->id)->whereIn('status', ['pending_approval', 'active', 'at_risk', 'closed'])->get();
        $units = [];
        $stale = [];
        $totals = ['objectives' => 0, 'at_risk' => 0, 'stale' => 0, 'pending_approval' => 0, 'progress_sum' => '0'];
        foreach ($goals as $g) {
            $unit = $g->org_unit_id ?? ($g->owner_employment_id === null ? null : $this->access->currentUnit((string) $g->owner_employment_id));
            if ($unitId !== null && $unit !== $unitId) {
                continue;
            }
            $key = $unit ?? '';
            $units[$key] ??= ['org_unit_id' => $unit, 'org_unit_name' => $unit === null ? null : DB::table('org_units')->where('id', $unit)->value('name'),
                'objectives' => 0, 'at_risk' => 0, 'stale' => 0, 'pending_approval' => 0, 'progress_sum' => '0'];
            $days = $this->staleDays($g, $cycle);
            foreach ([&$units[$key], &$totals] as &$bucket) {
                $bucket['objectives']++;
                $bucket['at_risk'] += $g->status === 'at_risk' ? 1 : 0;
                $bucket['pending_approval'] += $g->status === 'pending_approval' ? 1 : 0;
                $bucket['stale'] += $days !== null ? 1 : 0;
                $bucket['progress_sum'] = ObjectiveProgress::sum((string) $bucket['progress_sum'], (string) $g->progress_pct);
            }
            unset($bucket);
            if ($days !== null) {
                $stale[] = ['id' => (string) $g->id, 'title' => (string) $g->title, 'owner_name' => $this->access->personName($g->owner_employment_id === null ? null : (string) $g->owner_employment_id),
                    'days_without_update' => $days, 'last_checkin_on' => $this->date($g->last_checkin_on)];
            }
        }
        $finish = function (array $b): array {
            $b['avg_progress_pct'] = $b['objectives'] > 0 ? (string) ObjectiveProgress::average((string) $b['progress_sum'], (int) $b['objectives']) : '0.00';
            unset($b['progress_sum']);

            return $b;
        };

        return ['units' => array_values(array_map($finish, $units)), 'totals' => $finish($totals), 'stale' => $stale];
    }

    /**
     * OKR-4 · Mis objetivos de ciclos no cerrados.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(string $userId): array
    {
        $own = $this->access->ownEmployments($userId);
        if ($own === []) {
            return [];
        }
        $goals = Objective::query()->whereIn('owner_employment_id', $own)->whereIn('status', self::OPEN)
            ->whereIn('goal_cycle_id', GoalCycle::query()->where('status', '!=', 'closed')->select('id'))
            ->orderBy('due_on')->orderBy('title')->get();

        return array_values($goals->map(fn (Objective $g): array => $this->view($userId, $g))->all());
    }

    /**
     * RN-OKR-06 · Recordatorio diario a los dueños de objetivos sin actualizar (una vez por intervalo).
     */
    public function remindStale(string $today): int
    {
        $count = 0;
        $goals = Objective::query()->whereIn('status', ['active', 'at_risk'])->whereNotNull('owner_employment_id')
            ->whereIn('goal_cycle_id', GoalCycle::query()->where('status', 'active')->select('id'))->get();
        foreach ($goals as $goal) {
            $days = $this->staleDays($goal, null, $today);
            if ($days === null) {
                continue;
            }
            $cycle = GoalCycle::query()->whereKey($goal->goal_cycle_id)->first();
            $frequency = $cycle === null ? 14 : $this->frequency($cycle, (string) $goal->owner_employment_id);
            if ($goal->stale_reminded_on !== null && CarbonImmutable::parse((string) $goal->stale_reminded_on)->diffInDays(CarbonImmutable::parse($today)) < $frequency) {
                continue;
            }
            DB::transaction(function () use ($goal, $days, $today): void {
                $goal->stale_reminded_on = $today;
                $goal->save();
                $this->outbox->record(DomainEventTypes::OBJECTIVE_STALE, 'goal', (string) $goal->id, ['goal_id' => (string) $goal->id, 'owner_employment_id' => (string) $goal->owner_employment_id, 'days' => $days]);
                $this->notifier->notify('objectives.stale', $this->access->ownerUsers((string) $goal->owner_employment_id), ['objective' => (string) $goal->title, 'days' => $days], 'goal', (string) $goal->id);
            });
            $count++;
        }

        return $count;
    }

    /**
     * @return list<string>
     */
    public function allowedActions(string $userId, Objective $goal): array
    {
        $out = [];
        foreach ($this->machine->allowedActions((string) $goal->status) as $action) {
            $permission = self::ACTION_PERMISSION[$action] ?? null;
            if ($permission === null) {
                continue;
            }
            $ok = in_array($action, [ObjectiveStateMachine::APPROVE, ObjectiveStateMachine::RETURN], true)
                ? $this->isApprover($userId, $goal)
                : $this->canAct($userId, $goal, $permission);
            if ($ok) {
                $out[] = self::ACTION_SLUG[$action];
            }
        }

        return array_values(array_unique($out));
    }

    public function cycle(string $id): GoalCycle
    {
        $cycle = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? GoalCycle::query()->whereKey($id)->first() : null;
        if (! $cycle instanceof GoalCycle) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.cycle_unknown'));
        }

        return $cycle;
    }

    /**
     * @return array<string, mixed>
     */
    public function keyResultView(KeyResult $k): array
    {
        return [
            'id' => (string) $k->id, 'goal_id' => (string) $k->goal_id, 'title' => (string) $k->title, 'metric_kind' => (string) $k->metric_kind,
            'start_value' => $this->num($k->start_value), 'target_value' => $this->num($k->target_value), 'current_value' => $this->num($k->current_value),
            'unit' => $k->unit, 'weight' => $this->num($k->weight), 'progress_pct' => (string) $k->progress_pct, 'status' => (string) $k->status,
            'milestones' => $k->milestones, 'sort_order' => (int) $k->sort_order,
        ];
    }

    private function closeGoal(Objective $goal, string $next, ?string $score, mixed $comment): Objective
    {
        $from = (string) $goal->status;
        $final = $score ?? (string) $goal->progress_pct;
        $goal->fill(['status' => $next, 'final_score' => $final, 'closing_comment' => $comment, 'closed_at' => now()])->save();
        $this->audit->record('performance.objective.close', 'goal', (string) $goal->id, ['status' => $from], ['status' => $next, 'final_score' => $final]);
        $this->outbox->record(DomainEventTypes::OBJECTIVE_CLOSED, 'goal', (string) $goal->id, ['goal_id' => (string) $goal->id, 'final_score' => $final]);

        return $goal->refresh();
    }

    private function atRisk(Objective $goal, string $reason): void
    {
        $this->outbox->record(DomainEventTypes::OBJECTIVE_AT_RISK, 'goal', (string) $goal->id, ['goal_id' => (string) $goal->id, 'reason' => $reason]);
        if ($goal->owner_employment_id !== null) {
            $this->notifier->notify('objectives.at_risk', $this->access->managerUsers((string) $goal->owner_employment_id),
                ['employee' => (string) $this->access->personName((string) $goal->owner_employment_id), 'objective' => (string) $goal->title, 'reason' => $reason], 'goal', (string) $goal->id);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function storeKeyResult(Objective $goal, array $input, int $order): KeyResult
    {
        if (empty($input['title'])) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.key_result_title'));
        }
        $data = $this->keyResultData($input, true);
        $kr = new KeyResult;
        $kr->fill($data + ['goal_id' => $goal->id, 'sort_order' => $order, 'status' => 'on_track']);
        $kr->current_value ??= $kr->start_value;
        $kr->progress_pct = ObjectiveProgress::keyResult((string) $kr->metric_kind, $this->num($kr->start_value), $this->num($kr->target_value), $this->num($kr->current_value), $kr->milestones);
        $kr->save();

        return $kr;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function keyResultData(array $input, bool $creating): array
    {
        $kind = (string) ($input['metric_kind'] ?? 'number');
        if (! in_array($kind, ['number', 'percent', 'currency', 'boolean', 'milestone'], true)) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.metric_kind'));
        }
        $data = [];
        foreach (['title', 'unit'] as $f) {
            if (array_key_exists($f, $input)) {
                $data[$f] = $input[$f] === null ? null : mb_substr((string) $input[$f], 0, 240);
            }
        }
        foreach (['start_value', 'target_value', 'weight'] as $f) {
            if (array_key_exists($f, $input)) {
                if ($input[$f] !== null && ! is_numeric($input[$f])) {
                    throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.number_required', ['field' => $f]));
                }
                $data[$f] = $input[$f] === null ? null : (string) $input[$f];
            }
        }
        if (isset($data['weight']) && (ObjectiveProgress::compare((string) $data['weight'], '0') < 0 || ObjectiveProgress::compare((string) $data['weight'], '100') > 0)) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.weight_range'));
        }
        if ($kind === 'milestone' && array_key_exists('milestones', $input)) {
            $data['milestones'] = array_values(array_map(fn ($m): array => ['title' => (string) (((array) $m)['title'] ?? ''), 'done' => (bool) (((array) $m)['done'] ?? false)], (array) $input['milestones']));
        }
        if ($kind === 'percent' && $creating && ! array_key_exists('target_value', $input)) {
            $data['target_value'] = '100';
        }
        if ($kind === 'boolean' && $creating) {
            $data += ['start_value' => '0', 'target_value' => '1'];
        }
        if ($creating || array_key_exists('metric_kind', $input)) {
            $data['metric_kind'] = $kind;
        }

        return $data;
    }

    private function recalculate(Objective $goal): void
    {
        $krs = KeyResult::query()->where('goal_id', $goal->id)->get();
        $goal->progress_pct = ObjectiveProgress::objective(array_values($krs->map(fn (KeyResult $k): array => ['progress' => (string) $k->progress_pct, 'weight' => $this->num($k->weight)])->all()));
        $goal->save();
    }

    private function keyResult(Objective $goal, string $id): KeyResult
    {
        $kr = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? KeyResult::query()->whereKey($id)->where('goal_id', $goal->id)->first() : null;
        if (! $kr instanceof KeyResult) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.key_result_unknown'));
        }

        return $kr;
    }

    private function assertDraft(Objective $goal): void
    {
        if ($goal->status !== 'draft') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.objectives.use_change_target'));
        }
    }

    private function canAct(string $userId, Objective $goal, string $permission): bool
    {
        if (! $this->access->has($userId, $permission)) {
            return false;
        }
        if ($goal->level !== 'individual' || $goal->owner_employment_id === null) {
            return $this->access->has($userId, self::MANAGE_COMPANY)
                || ($goal->owner_employment_id !== null && $this->access->reaches($userId, $permission, (string) $goal->owner_employment_id));
        }

        return $this->access->reaches($userId, $permission, (string) $goal->owner_employment_id);
    }

    private function assertCanAct(string $userId, Objective $goal, string $permission): void
    {
        if (! $this->canAct($userId, $goal, $permission)) {
            throw new AyniException('forbidden', 403, (string) trans('performance.objectives.not_allowed'));
        }
    }

    /** Aprueba su jefe (alcance de equipo) o RRHH; nunca el dueño (separación de funciones). */
    private function isApprover(string $userId, Objective $goal): bool
    {
        if (! $this->access->has($userId, 'performance.objectives.activate')) {
            return false;
        }
        if ($goal->owner_employment_id === null) {
            return $this->access->has($userId, self::MANAGE_COMPANY);
        }
        if (in_array((string) $goal->owner_employment_id, $this->access->ownEmployments($userId), true)) {
            return false;
        }

        return $this->access->reaches($userId, 'performance.objectives.activate', (string) $goal->owner_employment_id, false);
    }

    private function assertApprover(string $userId, Objective $goal): void
    {
        if (! $this->isApprover($userId, $goal)) {
            throw new AyniException('forbidden', 403, (string) trans('performance.objectives.not_approver'));
        }
    }

    private function assertManagesCompany(string $userId): void
    {
        if (! $this->access->has($userId, self::MANAGE_COMPANY)) {
            throw new AyniException('forbidden', 403, (string) trans('performance.objectives.company_only'));
        }
    }

    private function assertEmployment(string $id): void
    {
        if (preg_match('/^[0-9a-f-]{36}$/i', $id) !== 1 || ! DB::table('employments')->where('id', $id)->whereIn('status', ['active', 'suspended', 'terminating'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.owner_unknown'));
        }
    }

    private function assertUnit(mixed $unit): void
    {
        if ($unit !== null && (preg_match('/^[0-9a-f-]{36}$/i', (string) $unit) !== 1 || ! DB::table('org_units')->where('id', $unit)->whereNull('deleted_at')->exists())) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.unit_unknown'));
        }
    }

    /** OKR-3 · El objetivo superior es del mismo ciclo, está abierto, el usuario lo ve y no crea un ciclo. */
    private function assertParent(string $userId, mixed $parentId, string $cycleId, ?string $selfId): ?string
    {
        if ($parentId === null || $parentId === '') {
            return null;
        }
        $parent = preg_match('/^[0-9a-f-]{36}$/i', (string) $parentId) === 1 ? $this->visible($userId)->whereKey($parentId)->first() : null;
        if (! $parent instanceof Objective || (string) $parent->goal_cycle_id !== $cycleId || $parent->status === 'cancelled') {
            throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.parent_invalid'));
        }
        $cursor = $parent;
        for ($i = 0; $i < 50 && $cursor instanceof Objective; $i++) {
            if ($selfId !== null && (string) $cursor->id === $selfId) {
                throw new AyniException('validation_failed', 422, (string) trans('performance.objectives.parent_cycle'));
            }
            $cursor = $cursor->parent_goal_id === null ? null : Objective::query()->whereKey($cursor->parent_goal_id)->first();
        }

        return (string) $parent->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Objective $goal): array
    {
        return ['title' => (string) $goal->title, 'level' => (string) $goal->level, 'status' => (string) $goal->status, 'weight' => $this->num($goal->weight),
            'visibility' => (string) $goal->visibility, 'parent_goal_id' => $goal->parent_goal_id, 'owner_employment_id' => $goal->owner_employment_id];
    }

    private function num(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = (string) $value;

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    private function date(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }
}
