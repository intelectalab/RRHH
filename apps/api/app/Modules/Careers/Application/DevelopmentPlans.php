<?php

namespace App\Modules\Careers\Application;

use App\Modules\Careers\Domain\DevelopmentPlanStateMachine as M;
use App\Modules\Careers\Domain\NineBox;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Talent\CompetencyLevels;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * CAR-1 · Planes de desarrollo individual.
 *
 *  - El plan parte de las brechas de la persona frente al perfil de su puesto (o del puesto destino, CAR-3) y admite
 *    acciones propias: curso, mentoría, proyecto, lectura, coaching, rotación o seguimiento, con responsable y fechas.
 *  - Se acuerda entre colaborador y jefe: el colaborador da su conformidad desde su portal y recién entonces el jefe
 *    lo activa; rige de starts_on a due_on. Completar o cancelar lo cierra.
 *  - RN-CAR-04 · Una acción de curso crea su inscripción y su avance se refleja en el plan.
 *  - El avance del plan es el promedio del avance de sus acciones no descartadas; se ve en la ficha.
 */
final class DevelopmentPlans
{
    public const VIEW = 'careers.development_plans.view';

    public const KINDS = ['course', 'mentoring', 'project', 'reading', 'coaching', 'rotation', 'follow_up', 'other'];

    private M $machine;

