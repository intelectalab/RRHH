<?php

namespace App\Modules\Surveys\Application;

use App\Modules\Surveys\Domain\ActionPlanStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ENC-7 · Planes de acción con seguimiento (E-25).
 *
 *  - Cada plan nace de los resultados de una encuesta cerrada, para un área (opcional) y una dimensión de esa encuesta;
 *    guarda su línea base (el puntaje de la dimensión en el área, si cumple el umbral) y se compara con la medición
 *    siguiente.
 *  - Cada acción tiene responsable y fecha y crea su tarea en la bandeja (motor de tareas, WFL-8).
 *  - El avance es el porcentaje de acciones hechas sobre las no descartadas (lo calcula el servidor).
 *  - RN-ENC-10 · Un plan activo que vence sin avance alerta una vez a su responsable y a RRHH.
 *  - Los jefes gestionan los planes de las unidades de su equipo (o los suyos); RRHH, todos.
 */
final class ActionPlans
{
    public const VIEW = 'engagement.action_plans.view';

    private M $machine;

    public function __construct(
        private readonly SurveyAccess $access,
        private readonly Surveys $surveys,
        private readonly SurveyResults $results,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {
        $this->machine = new M;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters, string $userId): array
    {
        $q = DB::table('survey_action_plans')->whereNull('deleted_at');
        $this->scope($q, $userId);
        foreach (['survey_id', 'org_unit_id', 'status', 'dimension'] as $f) {
            if (isset($filters[$f]) && is_string($filters[$f]) && $filters[$f] !== '') {
                if (str_ends_with($f, '_id') && ! SurveyAccess::isUuid($filters[$f])) {
                    throw SurveyAccess::invalid($f, (string) trans('surveys.validation.reference_invalid'));
                }
                $q->where($f, $filters[$f]);
            }
        }
        if (isset($filters['q']) && is_string($filters['q']) && $filters['q'] !== '') {
            $q->where('title', 'ilike', '%'.$filters['q'].'%');
        }

        return array_values($q->orderBy('due_on')->orderByDesc('created_at')->limit(300)->get()->map(fn (\stdClass $p): array => $this->present($p, false))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        return $this->present($this->find($id, $userId), true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId): array
    {
        $s = SurveyAccess::isUuid($input['survey_id'] ?? null) ? DB::table('surveys')->where('id', $input['survey_id'])->whereNull('deleted_at')->first() : null;
        if ($s === null) {
            throw SurveyAccess::invalid('survey_id', (string) trans('surveys.validation.reference_invalid'));
        }
        if (! in_array($s->status, ['closed', 'results_published', 'archived'], true)) {
            throw new AyniException('results_not_available', 409, (string) trans('surveys.results.not_available'));
        }
        $data = $this->input($input, $userId, $s);

        return DB::transaction(function () use ($s, $data, $userId): array {
            $baseline = $this->results->dimensionScore($s, (string) $data['dimension'], $data['org_unit_id']);
            $id = (string) DB::table('survey_action_plans')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'survey_id' => $s->id, 'status' => 'draft',
                'baseline_score' => $baseline, 'created_by_user_id' => $userId] + $data);
            $this->audit->record('action_plan.created', 'survey_action_plan', $id, null, $data + ['baseline_score' => $baseline]);
            $this->outbox->record(DomainEventTypes::ACTION_PLAN_CREATED, 'survey_action_plan', $id, ['action_plan_id' => $id, 'survey_id' => (string) $s->id, 'dimension' => (string) $data['dimension']]);

            return $this->show($id, $userId);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input, string $userId): array
    {
        $p = $this->find($id, $userId);
        if (! in_array($p->status, ['draft', 'active'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('surveys.plans.closed'));
        }
        $s = DB::table('surveys')->where('id', $p->survey_id)->first();
        $data = $this->input($input + ['dimension' => $p->dimension, 'title' => $p->title, 'org_unit_id' => $p->org_unit_id, 'owner_user_id' => $p->owner_user_id,
            'due_on' => $p->due_on, 'description' => $p->description], $userId, $s ?? throw SurveyAccess::notFound());
        DB::transaction(function () use ($p, $data): void {
            DB::table('survey_action_plans')->where('id', $p->id)->update($data + ['lock_version' => DB::raw('lock_version + 1')]);
            $this->audit->record('action_plan.updated', 'survey_action_plan', (string) $p->id, array_intersect_key((array) $p, $data), $data);
        });

        return $this->show($id, $userId);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, array $input, string $userId): array
    {
        $p = $this->find($id, $userId);
        $to = $this->machine->getNextState((string) $p->status, $action);
        $reason = isset($input['reason']) && is_string($input['reason']) ? trim($input['reason']) : '';
        if ($action === M::CANCEL && $reason === '') {
            throw SurveyAccess::invalid('reason', (string) trans('surveys.plans.reason_required'));
        }
        $changes = ['status' => $to] + match ($action) {
            M::ACTIVATE => ['activated_at' => now()],
            M::COMPLETE => ['completed_at' => now()],
            default => ['cancelled_reason' => mb_substr($reason, 0, 2000)],
        };
        DB::transaction(function () use ($p, $changes, $action): void {
            DB::table('survey_action_plans')->where('id', $p->id)->update($changes);
            if ($action === M::CANCEL) {
                // Las acciones abiertas de un plan cancelado se descartan y sus tareas se cancelan.
                $open = DB::table('survey_action_items')->where('survey_action_plan_id', $p->id)->whereIn('status', ['pending', 'in_progress']);
                DB::table('hr_tasks')->whereIn('id', (clone $open)->whereNotNull('hr_task_id')->pluck('hr_task_id'))->whereIn('status', ['pending', 'in_progress'])->update(['status' => 'cancelled']);
                $open->update(['status' => 'dropped']);
            }
            $this->audit->record("action_plan.{$action}", 'survey_action_plan', (string) $p->id, ['status' => $p->status], $changes);
            if ($action === M::COMPLETE) {
                $this->outbox->record(DomainEventTypes::ACTION_PLAN_COMPLETED, 'survey_action_plan', (string) $p->id, ['action_plan_id' => (string) $p->id, 'survey_id' => (string) $p->survey_id]);
            }
        });

        return $this->show($id, $userId);
    }

    /**
     * Agrega una acción con responsable y fecha; crea su tarea en la bandeja del responsable.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addItem(string $id, array $input, string $userId): array
    {
        $p = $this->find($id, $userId);
        if (! in_array($p->status, ['draft', 'active'], true)) {
            throw new AyniException('plan_closed', 409, (string) trans('surveys.plans.closed'));
        }
        $description = trim((string) ($input['description'] ?? ''));
        if ($description === '' || mb_strlen($description) > 2000) {
            throw SurveyAccess::invalid('description', (string) trans('surveys.plans.description_required'));
        }
        $owner = $input['owner_user_id'] ?? $p->owner_user_id ?? $userId;
        if (! SurveyAccess::isUuid($owner) || ! DB::table('users')->where('id', $owner)->where('status', 'active')->exists()) {
            throw SurveyAccess::invalid('owner_user_id', (string) trans('surveys.plans.owner_invalid'));
        }
        $due = $this->date($input['due_on'] ?? null, 'due_on');

        return DB::transaction(function () use ($p, $description, $owner, $due, $userId): array {
            $task = (string) DB::table('hr_tasks')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
                'title' => mb_substr((string) trans('surveys.plans.task_title', ['plan' => $p->title]), 0, 200), 'description' => $description,
                'assignee_user_id' => $owner, 'created_by_user_id' => $userId, 'subject_type' => 'survey_action_plan', 'subject_id' => $p->id,
                'due_on' => $due, 'priority' => 'normal', 'status' => 'pending']);
            $this->outbox->record(DomainEventTypes::TASK_ASSIGNED, 'task', $task, ['task_id' => $task, 'assignee_user_id' => (string) $owner, 'assignee_role_id' => null, 'due_on' => $due]);
            $itemId = (string) DB::table('survey_action_items')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'survey_action_plan_id' => $p->id,
                'description' => $description, 'owner_user_id' => $owner, 'due_on' => $due, 'status' => 'pending', 'hr_task_id' => $task]);
            $this->audit->record('action_plan.item_added', 'survey_action_plan', (string) $p->id, null, ['item_id' => $itemId, 'owner_user_id' => $owner, 'due_on' => $due, 'hr_task_id' => $task]);

            return $this->show((string) $p->id, $userId);
        });
    }

    /**
     * Registra el avance de una acción (en curso, hecha o descartada) y lo refleja en su tarea.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateItem(string $id, string $itemId, array $input, string $userId): array
    {
        $p = $this->find($id, $userId);
        $item = SurveyAccess::isUuid($itemId) ? DB::table('survey_action_items')->where('id', $itemId)->where('survey_action_plan_id', $p->id)->first() : null;
        if ($item === null) {
            throw SurveyAccess::notFound();
        }
        if (! in_array($p->status, ['draft', 'active'], true) || in_array($item->status, ['done', 'dropped'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('surveys.plans.item_closed'));
        }
        $status = $input['status'] ?? $item->status;
        if (! in_array($status, ['pending', 'in_progress', 'done', 'dropped'], true)) {
            throw SurveyAccess::invalid('status', (string) trans('surveys.plans.item_status'));
        }
        $note = isset($input['progress_note']) && is_string($input['progress_note']) ? mb_substr(trim($input['progress_note']), 0, 2000) : $item->progress_note;
        if ($status === 'dropped' && ($note === null || $note === '')) {
            throw SurveyAccess::invalid('progress_note', (string) trans('surveys.plans.reason_required'));
        }
        DB::transaction(function () use ($p, $item, $status, $note): void {
            DB::table('survey_action_items')->where('id', $item->id)->update(['status' => $status, 'progress_note' => $note,
                'completed_at' => $status === 'done' ? now() : null, 'lock_version' => DB::raw('lock_version + 1')]);
            if ($item->hr_task_id !== null) {
                DB::table('hr_tasks')->where('id', $item->hr_task_id)->whereIn('status', ['pending', 'in_progress'])
                    ->update(['status' => match ($status) {
                        'done' => 'done',
                        'dropped' => 'cancelled',
                        default => $status,
                    }]);
            }
            $this->audit->record('action_plan.item_updated', 'survey_action_plan', (string) $p->id, ['item_id' => $item->id, 'status' => $item->status], ['item_id' => $item->id, 'status' => $status, 'progress_note' => $note]);
        });

        return $this->show($id, $userId);
    }

    /**
     * ENC-7 · Tablero por unidad: planes por estado, avance promedio, vencidos y comparación con la medición siguiente.
     *
     * @return array<string, mixed>
     */
    public function dashboard(string $userId): array
    {
        $q = DB::table('survey_action_plans')->whereNull('deleted_at')->where('status', '<>', 'cancelled');
        $this->scope($q, $userId);
        $names = $this->surveys->unitNames();
        $units = [];
        foreach ($q->get() as $p) {
            $key = $p->org_unit_id === null ? '' : (string) $p->org_unit_id;
            $present = $this->present($p, false);
            $u = $units[$key] ?? ['org_unit_id' => $p->org_unit_id, 'name' => $p->org_unit_id === null ? (string) trans('surveys.plans.whole_organization') : ($names[$key] ?? $key),
                'plans' => 0, 'draft' => 0, 'active' => 0, 'completed' => 0, 'overdue' => 0, 'progress_sum' => 0, 'improved' => 0, 'compared' => 0];
            $u['plans']++;
            $u[(string) $p->status] = ($u[(string) $p->status] ?? 0) + 1;
            $u['overdue'] += $present['overdue'] ? 1 : 0;
            $u['progress_sum'] += (int) $present['progress'];
            if ($present['current_score'] !== null && $present['baseline_score'] !== null) {
                $u['compared']++;
                $u['improved'] += bccomp(SurveyAccess::decimal($present['current_score']), SurveyAccess::decimal($present['baseline_score']), 1) > 0 ? 1 : 0;
            }
            $units[$key] = $u;
        }
        $rows = array_values(array_map(function (array $u): array {
            $u['average_progress'] = $u['plans'] === 0 ? 0 : intdiv($u['progress_sum'], $u['plans']);
            unset($u['progress_sum']);

            return $u;
        }, $units));
        usort($rows, fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return ['units' => $rows];
    }

    /**
     * RN-ENC-10 · Planes activos vencidos sin avance: una alerta a su responsable y a RRHH.
     */
    public function alertOverdue(): int
    {
        $today = LocalDate::string();
        $sent = 0;
        foreach (DB::table('survey_action_plans')->whereNull('deleted_at')->where('status', 'active')->whereNotNull('due_on')->where('due_on', '<', $today)->whereNull('overdue_alerted_on')->get() as $p) {
            if ($this->progress((string) $p->id) > 0) {
                continue;
            }
            $role = DB::table('roles')->where('system_role_code', 'rrhh')->whereNull('deleted_at')->value('id');
            $hr = $role === null ? [] : array_map('strval', $this->notifier->usersWithRole((string) $role));
            $users = array_values(array_unique(array_filter([...$hr, $p->owner_user_id === null ? null : (string) $p->owner_user_id])));
            DB::transaction(function () use ($p, $users, $today): void {
                DB::table('survey_action_plans')->where('id', $p->id)->update(['overdue_alerted_on' => $today]);
                $this->outbox->record(DomainEventTypes::ACTION_PLAN_OVERDUE, 'survey_action_plan', (string) $p->id, ['action_plan_id' => (string) $p->id, 'due_on' => (string) $p->due_on]);
                if ($users !== []) {
                    $this->notifier->notify('surveys.action_plan_overdue', $users, ['plan' => (string) $p->title, 'due_on' => (string) $p->due_on], 'survey_action_plan', (string) $p->id);
                }
            });
            $sent++;
        }

        return $sent;
    }

    private function find(string $id, string $userId): \stdClass
    {
        if (! SurveyAccess::isUuid($id)) {
            throw SurveyAccess::notFound();
        }
        $q = DB::table('survey_action_plans')->where('id', $id)->whereNull('deleted_at');
        $this->scope($q, $userId);

        return $q->first() ?? throw SurveyAccess::notFound();
    }

    /**
     * El jefe ve los planes de las unidades de su equipo, los suyos y los que creó.
     */
    private function scope(Builder $q, string $userId): void
    {
        $units = $this->access->units($userId, self::VIEW);
        if ($units === null) {
            return;
        }
        $q->where(fn ($w) => $w->whereIn('org_unit_id', $units === [] ? ['00000000-0000-0000-0000-000000000000'] : $units)
            ->orWhere('owner_user_id', $userId)->orWhere('created_by_user_id', $userId));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function input(array $in, string $userId, \stdClass $s): array
    {
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            throw SurveyAccess::invalid('title', (string) trans('surveys.validation.title_required'));
        }
        $dimension = (string) ($in['dimension'] ?? '');
        if (! in_array($dimension, $this->surveys->array($s->dimensions), true)) {
            throw SurveyAccess::invalid('dimension', (string) trans('surveys.plans.dimension_invalid'));
        }
        $unit = $in['org_unit_id'] ?? null;
        if ($unit !== null) {
            if (! SurveyAccess::isUuid($unit) || ! DB::table('org_units')->where('id', $unit)->exists()) {
                throw SurveyAccess::invalid('org_unit_id', (string) trans('surveys.validation.reference_invalid'));
            }
            $units = $this->access->units($userId, self::VIEW);
            if ($units !== null && ! in_array($unit, $units, true)) {
                throw SurveyAccess::invalid('org_unit_id', (string) trans('surveys.plans.unit_out_of_scope'));
            }
        } elseif ($this->access->units($userId, self::VIEW) !== null) {
            throw SurveyAccess::invalid('org_unit_id', (string) trans('surveys.plans.unit_required'));
        }
        $owner = $in['owner_user_id'] ?? $userId;
        if (! SurveyAccess::isUuid($owner) || ! DB::table('users')->where('id', $owner)->where('status', 'active')->exists()) {
            throw SurveyAccess::invalid('owner_user_id', (string) trans('surveys.plans.owner_invalid'));
        }

        return [
            'title' => $title,
            'description' => isset($in['description']) ? mb_substr((string) $in['description'], 0, 4000) : null,
            'dimension' => $dimension,
            'org_unit_id' => $unit,
            'owner_user_id' => $owner,
            'due_on' => $this->date($in['due_on'] ?? null, 'due_on'),
        ];
    }

    private function date(mixed $v, string $field): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
            throw SurveyAccess::invalid($field, (string) trans('surveys.validation.date'));
        }

        return $v;
    }

    private function progress(string $planId): int
    {
        $r = DB::table('survey_action_items')->where('survey_action_plan_id', $planId)->where('status', '<>', 'dropped')
            ->selectRaw("count(*) as total, count(*) filter (where status = 'done') as done")->first();
        $total = (int) ($r->total ?? 0);

        return $total === 0 ? 0 : intdiv((int) ($r->done ?? 0) * 100, $total);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $p, bool $full): array
    {
        $s = DB::table('surveys')->where('id', $p->survey_id)->first();
        $progress = $this->progress((string) $p->id);
        $next = $s === null ? null : $this->results->next($s);
        $current = $next === null ? null : $this->results->dimensionScore($next, (string) $p->dimension, $p->org_unit_id === null ? null : (string) $p->org_unit_id);
        $out = [
            'id' => (string) $p->id,
            'survey_id' => (string) $p->survey_id,
            'survey_title' => $s?->title,
            'org_unit_id' => $p->org_unit_id,
            'org_unit_name' => $p->org_unit_id === null ? null : DB::table('org_units')->where('id', $p->org_unit_id)->value('name'),
            'title' => (string) $p->title,
            'description' => $p->description,
            'dimension' => (string) $p->dimension,
            'baseline_score' => $p->baseline_score === null ? null : (string) $p->baseline_score,
            'current_score' => $current,
            'next_survey_id' => $next?->id,
            'owner_user_id' => $p->owner_user_id,
            'owner_name' => $p->owner_user_id === null ? null : DB::table('users')->where('id', $p->owner_user_id)->value('display_name'),
            'due_on' => $p->due_on,
            'progress' => $progress,
            'status' => (string) $p->status,
            'overdue' => $p->status === 'active' && $p->due_on !== null && CarbonImmutable::parse((string) $p->due_on)->lt(LocalDate::today()),
            'activated_at' => $p->activated_at === null ? null : CarbonImmutable::parse((string) $p->activated_at)->toIso8601String(),
            'completed_at' => $p->completed_at === null ? null : CarbonImmutable::parse((string) $p->completed_at)->toIso8601String(),
            'cancelled_reason' => $p->cancelled_reason,
            'allowed_actions' => $this->machine->allowedActions((string) $p->status),
            'created_at' => CarbonImmutable::parse((string) $p->created_at)->toIso8601String(),
            'updated_at' => CarbonImmutable::parse((string) $p->updated_at)->toIso8601String(),
        ];
        if ($full) {
            $out['items'] = array_values(DB::table('survey_action_items')->where('survey_action_plan_id', $p->id)->orderBy('created_at')->get()
                ->map(fn (\stdClass $i): array => ['id' => (string) $i->id, 'description' => (string) $i->description, 'owner_user_id' => $i->owner_user_id,
                    'owner_name' => $i->owner_user_id === null ? null : DB::table('users')->where('id', $i->owner_user_id)->value('display_name'),
                    'due_on' => $i->due_on, 'status' => (string) $i->status, 'progress_note' => $i->progress_note, 'hr_task_id' => $i->hr_task_id,
                    'completed_at' => $i->completed_at === null ? null : CarbonImmutable::parse((string) $i->completed_at)->toIso8601String()])->all());
        }

        return $out;
    }
}
