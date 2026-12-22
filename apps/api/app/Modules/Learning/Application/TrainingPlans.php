<?php

namespace App\Modules\Learning\Application;

use App\Modules\Learning\Domain\TrainingPlanStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Talent\CompetencyLevels;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LMS-7 · LMS-8 · Plan anual de capacitación y su ejecución.
 *
 * - El plan reparte presupuesto por unidad y por curso en partidas (participantes, horas, costo, proveedor, mes).
 *   Aprobarlo exige partidas y que el costo planificado no supere el presupuesto; las partidas aprobadas pasan a
 *   «programadas»: son las actividades a ejecutar.
 * - Lo ejecutado sale de las inscripciones completadas del año y de las sesiones presenciales o externas realizadas
 *   (con su lista de asistencia y sustento); el comparativo muestra la desviación por partida, curso y unidad.
 * - Las necesidades parten de los cursos obligatorios pendientes y de las brechas de competencias que un curso cubre.
 */
final class TrainingPlans
{
    public function __construct(
        private readonly TrainingPlanStateMachine $machine,
        private readonly Enrollments $enrollments,
        private readonly CompetencyLevels $competencies,
        private readonly LearningAccess $access,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): string
    {
        $this->assertEntity($input['legal_entity_id'] ?? null);
        $id = (string) DB::table('training_plans')->insertGetId($this->planColumns($input) + ['tenant_id' => TenancyScope::requireTenant(), 'status' => 'draft']);
        $this->audit->record('learning.training_plan.created', 'training_plan', $id, null, $this->view($id));

        return $id;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(string $id, array $input): void
    {
        $this->draft($id);
        $this->assertEntity($input['legal_entity_id'] ?? null);
        $before = $this->view($id);
        DB::table('training_plans')->where('id', $id)->update($this->planColumns($input) + ['updated_at' => now()]);
        $this->audit->record('learning.training_plan.updated', 'training_plan', $id, $before, $this->view($id));
    }

    public function approve(string $id, string $userId): void
    {
        $plan = $this->row($id);
        $to = $this->machine->getNextState((string) $plan->status, TrainingPlanStateMachine::APPROVE);
        $items = DB::table('training_plan_items')->where('training_plan_id', $id)->where('status', '!=', 'cancelled')->get();
        if ($items->isEmpty()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.plans.no_items'));
        }
        if ($plan->budget_amount !== null) {
            $planned = $items->reduce(fn (BigDecimal $s, $i): BigDecimal => $s->plus(BigDecimal::of((string) ($i->planned_cost ?? '0'))), BigDecimal::zero());
            if ($planned->isGreaterThan(BigDecimal::of((string) $plan->budget_amount))) {
                throw new AyniException('over_budget', 422, (string) trans('learning.plans.over_budget', ['planned' => (string) $planned, 'budget' => (string) $plan->budget_amount]));
            }
        }
        DB::transaction(function () use ($id, $to, $userId, $plan): void {
            DB::table('training_plans')->where('id', $id)->update(['status' => $to, 'approved_by_user_id' => $userId, 'approved_at' => now(), 'updated_at' => now()]);
            DB::table('training_plan_items')->where('training_plan_id', $id)->where('status', 'planned')->update(['status' => 'scheduled', 'updated_at' => now()]);
            $this->outbox->record(DomainEventTypes::TRAINING_PLAN_UPDATED, 'training_plan', $id, ['training_plan_id' => $id, 'status' => $to]);
            $this->audit->record('learning.training_plan.approve', 'training_plan', $id, ['status' => $plan->status], ['status' => $to]);
        });
    }

    public function close(string $id): void
    {
        $plan = $this->row($id);
        $to = $this->machine->getNextState((string) $plan->status, TrainingPlanStateMachine::CLOSE);
        DB::transaction(function () use ($id, $to, $plan): void {
            DB::table('training_plans')->where('id', $id)->update(['status' => $to, 'closed_at' => now(), 'updated_at' => now()]);
            $this->outbox->record(DomainEventTypes::TRAINING_PLAN_UPDATED, 'training_plan', $id, ['training_plan_id' => $id, 'status' => $to]);
            $this->audit->record('learning.training_plan.close', 'training_plan', $id, ['status' => $plan->status], ['status' => $to]);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function addItem(string $planId, array $input): string
    {
        $plan = $this->draft($planId);
        $this->assertItem($input);
        $id = (string) DB::table('training_plan_items')->insertGetId($this->itemColumns($input, $plan) + [
            'tenant_id' => TenancyScope::requireTenant(), 'training_plan_id' => $planId, 'status' => 'planned',
        ]);
        $this->audit->record('learning.training_plan_item.created', 'training_plan_item', $id, null, $this->itemView($id));

        return $id;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateItem(string $planId, string $itemId, array $input): void
    {
        $plan = $this->draft($planId);
        $item = $this->item($planId, $itemId);
        if ($item->status === 'cancelled') {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.plans.item_cancelled'));
        }
        $this->assertItem($input);
        $before = $this->itemView($itemId);
        DB::table('training_plan_items')->where('id', $itemId)->update($this->itemColumns($input, $plan) + ['updated_at' => now()]);
        $this->audit->record('learning.training_plan_item.updated', 'training_plan_item', $itemId, $before, $this->itemView($itemId));
    }

    public function cancelItem(string $planId, string $itemId, ?string $reason): void
    {
        $plan = $this->row($planId);
        $item = $this->item($planId, $itemId);
        if ($plan->status === 'closed' || in_array($item->status, ['executed', 'cancelled'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.plans.item_not_cancellable'));
        }
        DB::table('training_plan_items')->where('id', $itemId)->update(['status' => 'cancelled', 'result_notes' => $reason ?? $item->result_notes, 'updated_at' => now()]);
        $this->audit->record('learning.training_plan_item.cancelled', 'training_plan_item', $itemId, ['status' => $item->status], ['status' => 'cancelled'], $reason);
    }

    /**
     * LMS-7 · Necesidades del plan: cursos obligatorios con personas pendientes y cursos que cubren brechas de
     * competencias (nivel vigente bajo el que acredita el curso).
     *
     * @return array<string, mixed>
     */
    public function suggestions(string $planId): array
    {
        $plan = $this->row($planId);
        $population = DB::table('employments')->whereIn('status', ['active', 'suspended'])->whereNull('deleted_at')
            ->when($plan->legal_entity_id !== null, fn ($q) => $q->where('legal_entity_id', $plan->legal_entity_id))->pluck('id')->map(fn ($v): string => (string) $v)->all();
        $today = LocalDate::string();
        $mandatory = [];
        foreach (DB::table('courses')->where('status', 'published')->whereNull('deleted_at')->where(fn ($q) => $q->where('is_mandatory', true)->orWhere('compliance_tag', '!=', 'none'))->orderBy('title')->get() as $c) {
            $done = DB::table('enrollments')->where('course_id', $c->id)->where('status', 'completed')->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', $today))
                ->whereIn('employment_id', $population)->distinct()->count('employment_id');
            $pending = count($population) - $done;
            if ($pending > 0) {
                $mandatory[] = ['course_id' => (string) $c->id, 'course_title' => (string) $c->title, 'compliance_tag' => (string) $c->compliance_tag, 'pending_people' => $pending,
                    'suggested_hours' => $c->duration_minutes === null ? null : (string) BigDecimal::of((string) $c->duration_minutes)->multipliedBy($pending)->dividedBy(60, 2, RoundingMode::HALF_UP)];
            }
        }
        $gaps = [];
        $competencyCourses = DB::table('courses')->where('status', 'published')->whereNull('deleted_at')->whereNotNull('competency_id')->get();
        if ($competencyCourses->isNotEmpty()) {
            $levels = [];
            foreach (array_slice($population, 0, 1000) as $employment) {
                $levels[$employment] = $this->competencies->current($employment);
            }
            foreach ($competencyCourses as $c) {
                $below = 0;
                foreach ($levels as $current) {
                    $level = $current[(string) $c->competency_id]['level'] ?? null;
                    if ($level === null || (int) $level < (int) $c->competency_level) {
                        $below++;
                    }
                }
                if ($below > 0) {
                    $gaps[] = ['course_id' => (string) $c->id, 'course_title' => (string) $c->title, 'competency_id' => (string) $c->competency_id,
                        'competency_name' => DB::table('competencies')->where('id', $c->competency_id)->value('name'), 'target_level' => (int) $c->competency_level, 'people_below' => $below];
                }
            }
        }

        return ['training_plan_id' => $planId, 'population' => count($population), 'mandatory' => $mandatory, 'competency_gaps' => $gaps];
    }

    /**
     * LMS-8 · Planificado frente a ejecutado por partida, por curso y por unidad, con la desviación.
     *
     * @return array<string, mixed>
     */
    public function comparison(string $planId): array
    {
        $plan = $this->row($planId);
        $from = $plan->fiscal_year.'-01-01';
        $to = $plan->fiscal_year.'-12-31';
        $rows = [];
        foreach (DB::table('training_plan_items')->where('training_plan_id', $planId)->where('status', '!=', 'cancelled')->orderBy('planned_month')->orderBy('created_at')->get() as $item) {
            $exec = $this->executed($item, $from, $to);
            $rows[] = [
                'item_id' => (string) $item->id, 'title' => (string) ($item->title ?? ''), 'course_id' => $item->course_id,
                'course_title' => $item->course_id === null ? null : DB::table('courses')->where('id', $item->course_id)->value('title'),
                'org_unit_id' => $item->org_unit_id, 'org_unit_name' => $item->org_unit_id === null ? null : DB::table('org_units')->where('id', $item->org_unit_id)->value('name'),
                'status' => (string) $item->status,
                'planned' => ['participants' => (int) ($item->planned_participants ?? 0), 'hours' => $this->dec($item->planned_hours), 'cost' => $this->dec($item->planned_cost)],
                'executed' => $exec,
            ];
        }
        $group = function (string $key, string $nameKey) use ($rows): array {
            $out = [];
            foreach ($rows as $r) {
                $k = (string) ($r[$key] ?? '');
                $out[$k] ??= ['key' => $r[$key], 'name' => $r[$nameKey], 'planned' => ['participants' => 0, 'hours' => '0.00', 'cost' => '0.00'], 'executed' => ['participants' => 0, 'hours' => '0.00', 'cost' => '0.00']];
                foreach (['planned', 'executed'] as $side) {
                    $out[$k][$side]['participants'] += $r[$side]['participants'];
                    $out[$k][$side]['hours'] = (string) BigDecimal::of($out[$k][$side]['hours'])->plus(BigDecimal::of($r[$side]['hours']))->toScale(2);
                    $out[$k][$side]['cost'] = (string) BigDecimal::of($out[$k][$side]['cost'])->plus(BigDecimal::of($r[$side]['cost']))->toScale(2);
                }
            }

            return array_values(array_map(fn (array $g): array => $g + ['deviation' => $this->deviation($g['planned'], $g['executed'])], $out));
        };
        $items = array_map(fn (array $r): array => $r + ['deviation' => $this->deviation($r['planned'], $r['executed'])], $rows);
        $total = ['participants' => 0, 'hours' => '0.00', 'cost' => '0.00'];
        $totalExec = $total;
        foreach ($rows as $r) {
            $total['participants'] += $r['planned']['participants'];
            $totalExec['participants'] += $r['executed']['participants'];
            foreach (['hours', 'cost'] as $f) {
                $total[$f] = (string) BigDecimal::of($total[$f])->plus(BigDecimal::of($r['planned'][$f]))->toScale(2);
                $totalExec[$f] = (string) BigDecimal::of($totalExec[$f])->plus(BigDecimal::of($r['executed'][$f]))->toScale(2);
            }
        }

        return [
            'training_plan_id' => $planId, 'fiscal_year' => (int) $plan->fiscal_year, 'currency' => (string) ($plan->currency ?? 'PEN'),
            'budget' => $plan->budget_amount === null ? null : $this->dec($plan->budget_amount),
            'totals' => ['planned' => $total, 'executed' => $totalExec, 'deviation' => $this->deviation($total, $totalExec)],
            'items' => $items, 'by_course' => $group('course_id', 'course_title'), 'by_org_unit' => $group('org_unit_id', 'org_unit_name'),
        ];
    }

    /**
     * LMS-8 · Sesión presencial, en vivo o externa (también la de un proveedor), opcionalmente ligada a una partida.
     *
     * @param  array<string, mixed>  $input
     */
    public function createSession(array $input): string
    {
        $course = DB::table('courses')->where('id', $input['course_id'])->whereNull('deleted_at')->first();
        if ($course === null) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.sessions.course_unknown'));
        }
        if ($input['ends_at'] <= $input['starts_at']) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.sessions.invalid_dates'));
        }
        if (isset($input['training_plan_item_id']) && ! DB::table('training_plan_items')->where('id', $input['training_plan_item_id'])->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.sessions.item_unknown'));
        }
        $cost = $input['cost'] ?? null;
        $id = (string) DB::table('training_sessions')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'course_id' => $input['course_id'], 'training_plan_item_id' => $input['training_plan_item_id'] ?? null,
            'title' => $input['title'] ?? $course->title, 'starts_at' => $input['starts_at'], 'ends_at' => $input['ends_at'], 'site_id' => $input['site_id'] ?? null,
            'org_unit_id' => $input['org_unit_id'] ?? null, 'location_text' => $input['location_text'] ?? null, 'meeting_url' => $input['meeting_url'] ?? null,
            'instructor_name' => $input['instructor_name'] ?? null, 'training_provider_id' => $input['training_provider_id'] ?? null, 'capacity' => $input['capacity'] ?? null,
            'cost' => is_array($cost) ? (string) $cost['amount'] : null, 'currency' => is_array($cost) ? (string) ($cost['currency'] ?? 'PEN') : null,
            'evidence_file_id' => $input['evidence_file_id'] ?? null, 'status' => 'scheduled',
        ]);
        $this->audit->record('learning.training_session.created', 'training_session', $id, null, $this->sessionView($id));

        return $id;
    }

    /**
     * LMS-8 · Lista de asistencia y sustento (archivo).
     *
     * @param  list<array{employment_id: string, attended: bool, hours?: string|int|float|null}>  $attendees
     */
    public function attendance(string $sessionId, array $attendees, ?string $evidenceFileId): void
    {
        $s = $this->session($sessionId);
        if ($s->status !== 'scheduled') {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.sessions.not_scheduled'));
        }
        if ($evidenceFileId !== null && ! DB::table('stored_files')->where('id', $evidenceFileId)->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.lessons.file_unknown'));
        }
        $default = (string) BigDecimal::of(CarbonImmutable::parse($s->starts_at)->diffInMinutes(CarbonImmutable::parse($s->ends_at)))->dividedBy(60, 2, RoundingMode::HALF_UP);
        $before = $this->sessionView($sessionId);
        DB::transaction(function () use ($s, $attendees, $evidenceFileId, $default): void {
            foreach ($attendees as $a) {
                if (! DB::table('employments')->where('id', $a['employment_id'])->whereNull('deleted_at')->exists()) {
                    throw new AyniException('validation_failed', 422, (string) trans('learning.enrollments.employment_unknown'));
                }
                DB::table('training_session_attendees')->updateOrInsert(
                    ['training_session_id' => $s->id, 'employment_id' => $a['employment_id']],
                    ['tenant_id' => TenancyScope::requireTenant(), 'attended' => (bool) $a['attended'], 'hours' => $a['attended'] ? (string) ($a['hours'] ?? $default) : '0', 'updated_at' => now()],
                );
            }
            if ($evidenceFileId !== null) {
                DB::table('training_sessions')->where('id', $s->id)->update(['evidence_file_id' => $evidenceFileId, 'updated_at' => now()]);
            }
        });
        $this->audit->record('learning.training_session.attendance', 'training_session', $sessionId, $before, $this->sessionView($sessionId));
    }

    public function setEvidence(string $sessionId, string $fileId): void
    {
        $before = $this->sessionView($sessionId);
        DB::table('training_sessions')->where('id', $sessionId)->update(['evidence_file_id' => $fileId, 'updated_at' => now()]);
        $this->audit->record('learning.training_session.evidence', 'training_session', $sessionId, $before, $this->sessionView($sessionId));
    }

    /**
     * LMS-8 · Sesión realizada: exige asistentes y sustento; completa la inscripción de quienes asistieron (con su
     * certificado), marca la partida como ejecutada y pone el plan en ejecución.
     */
    public function hold(string $sessionId, ?string $userId): void
    {
        $s = $this->session($sessionId);
        if ($s->status !== 'scheduled') {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.sessions.not_scheduled'));
        }
        $attended = DB::table('training_session_attendees')->where('training_session_id', $sessionId)->where('attended', true)->get();
        if ($attended->isEmpty()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.sessions.no_attendees'));
        }
        if ($s->evidence_file_id === null) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.sessions.no_evidence'));
        }
        DB::transaction(function () use ($s, $attended, $userId): void {
            DB::table('training_sessions')->where('id', $s->id)->update(['status' => 'held', 'updated_at' => now()]);
            foreach ($attended as $a) {
                $open = DB::table('enrollments')->where('course_id', $s->course_id)->where('employment_id', $a->employment_id)->whereIn('status', ['not_started', 'in_progress', 'overdue'])->value('id');
                $id = $open !== null ? (string) $open : $this->enrollments->enroll((string) $s->course_id, (string) $a->employment_id, null, false, 'assigned', $userId, null, (string) $s->id);
                if ($id !== null) {
                    DB::table('enrollments')->where('id', $id)->update(['training_session_id' => $s->id]);
                    $this->enrollments->complete($id, $userId, (string) $a->hours);
                }
            }
            if ($s->training_plan_item_id !== null) {
                $item = DB::table('training_plan_items')->where('id', $s->training_plan_item_id)->first();
                if ($item !== null && $item->status !== 'cancelled') {
                    DB::table('training_plan_items')->where('id', $item->id)->update(['status' => 'executed', 'updated_at' => now()]);
                    $plan = DB::table('training_plans')->where('id', $item->training_plan_id)->first();
                    if ($plan !== null && $this->machine->can((string) $plan->status, TrainingPlanStateMachine::START)) {
                        DB::table('training_plans')->where('id', $plan->id)->update(['status' => 'in_progress', 'updated_at' => now()]);
                        $this->outbox->record(DomainEventTypes::TRAINING_PLAN_UPDATED, 'training_plan', (string) $plan->id, ['training_plan_id' => (string) $plan->id, 'status' => 'in_progress']);
                    }
                }
            }
        });
        $this->audit->record('learning.training_session.held', 'training_session', $sessionId, ['status' => 'scheduled'], ['status' => 'held', 'attended' => $attended->count()]);
    }

    public function cancelSession(string $sessionId, ?string $reason): void
    {
        $s = $this->session($sessionId);
        if ($s->status !== 'scheduled') {
            throw new AyniException('invalid_transition', 409, (string) trans('learning.sessions.not_scheduled'));
        }
        DB::table('training_sessions')->where('id', $sessionId)->update(['status' => 'cancelled', 'updated_at' => now()]);
        $this->audit->record('learning.training_session.cancelled', 'training_session', $sessionId, ['status' => 'scheduled'], ['status' => 'cancelled'], $reason);
    }

    /**
     * @return array<string, mixed>
     */
    public function view(string $id, bool $detail = false): array
    {
        $p = $this->row($id);
        $items = DB::table('training_plan_items')->where('training_plan_id', $id)->orderBy('planned_month')->orderBy('created_at')->get();
        $active = $items->where('status', '!=', 'cancelled');
        $planned = $active->reduce(fn (BigDecimal $s, $i): BigDecimal => $s->plus(BigDecimal::of((string) ($i->planned_cost ?? '0'))), BigDecimal::zero());
        $currency = (string) ($p->currency ?? 'PEN');
        $row = [
            'id' => (string) $p->id, 'name' => (string) $p->name, 'fiscal_year' => (int) $p->fiscal_year, 'legal_entity_id' => $p->legal_entity_id,
            'legal_entity_name' => $p->legal_entity_id === null ? null : DB::table('legal_entities')->where('id', $p->legal_entity_id)->value('legal_name'),
            'budget_amount' => $p->budget_amount === null ? null : ['amount' => $this->dec($p->budget_amount), 'currency' => $currency],
            'notes' => $p->notes, 'status' => (string) $p->status,
            'approved_at' => $p->approved_at === null ? null : CarbonImmutable::parse($p->approved_at)->toIso8601String(),
            'closed_at' => $p->closed_at === null ? null : CarbonImmutable::parse($p->closed_at)->toIso8601String(),
            'totals' => [
                'items' => $active->count(), 'planned_participants' => (int) $active->sum('planned_participants'),
                'planned_hours' => (string) $active->reduce(fn (BigDecimal $s, $i): BigDecimal => $s->plus(BigDecimal::of((string) ($i->planned_hours ?? '0'))), BigDecimal::zero())->toScale(2),
                'planned_cost' => ['amount' => (string) $planned->toScale(2), 'currency' => $currency],
                'available_budget' => $p->budget_amount === null ? null : ['amount' => (string) BigDecimal::of((string) $p->budget_amount)->minus($planned)->toScale(2), 'currency' => $currency],
                'by_org_unit' => $this->budgetBy($active, 'org_unit_id', 'org_units', 'name'),
                'by_course' => $this->budgetBy($active, 'course_id', 'courses', 'title'),
            ],
            'allowed_actions' => $this->machine->userActions((string) $p->status),
            'created_at' => CarbonImmutable::parse($p->created_at)->toIso8601String(), 'updated_at' => CarbonImmutable::parse($p->updated_at)->toIso8601String(),
        ];
        if ($detail) {
            $row['items'] = $items->map(fn ($i): array => $this->itemView((string) $i->id))->values()->all();
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public function itemView(string $id): array
    {
        $i = DB::table('training_plan_items')->where('id', $id)->first();
        abort_unless($i !== null, 404);
        $currency = (string) ($i->currency ?? DB::table('training_plans')->where('id', $i->training_plan_id)->value('currency') ?? 'PEN');

        return [
            'id' => (string) $i->id, 'training_plan_id' => (string) $i->training_plan_id, 'title' => (string) ($i->title ?? ''), 'course_id' => $i->course_id,
            'course_title' => $i->course_id === null ? null : DB::table('courses')->where('id', $i->course_id)->value('title'),
            'org_unit_id' => $i->org_unit_id, 'org_unit_name' => $i->org_unit_id === null ? null : DB::table('org_units')->where('id', $i->org_unit_id)->value('name'),
            'planned_participants' => $i->planned_participants === null ? null : (int) $i->planned_participants, 'planned_hours' => $i->planned_hours === null ? null : $this->dec($i->planned_hours),
            'planned_cost' => $i->planned_cost === null ? null : ['amount' => $this->dec($i->planned_cost), 'currency' => $currency],
            'training_provider_id' => $i->training_provider_id, 'planned_month' => $i->planned_month === null ? null : (int) $i->planned_month,
            'status' => (string) $i->status, 'result_notes' => $i->result_notes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function sessionView(string $id, bool $detail = false): array
    {
        $s = $this->session($id);
        $row = [
            'id' => (string) $s->id, 'course_id' => (string) $s->course_id, 'course_title' => DB::table('courses')->where('id', $s->course_id)->value('title'),
            'training_plan_item_id' => $s->training_plan_item_id, 'title' => $s->title,
            'starts_at' => CarbonImmutable::parse($s->starts_at)->toIso8601String(), 'ends_at' => CarbonImmutable::parse($s->ends_at)->toIso8601String(),
            'site_id' => $s->site_id, 'org_unit_id' => $s->org_unit_id, 'location_text' => $s->location_text, 'meeting_url' => $s->meeting_url,
            'instructor_name' => $s->instructor_name, 'training_provider_id' => $s->training_provider_id, 'capacity' => $s->capacity === null ? null : (int) $s->capacity,
            'cost' => $s->cost === null ? null : ['amount' => $this->dec($s->cost), 'currency' => (string) ($s->currency ?? 'PEN')],
            'evidence_file_id' => $s->evidence_file_id, 'status' => (string) $s->status,
            'attended_count' => DB::table('training_session_attendees')->where('training_session_id', $id)->where('attended', true)->count(),
            'allowed_actions' => $s->status === 'scheduled' ? ['attendance', 'hold', 'cancel'] : [],
            'created_at' => CarbonImmutable::parse($s->created_at)->toIso8601String(), 'updated_at' => CarbonImmutable::parse($s->updated_at)->toIso8601String(),
        ];
        if ($detail) {
            $row['attendees'] = DB::table('training_session_attendees')->where('training_session_id', $id)->get()->map(fn ($a): array => [
                'employment_id' => (string) $a->employment_id, 'person_name' => $this->access->personName((string) $a->employment_id),
                'attended' => (bool) $a->attended, 'hours' => $a->hours === null ? null : $this->dec($a->hours),
            ])->values()->all();
        }

        return $row;
    }

    public function row(string $id): \stdClass
    {
        abort_unless(Str::isUuid($id), 404);
        $p = DB::table('training_plans')->where('id', $id)->whereNull('deleted_at')->first();
        abort_unless($p !== null, 404);

        return $p;
    }

    public function session(string $id): \stdClass
    {
        abort_unless(Str::isUuid($id), 404);
        $s = DB::table('training_sessions')->where('id', $id)->whereNull('deleted_at')->first();
        abort_unless($s !== null, 404);

        return $s;
    }

    private function draft(string $id): \stdClass
    {
        $plan = $this->row($id);
        if ($plan->status !== 'draft') {
            throw new AyniException('plan_locked', 409, (string) trans('learning.plans.locked'));
        }

        return $plan;
    }

    private function item(string $planId, string $itemId): \stdClass
    {
        abort_unless(Str::isUuid($itemId), 404);
        $i = DB::table('training_plan_items')->where('id', $itemId)->where('training_plan_id', $planId)->first();
        abort_unless($i !== null, 404);

        return $i;
    }

    /**
     * @return array{participants: int, hours: string, cost: string}
     */
    private function executed(\stdClass $item, string $from, string $to): array
    {
        $participants = [];
        $hours = BigDecimal::zero();
        $cost = BigDecimal::zero();
        if ($item->course_id !== null) {
            $course = DB::table('courses')->where('id', $item->course_id)->first();
            $done = DB::table('enrollments')->where('course_id', $item->course_id)->where('status', 'completed')->whereNull('training_session_id')
                ->whereBetween('completed_at', [$from.' 00:00:00', $to.' 23:59:59'])->pluck('employment_id')->map(fn ($v): string => (string) $v)->all();
            foreach ($done as $employment) {
                if ($item->org_unit_id !== null && ! in_array($this->access->assignment($employment)['org_unit_id'], $this->enrollments->unitTree((string) $item->org_unit_id), true)) {
                    continue;
                }
                $participants[$employment] = true;
                $hours = $hours->plus(BigDecimal::of((string) ($course->duration_minutes ?? 0))->dividedBy(60, 2, RoundingMode::HALF_UP));
            }
        }
        $sessions = DB::table('training_sessions')->where('status', 'held')->whereNull('deleted_at')->whereBetween('starts_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->where(fn ($q) => $q->where('training_plan_item_id', $item->id)
                ->orWhere(fn ($w) => $w->whereNull('training_plan_item_id')->where('course_id', $item->course_id ?? '00000000-0000-0000-0000-000000000000')
                    ->when($item->org_unit_id !== null, fn ($x) => $x->where('org_unit_id', $item->org_unit_id))))
            ->get();
        foreach ($sessions as $s) {
            $cost = $cost->plus(BigDecimal::of((string) ($s->cost ?? '0')));
            foreach (DB::table('training_session_attendees')->where('training_session_id', $s->id)->where('attended', true)->get() as $a) {
                $participants[(string) $a->employment_id] = true;
                $hours = $hours->plus(BigDecimal::of((string) ($a->hours ?? '0')));
            }
        }

        return ['participants' => count($participants), 'hours' => (string) $hours->toScale(2), 'cost' => (string) $cost->toScale(2)];
    }

    /**
     * @param  array{participants: int, hours: string, cost: string}  $planned
     * @param  array{participants: int, hours: string, cost: string}  $executed
     * @return array<string, mixed>
     */
    private function deviation(array $planned, array $executed): array
    {
        $pct = function (string $p, string $e): ?string {
            $pd = BigDecimal::of($p);

            return $pd->isZero() ? null : (string) BigDecimal::of($e)->minus($pd)->multipliedBy(100)->dividedBy($pd, 2, RoundingMode::HALF_UP);
        };

        return [
            'participants' => $executed['participants'] - $planned['participants'],
            'participants_pct' => $pct((string) $planned['participants'], (string) $executed['participants']),
            'hours' => (string) BigDecimal::of($executed['hours'])->minus(BigDecimal::of($planned['hours']))->toScale(2), 'hours_pct' => $pct($planned['hours'], $executed['hours']),
            'cost' => (string) BigDecimal::of($executed['cost'])->minus(BigDecimal::of($planned['cost']))->toScale(2), 'cost_pct' => $pct($planned['cost'], $executed['cost']),
        ];
    }

    /**
     * @param  Collection<int, \stdClass>  $items
     * @return list<array<string, mixed>>
     */
    private function budgetBy(Collection $items, string $key, string $table, string $nameColumn): array
    {
        $out = [];
        foreach ($items as $i) {
            $k = (string) ($i->{$key} ?? '');
            $out[$k] ??= ['key' => $i->{$key}, 'name' => $i->{$key} === null ? null : DB::table($table)->where('id', $i->{$key})->value($nameColumn), 'planned_cost' => BigDecimal::zero(), 'planned_participants' => 0];
            $out[$k]['planned_cost'] = $out[$k]['planned_cost']->plus(BigDecimal::of((string) ($i->planned_cost ?? '0')));
            $out[$k]['planned_participants'] += (int) ($i->planned_participants ?? 0);
        }

        return array_values(array_map(fn (array $g): array => ['key' => $g['key'], 'name' => $g['name'], 'planned_cost' => (string) $g['planned_cost']->toScale(2), 'planned_participants' => $g['planned_participants']], $out));
    }

    private function dec(mixed $v): string
    {
        return (string) BigDecimal::of(is_scalar($v) ? (string) $v : '0')->toScale(2, RoundingMode::HALF_UP);
    }

    private function assertEntity(mixed $entity): void
    {
        if ($entity !== null && ! DB::table('legal_entities')->where('id', $entity)->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.plans.entity_unknown'));
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function assertItem(array $input): void
    {
        if (isset($input['course_id']) && ! DB::table('courses')->where('id', $input['course_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.sessions.course_unknown'));
        }
        if (isset($input['org_unit_id']) && ! DB::table('org_units')->where('id', $input['org_unit_id'])->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.plans.unit_unknown'));
        }
        if (isset($input['training_provider_id']) && ! DB::table('training_providers')->where('id', $input['training_provider_id'])->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.plans.provider_unknown'));
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function planColumns(array $input): array
    {
        $out = [];
        foreach (['name', 'fiscal_year', 'legal_entity_id', 'notes'] as $k) {
            if (array_key_exists($k, $input)) {
                $out[$k] = $input[$k];
            }
        }
        if (array_key_exists('budget_amount', $input)) {
            $b = $input['budget_amount'];
            $out['budget_amount'] = is_array($b) ? (string) $b['amount'] : null;
            $out['currency'] = is_array($b) ? (string) ($b['currency'] ?? 'PEN') : null;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function itemColumns(array $input, \stdClass $plan): array
    {
        $out = [];
        foreach (['title', 'course_id', 'org_unit_id', 'planned_participants', 'training_provider_id', 'planned_month', 'result_notes'] as $k) {
            if (array_key_exists($k, $input)) {
                $out[$k] = $input[$k];
            }
        }
        if (array_key_exists('planned_hours', $input)) {
            $out['planned_hours'] = $input['planned_hours'] === null ? null : (string) $input['planned_hours'];
        }
        if (array_key_exists('planned_cost', $input)) {
            $c = $input['planned_cost'];
            $out['planned_cost'] = is_array($c) ? (string) $c['amount'] : null;
            $out['currency'] = is_array($c) ? (string) ($c['currency'] ?? $plan->currency ?? 'PEN') : null;
        }
        if (! isset($out['title']) && isset($input['course_id']) && ! array_key_exists('title', $input)) {
            $out['title'] = DB::table('courses')->where('id', $input['course_id'])->value('title');
        }

        return $out;
    }
}