    public function __construct(
        private readonly CareersAccess $access,
        private readonly CompetencyLevels $levels,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {
        $this->machine = new M;
    }

    /**
     * @param  array<string, string>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = DB::table('development_plans')->whereNull('deleted_at');
        $this->access->applyScope($q, $userId, self::VIEW, 'development_plans.employment_id', true);
        if (isset($filters['employment_id'])) {
            $q->where('employment_id', $filters['employment_id']);
        }
        if (isset($filters['status'])) {
            $q->where('status', $filters['status']);
        }
        if (isset($filters['q'])) {
            $q->where('title', 'ilike', '%'.$filters['q'].'%');
        }

        return $q->orderByDesc('created_at')->limit(200)->get()->map(fn (\stdClass $p): array => $this->present($p, $userId))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        return $this->present($this->reachable($id, $userId, self::VIEW, true), $userId);
    }

    /**
     * Mis planes (colaborador): solo los de mis relaciones laborales.
     *
     * @return array<int, array<string, mixed>>
     */
    public function mine(string $userId): array
    {
        $own = $this->access->ownEmployments($userId);

        return DB::table('development_plans')->whereNull('deleted_at')->whereIn('employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own)
            ->whereIn('status', ['draft', 'active', 'completed'])->orderByDesc('created_at')->get()->map(fn (\stdClass $p): array => $this->present($p, $userId))->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId): array
    {
        $employment = is_string($input['employment_id'] ?? null) ? $input['employment_id'] : '';
        if (preg_match('/^[0-9a-f-]{36}$/i', $employment) !== 1 || ! $this->access->reaches($userId, 'careers.development_plans.create', $employment)) {
            throw CareersAccess::invalid('employment_id', (string) trans('careers.plans.employment_invalid'));
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw CareersAccess::invalid('title', (string) trans('careers.plans.title_required'));
        }
        $origin = (string) ($input['origin'] ?? 'manager');
        if (! in_array($origin, ['review', 'succession', 'career', 'self', 'manager'], true)) {
            throw CareersAccess::invalid('origin', (string) trans('careers.plans.origin_invalid'));
        }
        [$starts, $due] = $this->dates($input['starts_on'] ?? null, $input['due_on'] ?? null);
        $target = $this->optionalId($input, 'target_job_profile_id', 'job_profiles');
        $cycle = $this->optionalId($input, 'performance_cycle_id', 'performance_cycles');
        $gapIds = array_values(array_filter((array) ($input['gap_competency_ids'] ?? []), 'is_string'));
        $gaps = $gapIds === [] ? [] : $this->gapsFor($employment, $target);

        return DB::transaction(function () use ($employment, $title, $origin, $starts, $due, $target, $cycle, $gapIds, $gaps, $userId): array {
            $id = (string) DB::table('development_plans')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $employment, 'title' => $title, 'origin' => $origin,
                'performance_cycle_id' => $cycle, 'target_job_profile_id' => $target, 'starts_on' => $starts, 'due_on' => $due,
                'status' => 'draft', 'created_by_user_id' => $userId,
            ]);
            $order = 0;
            foreach ($gapIds as $competency) {
                $gap = $gaps[$competency] ?? null;
                if ($gap === null) {
                    throw CareersAccess::invalid('gap_competency_ids', (string) trans('careers.plans.gap_unknown'));
                }
                $this->insertAction($id, $employment, [
                    'competency_id' => $competency, 'current_level' => $gap['current_level'] === null ? null : (int) round((float) $gap['current_level']),
                    'target_level' => $gap['required_level'], 'action_kind' => 'follow_up', 'source' => 'gap',
                    'description' => (string) trans('careers.plans.gap_action', ['name' => $gap['competency_name']]), 'sort_order' => $order++,
                ]);
            }
            $this->recalc($id);
            $this->outbox->record(DomainEventTypes::DEVELOPMENT_PLAN_CREATED, 'development_plan', $id, ['development_plan_id' => $id, 'employment_id' => $employment, 'origin' => $origin]);
            $plan = $this->find($id);
            $this->audit->record('development_plan.created', 'development_plan', $id, null, (array) $plan);

            return $this->present($plan, $userId);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input, string $userId): array
    {
        $plan = $this->reachable($id, $userId, 'careers.development_plans.update');
        $this->machine->getNextState((string) $plan->status, M::ADD_ACTION);
        $changes = [];
        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);
            if ($title === '') {
                throw CareersAccess::invalid('title', (string) trans('careers.plans.title_required'));
            }
            $changes['title'] = $title;
        }
        if (array_key_exists('starts_on', $input) || array_key_exists('due_on', $input)) {
            [$changes['starts_on'], $changes['due_on']] = $this->dates($input['starts_on'] ?? $plan->starts_on, $input['due_on'] ?? $plan->due_on);
        }
        if (array_key_exists('target_job_profile_id', $input)) {
            $changes['target_job_profile_id'] = $this->optionalId($input, 'target_job_profile_id', 'job_profiles');
        }
        if (array_key_exists('closing_notes', $input)) {
            $changes['closing_notes'] = $this->text($input['closing_notes']);
        }
        if ($changes !== []) {
            DB::transaction(function () use ($plan, $changes): void {
                DB::table('development_plans')->where('id', $plan->id)->update($changes);
                $this->audit->record('development_plan.updated', 'development_plan', (string) $plan->id, (array) $plan, (array) $this->find((string) $plan->id));
            });
        }

        return $this->present($this->find($id), $userId);
    }

    /**
     * Conformidad del colaborador (solo sobre su propio plan en borrador).
     *
     * @return array<string, mixed>
     */
    public function agree(string $id, string $userId, ?string $comment): array
    {
        $plan = $this->find($id);
        if (! in_array((string) $plan->employment_id, $this->access->ownEmployments($userId), true)) {
            throw CareersAccess::notFound();
        }
        $this->machine->getNextState((string) $plan->status, M::AGREE);
        DB::transaction(function () use ($plan, $userId, $comment): void {
            DB::table('development_plans')->where('id', $plan->id)->update(['employee_agreed_at' => now(), 'employee_agreed_by_user_id' => $userId,
                'employee_agreement_comment' => $this->text($comment)]);
            $this->audit->record('development_plan.agreed', 'development_plan', (string) $plan->id, (array) $plan, (array) $this->find((string) $plan->id));
        });

        return $this->present($this->find($id), $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, string $userId, ?string $reason = null, ?string $notes = null): array
    {
        $permission = match ($action) {
            M::ACTIVATE => 'careers.development_plans.activate',
            M::COMPLETE => 'careers.development_plans.complete',
            default => 'careers.development_plans.update',
        };
        $plan = $this->reachable($id, $userId, $permission);
        $to = $this->machine->getNextState((string) $plan->status, $action);
        $changes = ['status' => $to];
        if ($action === M::ACTIVATE) {
            if ($plan->employee_agreed_at === null) {
                throw new AyniException('employee_agreement_required', 409, (string) trans('careers.plans.agreement_required'));
            }
            if (! DB::table('development_plan_actions')->where('development_plan_id', $id)->where('status', '!=', 'dropped')->exists()) {
                throw CareersAccess::invalid('actions', (string) trans('careers.plans.actions_required'));
            }
            $changes += ['activated_at' => now(), 'activated_by_user_id' => $userId, 'starts_on' => $plan->starts_on ?? LocalDate::string()];
        } elseif ($action === M::COMPLETE) {
            $changes += ['completed_at' => now(), 'completed_by_user_id' => $userId, 'closing_notes' => $this->text($notes) ?? $plan->closing_notes];
        } elseif ($action === M::CANCEL) {
            $reason = $this->text($reason);
            if ($reason === null) {
                throw CareersAccess::invalid('reason', (string) trans('careers.reason_required'));
            }
            $changes += ['cancelled_at' => now(), 'cancel_reason' => $reason];
        }
        DB::transaction(function () use ($plan, $changes, $action): void {
            DB::table('development_plans')->where('id', $plan->id)->update($changes);
            $after = $this->find((string) $plan->id);
            if ($action === M::COMPLETE) {
                $this->outbox->record(DomainEventTypes::DEVELOPMENT_PLAN_COMPLETED, 'development_plan', (string) $plan->id,
                    ['development_plan_id' => (string) $plan->id, 'employment_id' => (string) $plan->employment_id, 'progress_pct' => (int) $after->progress_pct]);
            }
            $this->audit->record("development_plan.{$action}", 'development_plan', (string) $plan->id, (array) $plan, (array) $after, $changes['cancel_reason'] ?? null);
        });

        return $this->present($this->find($id), $userId);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addAction(string $planId, array $input, string $userId): array
    {
        $plan = $this->reachable($planId, $userId, 'careers.development_plans.update');
        $this->machine->getNextState((string) $plan->status, M::ADD_ACTION);
        $data = $this->actionInput($input, (string) $plan->employment_id, null);
        $data['sort_order'] = (int) DB::table('development_plan_actions')->where('development_plan_id', $planId)->max('sort_order') + 1;
        DB::transaction(function () use ($plan, $data): void {
            $actionId = $this->insertAction((string) $plan->id, (string) $plan->employment_id, $data);
            $this->recalc((string) $plan->id);
            $this->audit->record('development_plan.action_added', 'development_plan_action', $actionId, null, (array) DB::table('development_plan_actions')->where('id', $actionId)->first());
        });

        return $this->present($this->find($planId), $userId);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateAction(string $planId, string $actionId, array $input, string $userId): array
    {
        $plan = $this->reachable($planId, $userId, 'careers.development_plans.update');
        $this->machine->getNextState((string) $plan->status, M::ADD_ACTION);
        $action = $this->action($planId, $actionId);
        if (in_array($action->status, ['done', 'dropped'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('careers.plans.action_closed'));
        }
        $data = $this->actionInput($input + (array) $action, (string) $plan->employment_id, $action);
        unset($data['source']);
        if (array_key_exists('follow_up_notes', $input)) {
            $data['follow_up_notes'] = $this->text($input['follow_up_notes']);
        }
        DB::transaction(function () use ($action, $data): void {
            DB::table('development_plan_actions')->where('id', $action->id)->update($data);
            $this->audit->record('development_plan.action_updated', 'development_plan_action', (string) $action->id, (array) $action, (array) DB::table('development_plan_actions')->where('id', $action->id)->first());
        });

        return $this->present($this->find($planId), $userId);
    }

    /**
     * Avance de una acción: el jefe o RRHH (con permiso de edición) o el propio colaborador (own = true).
     *
     * @return array<string, mixed>
     */
    public function progress(string $actionId, mixed $pct, ?string $notes, string $userId, bool $own, ?string $planId = null): array
    {
        $action = DB::table('development_plan_actions')->where('id', $actionId)->first();
        if ($action === null || ($planId !== null && (string) $action->development_plan_id !== $planId)) {
            throw CareersAccess::notFound();
        }
        $plan = $own ? $this->find((string) $action->development_plan_id) : $this->reachable((string) $action->development_plan_id, $userId, 'careers.development_plans.update');
        if ($own && ! in_array((string) $plan->employment_id, $this->access->ownEmployments($userId), true)) {
            throw CareersAccess::notFound();
        }
        if ($plan->status !== 'active' || in_array($action->status, ['done', 'dropped'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('careers.plans.progress_closed'));
        }
        if (! is_int($pct) || $pct < 0 || $pct > 100) {
            throw CareersAccess::invalid('progress_pct', (string) trans('careers.plans.progress_invalid'));
        }
        $status = $pct >= 100 ? 'done' : ($pct > 0 ? 'in_progress' : 'pending');
        DB::transaction(function () use ($action, $pct, $status, $notes): void {
            DB::table('development_plan_actions')->where('id', $action->id)->update(['progress_pct' => $pct, 'status' => $status,
                'completed_at' => $status === 'done' ? now() : null, 'follow_up_notes' => $this->text($notes) ?? $action->follow_up_notes]);
            $this->recalc((string) $action->development_plan_id);
            $this->audit->record('development_plan.action_progress', 'development_plan_action', (string) $action->id, (array) $action, (array) DB::table('development_plan_actions')->where('id', $action->id)->first());
        });

        return $this->present($this->find((string) $action->development_plan_id), $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function drop(string $planId, string $actionId, ?string $reason, string $userId): array
    {
        $plan = $this->reachable($planId, $userId, 'careers.development_plans.update');
        $this->machine->getNextState((string) $plan->status, M::ADD_ACTION);
        $action = $this->action($planId, $actionId);
        if (in_array($action->status, ['done', 'dropped'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('careers.plans.action_closed'));
        }
        $reason = $this->text($reason);
        if ($reason === null) {
            throw CareersAccess::invalid('reason', (string) trans('careers.reason_required'));
        }
        DB::transaction(function () use ($action, $reason): void {
            DB::table('development_plan_actions')->where('id', $action->id)->update(['status' => 'dropped', 'dropped_reason' => $reason]);
            $this->recalc((string) $action->development_plan_id);
            $this->audit->record('development_plan.action_dropped', 'development_plan_action', (string) $action->id, (array) $action, ['status' => 'dropped'], $reason);
        });

        return $this->present($this->find($planId), $userId);
    }

    /**
     * Brechas frente al perfil de un puesto: por competencia, el nivel requerido y el vigente (CMP-4). Sin nivel
     * registrado la competencia figura «sin evaluar» (no cero).
     *
     * @return array<string, array{competency_id: string, competency_name: string, required_level: int, current_level: ?string, gap: ?string, status: string, scale_max: ?int}>
     */
    public function gapsFor(string $employmentId, ?string $jobProfileId = null): array
    {
        $profile = $jobProfileId ?? $this->access->currentJobProfile($employmentId);
        if ($profile === null) {
            return [];
        }
        $current = $this->levels->current($employmentId);
        $rows = DB::table('job_profile_competencies as r')->join('competencies as c', 'c.id', '=', 'r.competency_id')->whereNull('c.deleted_at')
            ->where('r.job_profile_id', $profile)->orderBy('c.name')->get(['r.competency_id', 'r.required_level', 'c.name']);
        $out = [];
        foreach ($rows as $r) {
            $level = $current[(string) $r->competency_id]['level'] ?? null;
            $gap = $level === null ? null : BigDecimal::of((string) $r->required_level)->minus(BigDecimal::of((string) $level));
            $out[(string) $r->competency_id] = [
                'competency_id' => (string) $r->competency_id, 'competency_name' => (string) $r->name, 'required_level' => (int) $r->required_level,
                'current_level' => $level === null ? null : NineBox::decimal((string) $level),
                'gap' => $gap === null ? null : NineBox::decimal($gap->isPositive() ? (string) $gap : '0'),
                'status' => $gap === null ? 'not_assessed' : ($gap->isPositive() ? 'below' : 'meets'),
                'scale_max' => $current[(string) $r->competency_id]['scale_max'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function gaps(string $employmentId, string $userId): array
    {
        if (! $this->access->reaches($userId, self::VIEW, $employmentId, true)) {
            throw CareersAccess::notFound();
        }

        return array_values($this->gapsFor($employmentId));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function insertAction(string $planId, string $employmentId, array $data): string
    {
        $enrollment = null;
        if (($data['action_kind'] ?? null) === 'course' && ($data['course_id'] ?? null) !== null) {
            // RN-CAR-04 · La acción de curso crea la inscripción; su avance se lee de ella.
            $enrollment = DB::table('enrollments')->where('employment_id', $employmentId)->where('course_id', $data['course_id'])
                ->whereNotIn('status', ['completed', 'cancelled', 'failed'])->value('id');
            $enrollment ??= DB::table('enrollments')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'course_id' => $data['course_id'],
                'employment_id' => $employmentId, 'source' => 'development_plan', 'status' => 'not_started', 'due_on' => $data['due_on'] ?? null]);
        }
        $id = (string) DB::table('development_plan_actions')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'development_plan_id' => $planId,
            'enrollment_id' => $enrollment] + $data);
        $this->outbox->record(DomainEventTypes::DEVELOPMENT_PLAN_ACTION_ADDED, 'development_plan', $planId,
            ['development_plan_id' => $planId, 'action_id' => $id, 'action_kind' => (string) $data['action_kind'], 'enrollment_id' => $enrollment === null ? null : (string) $enrollment]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function actionInput(array $input, string $employmentId, ?\stdClass $existing): array
    {
        $kind = (string) ($input['action_kind'] ?? '');
        if (! in_array($kind, self::KINDS, true)) {
            throw CareersAccess::invalid('action_kind', (string) trans('careers.plans.kind_invalid'));
        }
        $description = trim((string) ($input['description'] ?? ''));
        if ($description === '') {
            throw CareersAccess::invalid('description', (string) trans('careers.plans.description_required'));
        }
        $competency = $this->optionalId($input, 'competency_id', 'competencies');
        $skill = $this->optionalId($input, 'skill_id', 'skills');
        $course = $this->optionalId($input, 'course_id', 'courses');
        if ($kind === 'course' && $course === null && $existing === null) {
            throw CareersAccess::invalid('course_id', (string) trans('careers.plans.course_required'));
        }
        $mentor = $this->optionalEmployment($input, 'mentor_employment_id');
        $owner = $this->optionalEmployment($input, 'owner_employment_id') ?? $employmentId;
        [$starts, $due] = $this->dates($input['starts_on'] ?? null, $input['due_on'] ?? null);
        $levels = [];
        foreach (['current_level', 'target_level'] as $f) {
            $v = $input[$f] ?? null;
            if ($v !== null && (! is_int($v) || $v < 0 || $v > 10)) {
                throw CareersAccess::invalid($f, (string) trans('careers.plans.level_invalid'));
            }
            $levels[$f] = $v;
        }
        if ($levels['current_level'] !== null && $levels['target_level'] !== null && $levels['target_level'] < $levels['current_level']) {
            throw CareersAccess::invalid('target_level', (string) trans('careers.plans.level_invalid'));
        }
        $source = (string) ($input['source'] ?? 'manual');
        if (! in_array($source, ['gap', 'suggested', 'manual'], true)) {
            $source = 'manual';
        }

        return ['action_kind' => $kind, 'description' => $description, 'competency_id' => $competency, 'skill_id' => $skill, 'course_id' => $course,
            'mentor_employment_id' => $mentor, 'owner_employment_id' => $owner, 'starts_on' => $starts, 'due_on' => $due,
            'current_level' => $levels['current_level'], 'target_level' => $levels['target_level'], 'source' => $source];
    }

    private function recalc(string $planId): void
    {
        $rows = DB::table('development_plan_actions as a')->leftJoin('enrollments as e', 'e.id', '=', 'a.enrollment_id')
            ->where('a.development_plan_id', $planId)->where('a.status', '!=', 'dropped')->get(['a.progress_pct', 'e.progress_pct as course_pct']);
        $sum = 0;
        foreach ($rows as $r) {
            $sum += max((int) $r->progress_pct, (int) ($r->course_pct ?? 0));
        }
        DB::table('development_plans')->where('id', $planId)->update(['progress_pct' => $rows->isEmpty() ? 0 : intdiv($sum, $rows->count())]);
    }

    private function reachable(string $id, string $userId, string $permission, bool $includeOwn = false): \stdClass
    {
        $plan = $this->find($id);
        if (! $this->access->reaches($userId, $permission, (string) $plan->employment_id, $includeOwn)
            && ! ($includeOwn && in_array((string) $plan->employment_id, $this->access->ownEmployments($userId), true))) {
            throw CareersAccess::notFound();
        }

        return $plan;
    }

    private function find(string $id): \stdClass
    {
        $plan = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('development_plans')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($plan === null) {
            throw CareersAccess::notFound();
        }

        return $plan;
    }

    private function action(string $planId, string $actionId): \stdClass
    {
        $a = preg_match('/^[0-9a-f-]{36}$/i', $actionId) === 1 ? DB::table('development_plan_actions')->where('id', $actionId)->where('development_plan_id', $planId)->first() : null;
        if ($a === null) {
            throw CareersAccess::notFound();
        }

        return $a;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function optionalId(array $input, string $field, string $table): ?string
    {
        $v = $input[$field] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_string($v) || preg_match('/^[0-9a-f-]{36}$/i', $v) !== 1 || ! DB::table($table)->where('id', $v)->exists()) {
            throw CareersAccess::invalid($field, (string) trans('careers.reference_invalid'));
        }

        return $v;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function optionalEmployment(array $input, string $field): ?string
    {
        $v = $input[$field] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_string($v) || preg_match('/^[0-9a-f-]{36}$/i', $v) !== 1 || ! DB::table('employments')->where('id', $v)->whereNull('deleted_at')->exists()) {
            throw CareersAccess::invalid($field, (string) trans('careers.reference_invalid'));
        }

        return $v;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function dates(mixed $starts, mixed $due): array
    {
        foreach (['starts_on' => $starts, 'due_on' => $due] as $f => $v) {
            if ($v !== null && $v !== '' && (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($v, 0, 10)) !== 1)) {
                throw CareersAccess::invalid($f, (string) trans('careers.date_invalid'));
            }
        }
        $s = is_string($starts) && $starts !== '' ? substr($starts, 0, 10) : null;
        $d = is_string($due) && $due !== '' ? substr($due, 0, 10) : null;
        if ($s !== null && $d !== null && $d < $s) {
            throw CareersAccess::invalid('due_on', (string) trans('careers.date_order'));
        }

        return [$s, $d];
    }

    private function text(mixed $v): ?string
    {
        $t = is_string($v) ? trim($v) : '';

        return $t === '' ? null : $t;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $p, string $userId): array
    {
        $actions = DB::table('development_plan_actions as a')->leftJoin('competencies as c', 'c.id', '=', 'a.competency_id')
            ->leftJoin('enrollments as e', 'e.id', '=', 'a.enrollment_id')->leftJoin('courses as k', 'k.id', '=', 'a.course_id')
            ->where('a.development_plan_id', $p->id)->orderBy('a.sort_order')->orderBy('a.created_at')
            ->get(['a.*', 'c.name as competency_name', 'e.status as enrollment_status', 'e.progress_pct as enrollment_progress', 'k.title as course_title']);
        $own = in_array((string) $p->employment_id, $this->access->ownEmployments($userId), true);
        $allowed = [];
        if ($p->status === 'draft' && $own && $p->employee_agreed_at === null) {
            $allowed[] = 'agree';
        }
        if (! $own || $this->access->organizationWide($userId, 'careers.development_plans.update')) {
            foreach ($this->machine->allowedActions((string) $p->status) as $a) {
                if (in_array($a, [M::ACTIVATE, M::COMPLETE, M::CANCEL], true)) {
                    $allowed[] = $a;
                }
            }
        }
        $target = $p->target_job_profile_id === null ? null : DB::table('job_profiles')->where('id', $p->target_job_profile_id)->value('name');
        $unit = $this->access->currentUnit((string) $p->employment_id);

        return [
            'id' => (string) $p->id, 'employment_id' => (string) $p->employment_id, 'employee_name' => $this->access->personName((string) $p->employment_id),
            'org_unit_name' => $unit === null ? null : DB::table('org_units')->where('id', $unit)->value('name'),
            'title' => (string) $p->title, 'origin' => (string) $p->origin, 'performance_cycle_id' => $p->performance_cycle_id,
            'target_job_profile_id' => $p->target_job_profile_id, 'target_job_profile_name' => $target,
            'starts_on' => $p->starts_on, 'due_on' => $p->due_on, 'status' => (string) $p->status, 'progress_pct' => (int) $p->progress_pct,
            'employee_agreed_at' => self::ts($p->employee_agreed_at), 'employee_agreement_comment' => $p->employee_agreement_comment,
            'activated_at' => self::ts($p->activated_at), 'completed_at' => self::ts($p->completed_at), 'closing_notes' => $p->closing_notes,
            'cancelled_at' => self::ts($p->cancelled_at), 'cancel_reason' => $p->cancel_reason,
            'actions' => $actions->map(fn (\stdClass $a): array => [
                'id' => (string) $a->id, 'action_kind' => (string) $a->action_kind, 'description' => (string) $a->description, 'source' => (string) $a->source,
                'competency_id' => $a->competency_id, 'competency_name' => $a->competency_name, 'skill_id' => $a->skill_id,
                'current_level' => $a->current_level === null ? null : (int) $a->current_level, 'target_level' => $a->target_level === null ? null : (int) $a->target_level,
                'course_id' => $a->course_id, 'course_title' => $a->course_title, 'enrollment_id' => $a->enrollment_id, 'enrollment_status' => $a->enrollment_status,
                'mentor_employment_id' => $a->mentor_employment_id, 'mentor_name' => $this->access->personName($a->mentor_employment_id),
                'owner_employment_id' => $a->owner_employment_id, 'owner_name' => $this->access->personName($a->owner_employment_id),
                'starts_on' => $a->starts_on, 'due_on' => $a->due_on, 'status' => (string) $a->status,
                'progress_pct' => max((int) $a->progress_pct, (int) ($a->enrollment_progress ?? 0)), 'follow_up_notes' => $a->follow_up_notes,
                'completed_at' => self::ts($a->completed_at), 'dropped_reason' => $a->dropped_reason,
            ])->all(),
            'allowed_actions' => $allowed,
            'created_at' => self::ts($p->created_at), 'updated_at' => self::ts($p->updated_at),
        ];
    }

    public static function ts(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
