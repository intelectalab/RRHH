<?php

namespace App\Modules\Careers\Application;

use App\Modules\Careers\Domain\NineBox;
use App\Modules\Careers\Domain\PotentialQuestionnaireStateMachine as Q;
use App\Modules\Careers\Domain\TalentReviewStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * CAR-6 · Matriz 9-box · CAR-7 · Sesión de revisión de talento.
 *
 *  - RN-CAR-01 · La matriz es insumo de análisis: ubicar a alguien no cambia nada de la persona (sueldo, puesto ni
 *    estado) ni dispara acciones; toda acción posterior requiere decisión y aprobación humana.
 *  - El desempeño se toma del resultado publicado de su última evaluación (o de la campaña de la sesión), ubicado en
 *    su escala con los cortes de la organización; sin evaluación queda «sin datos». El comité puede corregirlo solo
 *    con sustento. El potencial lo valora el jefe o el comité con un cuestionario configurable (criterios con peso) o,
 *    sin cuestionario, con un nivel y su criterio escrito.
 *  - RN-CAR-08 · Cada ubicación es una fila nueva con quién la valoró, con qué criterios y su sustento: el historial
 *    por sesión se conserva.
 *  - CAR-7 · La sesión la ven solo sus participantes autorizados (y quien la creó). Los acuerdos generan tareas con
 *    responsable y seguimiento. Al cerrarse guarda una foto de la 9-box, la sucesión y los planes de su unidad.
 */
final class TalentReviews
{
    public const VIEW = 'careers.talent_reviews.view';

    private M $machine;

    private Q $questionnaires;

    public function __construct(
        private readonly CareersAccess $access,
        private readonly Succession $succession,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {
        $this->machine = new M;
        $this->questionnaires = new Q;
    }

    // ── Cuestionarios de potencial ───────────────────────────────────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    public function questionnaires(bool $includeArchived): array
    {
        $q = DB::table('potential_questionnaires')->whereNull('deleted_at');
        if (! $includeArchived) {
            $q->where('status', 'active');
        }

        return $q->orderBy('name')->get()->map(fn (\stdClass $r): array => $this->presentQuestionnaire($r))->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createQuestionnaire(array $input, string $userId): array
    {
        $data = $this->questionnaireInput($input, null);

        return DB::transaction(function () use ($data, $userId): array {
            $id = (string) DB::table('potential_questionnaires')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'active', 'created_by_user_id' => $userId] + $data);
            $after = $this->presentQuestionnaire($this->questionnaire($id));
            $this->audit->record('potential_questionnaire.created', 'potential_questionnaire', $id, null, $after);

            return $after;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateQuestionnaire(string $id, array $input): array
    {
        $q = $this->questionnaire($id);
        $this->questionnaires->getNextState((string) $q->status, Q::UPDATE);
        if (DB::table('talent_assessments')->where('potential_questionnaire_id', $id)->exists()) {
            throw new AyniException('questionnaire_in_use', 409, (string) trans('careers.reviews.questionnaire_in_use'));
        }
        $data = $this->questionnaireInput($input, $q);
        DB::transaction(function () use ($q, $data): void {
            DB::table('potential_questionnaires')->where('id', $q->id)->update($data);
            $this->audit->record('potential_questionnaire.updated', 'potential_questionnaire', (string) $q->id, (array) $q, $data);
        });

        return $this->presentQuestionnaire($this->questionnaire($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function archiveQuestionnaire(string $id): array
    {
        $q = $this->questionnaire($id);
        $to = $this->questionnaires->getNextState((string) $q->status, Q::ARCHIVE);
        DB::transaction(function () use ($q, $to): void {
            DB::table('potential_questionnaires')->where('id', $q->id)->update(['status' => $to, 'archived_at' => now()]);
            $this->audit->record('potential_questionnaire.archived', 'potential_questionnaire', (string) $q->id, ['status' => $q->status], ['status' => $to]);
        });

        return $this->presentQuestionnaire($this->questionnaire($id));
    }

    // ── Sesiones ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, string>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function list(array $filters, string $userId): array
    {
        $q = DB::table('talent_reviews as r')->whereNull('r.deleted_at')
            ->where(fn ($w) => $w->where('r.created_by_user_id', $userId)
                ->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('talent_review_participants as p')->whereColumn('p.talent_review_id', 'r.id')->where('p.user_id', $userId)));
        if (isset($filters['status'])) {
            $q->where('r.status', $filters['status']);
        }
        if (isset($filters['q'])) {
            $q->where('r.name', 'ilike', '%'.$filters['q'].'%');
        }

        return $q->orderByDesc('r.created_at')->get(['r.*'])->map(fn (\stdClass $r): array => $this->present($r, false))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        return $this->present($this->authorized($id, $userId), true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId): array
    {
        $data = $this->reviewInput($input, true);
        $participants = $this->participantIds($input['participant_user_ids'] ?? [], $userId);

        return DB::transaction(function () use ($data, $participants, $userId): array {
            $id = (string) DB::table('talent_reviews')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'draft', 'created_by_user_id' => $userId] + $data);
            $this->writeParticipants($id, $participants, $userId);
            $after = $this->present($this->find($id), true);
            $this->audit->record('talent_review.created', 'talent_review', $id, null, ['name' => $data['name'], 'participants' => $participants]);

            return $after;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input, string $userId): array
    {
        $r = $this->authorized($id, $userId);
        $this->machine->getNextState((string) $r->status, M::UPDATE);
        $data = $this->reviewInput($input, false);
        $participants = array_key_exists('participant_user_ids', $input) ? $this->participantIds($input['participant_user_ids'], (string) ($r->created_by_user_id ?? $userId)) : null;
        DB::transaction(function () use ($r, $data, $participants, $userId): void {
            if ($data !== []) {
                DB::table('talent_reviews')->where('id', $r->id)->update($data);
            }
            if ($participants !== null) {
                $this->writeParticipants((string) $r->id, $participants, (string) ($r->created_by_user_id ?? $userId));
            }
            $this->audit->record('talent_review.updated', 'talent_review', (string) $r->id, ['name' => $r->name], $data + ['participants' => $participants]);
        });

        return $this->present($this->find($id), true);
    }

    /**
     * @return array<string, mixed>
     */
    public function start(string $id, string $userId): array
    {
        $r = $this->authorized($id, $userId);
        $to = $this->machine->getNextState((string) $r->status, M::START);
        DB::transaction(function () use ($r, $to): void {
            DB::table('talent_reviews')->where('id', $r->id)->update(['status' => $to, 'started_at' => now()]);
            $this->audit->record('talent_review.started', 'talent_review', (string) $r->id, ['status' => $r->status], ['status' => $to]);
        });

        return $this->present($this->find($id), true);
    }

    /**
     * Cierre: guarda la foto de la 9-box, la sucesión y los planes de desarrollo de la unidad tal como estaban.
     *
     * @return array<string, mixed>
     */
    public function close(string $id, string $userId, ?string $summary): array
    {
        $r = $this->authorized($id, $userId);
        $to = $this->machine->getNextState((string) $r->status, M::CLOSE);

        return DB::transaction(function () use ($r, $to, $userId, $summary): array {
            $snapshot = [
                'taken_at' => now()->toIso8601String(),
                'nine_box' => $this->nineBoxLive($r, null),
                'succession' => $this->succession->matrix($r->org_unit_id === null ? null : (string) $r->org_unit_id, $userId),
                'development_plans' => $this->plansOfUnit($r),
                'agreements' => $this->agreements((string) $r->id),
            ];
            DB::table('talent_reviews')->where('id', $r->id)->update(['status' => $to, 'closed_at' => now(), 'closed_by_user_id' => $userId,
                'summary' => is_string($summary) && trim($summary) !== '' ? trim($summary) : $r->summary, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
            $this->outbox->record(DomainEventTypes::TALENT_REVIEW_CLOSED, 'talent_review', (string) $r->id,
                ['talent_review_id' => (string) $r->id, 'agreements' => count($snapshot['agreements'])]);
            $this->audit->record('talent_review.closed', 'talent_review', (string) $r->id, ['status' => $r->status], ['status' => $to, 'agreements' => count($snapshot['agreements'])]);

            return $this->present($this->find((string) $r->id), true);
        });
    }

    // ── 9-box ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function place(string $id, array $input, string $userId): array
    {
        $r = $this->authorized($id, $userId);
        $this->machine->getNextState((string) $r->status, M::PLACE);
        $employment = $input['employment_id'] ?? null;
        if (! is_string($employment) || preg_match('/^[0-9a-f-]{36}$/i', $employment) !== 1
            || ! DB::table('employments')->where('id', $employment)->whereNull('deleted_at')->whereIn('status', ['active', 'suspended', 'terminating'])->exists()) {
            throw CareersAccess::invalid('employment_id', (string) trans('careers.reviews.employment_invalid'));
        }
        $unit = $this->access->currentUnit($employment);
        if ($r->org_unit_id !== null && ($unit === null || ! in_array($unit, $this->access->unitTree((string) $r->org_unit_id), true))) {
            throw CareersAccess::invalid('employment_id', (string) trans('careers.reviews.outside_unit'));
        }
        // Desempeño: el resultado publicado (o la corrección del comité, con sustento).
        $proposed = $this->proposedPerformance($employment, $r->performance_cycle_id === null ? null : (string) $r->performance_cycle_id);
        $override = $input['performance_override'] ?? null;
        $overrideReason = is_string($input['override_reason'] ?? null) && trim($input['override_reason']) !== '' ? trim($input['override_reason']) : null;
        if ($override !== null) {
            if (! is_int($override) || $override < 1 || $override > 3) {
                throw CareersAccess::invalid('performance_override', (string) trans('careers.reviews.score_invalid'));
            }
            if ($overrideReason === null) {
                throw CareersAccess::invalid('override_reason', (string) trans('careers.reviews.override_reason_required'));
            }
            $performance = $override;
            $performanceExplanation = ['source' => 'override', 'proposed' => $proposed['explanation'], 'proposed_score' => $proposed['score'], 'reason' => $overrideReason];
        } else {
            $performance = $proposed['score'];
            $performanceExplanation = $proposed['explanation'];
        }
        // Potencial: cuestionario (criterios con peso) o nivel con su criterio escrito.
        $questionnaire = $r->potential_questionnaire_id === null ? null : $this->questionnaire((string) $r->potential_questionnaire_id);
        if ($questionnaire !== null) {
            $answers = is_array($input['potential_answers'] ?? null) ? $input['potential_answers'] : [];
            try {
                $pot = NineBox::potential($this->criteria($questionnaire), $answers, (int) $questionnaire->scale_max, (string) $questionnaire->low_cutoff, (string) $questionnaire->high_cutoff);
            } catch (InvalidArgumentException) {
                throw CareersAccess::invalid('potential_answers', (string) trans('careers.reviews.answers_invalid'));
            }
            $potential = $pot['score'];
            $potentialExplanation = $pot['explanation'] + ['questionnaire_id' => (string) $questionnaire->id, 'questionnaire_name' => (string) $questionnaire->name];
        } else {
            $potential = $input['potential_score'] ?? null;
            $basis = is_string($input['potential_basis'] ?? null) && trim($input['potential_basis']) !== '' ? trim($input['potential_basis']) : null;
            if (! is_int($potential) || $potential < 1 || $potential > 3) {
                throw CareersAccess::invalid('potential_score', (string) trans('careers.reviews.score_invalid'));
            }
            if ($basis === null) {
                throw CareersAccess::invalid('potential_basis', (string) trans('careers.reviews.basis_required'));
            }
            $answers = null;
            $potentialExplanation = ['source' => 'judgement', 'basis' => $basis];
        }
        $notes = is_string($input['notes'] ?? null) && trim($input['notes']) !== '' ? trim($input['notes']) : null;

        DB::transaction(function () use ($r, $employment, $performance, $potential, $userId, $notes, $questionnaire, $answers, $performanceExplanation, $potentialExplanation, $overrideReason, $unit, $proposed): void {
            $before = $this->latestPlacement((string) $r->id, $employment);
            $id = (string) DB::table('talent_assessments')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $employment, 'performance_cycle_id' => $proposed['cycle_id'],
                'assessed_on' => LocalDate::string(), 'performance_score' => $performance, 'potential_score' => $potential,
                'assessed_by_user_id' => $userId, 'notes' => $notes, 'talent_review_id' => $r->id,
                'potential_questionnaire_id' => $questionnaire?->id, 'potential_answers' => $answers === null ? null : json_encode($answers, JSON_THROW_ON_ERROR),
                'performance_explanation' => json_encode($performanceExplanation, JSON_THROW_ON_ERROR),
                'potential_explanation' => json_encode($potentialExplanation, JSON_THROW_ON_ERROR),
                'performance_override_reason' => $overrideReason, 'org_unit_id' => $unit,
            ]);
            $this->audit->record($before === null ? 'talent_review.placed' : 'talent_review.replaced', 'talent_assessment', $id,
                $before === null ? null : ['performance_score' => $before->performance_score, 'potential_score' => $before->potential_score],
                ['performance_score' => $performance, 'potential_score' => $potential, 'talent_review_id' => (string) $r->id]);
        });

        return $this->nineBox($id, $userId, null);
    }

    /**
     * @return array<string, mixed>
     */
    public function nineBox(string $id, string $userId, ?string $unitId): array
    {
        $r = $this->authorized($id, $userId);
        if ($unitId !== null && (preg_match('/^[0-9a-f-]{36}$/i', $unitId) !== 1 || ! DB::table('org_units')->where('id', $unitId)->exists())) {
            throw CareersAccess::invalid('org_unit_id', (string) trans('careers.reference_invalid'));
        }
        $this->access->logAccess($userId, 'TalentReview', $id, ['nine_box']);
        if ($r->status === 'closed' && $r->snapshot !== null) {
            $snap = json_decode((string) $r->snapshot, true);
            $box = is_array($snap) ? ($snap['nine_box'] ?? []) : [];

            return $unitId === null ? $box + ['from_snapshot' => true] : $this->filterBox($box, $this->access->unitTree($unitId)) + ['from_snapshot' => true];
        }

        return $this->nineBoxLive($r, $unitId) + ['from_snapshot' => false];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function history(string $id, string $employmentId, string $userId): array
    {
        $this->authorized($id, $userId);
        $this->access->logAccess($userId, 'TalentAssessment', null, ['performance_score', 'potential_score'], $this->access->personOf($employmentId));

        return DB::table('talent_assessments')->where('talent_review_id', $id)->where('employment_id', $employmentId)->orderByDesc('created_at')->orderByDesc('id')
            ->get()->map(fn (\stdClass $t): array => $this->presentPlacement($t))->all();
    }

    // ── Acuerdos ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addAgreement(string $id, array $input, string $userId): array
    {
        $r = $this->authorized($id, $userId);
        $this->machine->getNextState((string) $r->status, M::AGREE);
        $description = is_string($input['description'] ?? null) ? trim($input['description']) : '';
        if ($description === '') {
            throw CareersAccess::invalid('description', (string) trans('careers.reviews.agreement_required'));
        }
        $owner = $input['owner_user_id'] ?? null;
        if (! is_string($owner) || preg_match('/^[0-9a-f-]{36}$/i', $owner) !== 1 || ! DB::table('users')->where('id', $owner)->where('status', 'active')->exists()) {
            throw CareersAccess::invalid('owner_user_id', (string) trans('careers.reviews.owner_invalid'));
        }
        $employment = $input['employment_id'] ?? null;
        if ($employment !== null && (! is_string($employment) || preg_match('/^[0-9a-f-]{36}$/i', $employment) !== 1 || ! DB::table('employments')->where('id', $employment)->exists())) {
            throw CareersAccess::invalid('employment_id', (string) trans('careers.reference_invalid'));
        }
        $due = $input['due_on'] ?? null;
        if ($due !== null && (! is_string($due) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) !== 1)) {
            throw CareersAccess::invalid('due_on', (string) trans('careers.date_invalid'));
        }
        DB::transaction(function () use ($r, $description, $owner, $employment, $due, $userId): void {
            // Cada acuerdo es una tarea con responsable y seguimiento (bandeja de tareas, WFL-8).
            $task = (string) DB::table('hr_tasks')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
                'title' => (string) trans('careers.reviews.agreement_task', ['name' => $r->name]), 'description' => $description,
                'assignee_user_id' => $owner, 'created_by_user_id' => $userId, 'subject_type' => 'talent_review', 'subject_id' => $r->id,
                'related_employment_id' => $employment, 'due_on' => $due, 'priority' => 'normal', 'status' => 'pending']);
            $this->outbox->record(DomainEventTypes::TASK_ASSIGNED, 'task', $task, ['task_id' => $task, 'assignee_user_id' => $owner, 'assignee_role_id' => null, 'due_on' => $due]);
            $aid = (string) DB::table('talent_review_agreements')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'talent_review_id' => $r->id,
                'employment_id' => $employment, 'description' => $description, 'owner_user_id' => $owner, 'due_on' => $due, 'hr_task_id' => $task, 'created_by_user_id' => $userId]);
            $this->audit->record('talent_review.agreement_added', 'talent_review_agreement', $aid, null, ['hr_task_id' => $task, 'owner_user_id' => $owner, 'due_on' => $due]);
        });

        return $this->present($this->find($id), true);
    }

    // ── Internos ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array{score: ?int, cycle_id: ?string, explanation: array<string, mixed>}
     */
    private function proposedPerformance(string $employmentId, ?string $cycleId): array
    {
        $q = DB::table('performance_cycle_participants as p')->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')
            ->leftJoin('review_templates as t', 't.id', '=', 'c.review_template_id')->leftJoin('rating_scales as s', 's.id', '=', 't.rating_scale_id')
            ->whereNull('c.deleted_at')->where('p.employment_id', $employmentId)->whereNotNull('p.results_published_at')
            ->where(fn ($w) => $w->whereNotNull('p.calibrated_score')->orWhereNotNull('p.final_score'));
        if ($cycleId !== null) {
            $q->where('c.id', $cycleId);
        }
        $row = $q->orderByDesc('c.period_end')->first(['p.final_score', 'p.calibrated_score', 'c.id as cycle_id', 'c.name as cycle_name', 's.min_value', 's.max_value']);
        if ($row === null || $row->min_value === null || $row->max_value === null) {
            return ['score' => null, 'cycle_id' => $row === null ? null : (string) $row->cycle_id, 'explanation' => ['source' => 'none', 'reason' => (string) trans('careers.reviews.no_performance_data')]];
        }
        $legal = DB::table('employments')->where('id', $employmentId)->value('legal_entity_id');
        $low = (int) ($this->parameters->value('carrera.nine_box_corte_bajo_pct', $legal === null ? null : (string) $legal) ?? 40);
        $high = (int) ($this->parameters->value('carrera.nine_box_corte_alto_pct', $legal === null ? null : (string) $legal) ?? 75);
        $result = NineBox::performance((string) ($row->calibrated_score ?? $row->final_score), (string) $row->min_value, (string) $row->max_value, $low, max($low, $high));

        return ['score' => $result['score'], 'cycle_id' => (string) $row->cycle_id,
            'explanation' => $result['explanation'] + ['cycle_id' => (string) $row->cycle_id, 'cycle_name' => (string) $row->cycle_name, 'calibrated' => $row->calibrated_score !== null]];
    }

    /**
     * @return array<string, mixed>
     */
    private function nineBoxLive(\stdClass $r, ?string $unitId): array
    {
        $rows = DB::select('SELECT DISTINCT ON (employment_id) * FROM talent_assessments WHERE talent_review_id = ? ORDER BY employment_id, created_at DESC, id DESC', [$r->id]);
        $box = $this->buildBox(array_map(fn ($t): array => $this->presentPlacement($t), $rows));
        // Pendientes: personas de la unidad sin ubicar, con el desempeño que se propondría.
        $pending = [];
        if ($r->org_unit_id !== null) {
            $placed = array_map(fn ($t): string => (string) $t->employment_id, $rows);
            $date = LocalDate::string();
            $people = DB::table('employment_assignments as a')->join('employments as e', 'e.id', '=', 'a.employment_id')
                ->whereIn('a.org_unit_id', $this->access->unitTree((string) $r->org_unit_id))->where('a.valid_from', '<=', $date)
                ->where(fn ($q) => $q->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date))->whereIn('e.status', ['active', 'suspended'])
                ->whereNull('e.deleted_at')->whereNotIn('e.id', $placed === [] ? ['00000000-0000-0000-0000-000000000000'] : $placed)->distinct()->pluck('e.id');
            foreach ($people as $e) {
                $p = $this->proposedPerformance((string) $e, $r->performance_cycle_id === null ? null : (string) $r->performance_cycle_id);
                $pending[] = ['employment_id' => (string) $e, 'name' => $this->access->personName((string) $e), 'proposed_performance_score' => $p['score'], 'performance_explanation' => $p['explanation']];
            }
        }
        $box['pending'] = $pending;

        return $unitId === null ? $box : $this->filterBox($box, $this->access->unitTree($unitId));
    }

    /**
     * @param  array<int, array<string, mixed>>  $placements
     * @return array<string, mixed>
     */
    private function buildBox(array $placements): array
    {
        /** @var array<string, list<array<string, mixed>>> $people */
        $people = [];
        $noData = [];
        foreach ($placements as $p) {
            $cell = NineBox::cell($p['performance_score'], (int) $p['potential_score']);
            if ($cell === null) {
                $noData[] = $p;
            } else {
                $people[$cell][] = $p;
            }
        }
        $total = count($placements);
        $cells = [];
        $distribution = [];
        foreach ([3, 2, 1] as $pot) {
            foreach ([1, 2, 3] as $perf) {
                $key = "p{$perf}_q{$pot}";
                $in = $people[$key] ?? [];
                $cells[] = ['cell' => $key, 'performance' => $perf, 'potential' => $pot, 'label' => (string) trans("careers.nine_box.{$key}"), 'people' => $in];
                $distribution[] = ['cell' => $key, 'count' => count($in), 'pct' => NineBox::pct(count($in), $total)];
            }
        }

        return [
            'cells' => $cells,
            'no_performance_data' => $noData,
            'distribution' => $distribution,
            'total' => $total,
            'notice' => (string) trans('careers.nine_box.notice'),
        ];
    }

    /**
     * @param  array<string, mixed>  $box
     * @param  array<int, string>  $units
     * @return array<string, mixed>
     */
    private function filterBox(array $box, array $units): array
    {
        $all = [];
        foreach ((array) ($box['cells'] ?? []) as $c) {
            foreach ((array) $c['people'] as $p) {
                $all[] = $p;
            }
        }
        foreach ((array) ($box['no_performance_data'] ?? []) as $p) {
            $all[] = $p;
        }
        $kept = array_values(array_filter($all, fn (array $p): bool => in_array($p['org_unit_id'] ?? null, $units, true)));
        $out = $this->buildBox($kept);
        $out['pending'] = array_values(array_filter((array) ($box['pending'] ?? []), fn (array $p): bool => in_array($this->access->currentUnit((string) $p['employment_id']), $units, true)));

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentPlacement(\stdClass $t): array
    {
        return [
            'id' => (string) $t->id, 'employment_id' => (string) $t->employment_id, 'name' => $this->access->personName((string) $t->employment_id),
            'org_unit_id' => $t->org_unit_id, 'performance_score' => $t->performance_score === null ? null : (int) $t->performance_score,
            'potential_score' => (int) $t->potential_score, 'cell' => NineBox::cell($t->performance_score === null ? null : (int) $t->performance_score, (int) $t->potential_score),
            'assessed_by_user_id' => (string) $t->assessed_by_user_id, 'assessed_by_name' => DB::table('users')->where('id', $t->assessed_by_user_id)->value('display_name'),
            'assessed_at' => DevelopmentPlans::ts($t->created_at), 'notes' => $t->notes,
            'performance_explanation' => $t->performance_explanation === null ? null : json_decode((string) $t->performance_explanation, true),
            'potential_explanation' => $t->potential_explanation === null ? null : json_decode((string) $t->potential_explanation, true),
            'potential_answers' => $t->potential_answers === null ? null : json_decode((string) $t->potential_answers, true),
            'override_reason' => $t->performance_override_reason,
        ];
    }

    private function latestPlacement(string $reviewId, string $employmentId): ?\stdClass
    {
        return DB::table('talent_assessments')->where('talent_review_id', $reviewId)->where('employment_id', $employmentId)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function plansOfUnit(\stdClass $r): array
    {
        $q = DB::table('development_plans as d')->whereNull('d.deleted_at')->whereIn('d.status', ['draft', 'active']);
        if ($r->org_unit_id !== null) {
            $date = LocalDate::string();
            $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('employment_assignments as a')->whereColumn('a.employment_id', 'd.employment_id')
                ->whereIn('a.org_unit_id', $this->access->unitTree((string) $r->org_unit_id))->where('a.valid_from', '<=', $date)
                ->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date)));
        }

        return $q->orderBy('d.title')->get(['d.id', 'd.employment_id', 'd.title', 'd.status', 'd.progress_pct', 'd.due_on'])
            ->map(fn (\stdClass $d): array => ['id' => (string) $d->id, 'employment_id' => (string) $d->employment_id, 'name' => $this->access->personName((string) $d->employment_id),
                'title' => (string) $d->title, 'status' => (string) $d->status, 'progress_pct' => (int) $d->progress_pct, 'due_on' => $d->due_on])->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function agreements(string $reviewId): array
    {
        return DB::table('talent_review_agreements as a')->leftJoin('hr_tasks as t', 't.id', '=', 'a.hr_task_id')->leftJoin('users as u', 'u.id', '=', 'a.owner_user_id')
            ->where('a.talent_review_id', $reviewId)->orderBy('a.created_at')
            ->get(['a.*', 't.status as task_status', 't.completed_at as task_completed_at', 'u.display_name as owner_name'])
            ->map(fn (\stdClass $a): array => ['id' => (string) $a->id, 'description' => (string) $a->description, 'employment_id' => $a->employment_id,
                'employee_name' => $this->access->personName($a->employment_id), 'owner_user_id' => (string) $a->owner_user_id, 'owner_name' => $a->owner_name,
                'due_on' => $a->due_on, 'hr_task_id' => $a->hr_task_id, 'task_status' => $a->task_status, 'task_completed_at' => DevelopmentPlans::ts($a->task_completed_at)])->all();
    }

    /**
     * Solo los participantes autorizados (y quien la creó) ven la sesión; para el resto no existe.
     */
    private function authorized(string $id, string $userId): \stdClass
    {
        $r = $this->find($id);
        $isParticipant = (string) $r->created_by_user_id === $userId
            || DB::table('talent_review_participants')->where('talent_review_id', $id)->where('user_id', $userId)->exists();
        if (! $isParticipant) {
            throw CareersAccess::notFound();
        }

        return $r;
    }

    private function find(string $id): \stdClass
    {
        $r = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('talent_reviews')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($r === null) {
            throw CareersAccess::notFound();
        }

        return $r;
    }

    private function questionnaire(string $id): \stdClass
    {
        $q = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('potential_questionnaires')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($q === null) {
            throw CareersAccess::notFound();
        }

        return $q;
    }

    /**
     * @return array<int, array{key: string, label: string, weight: string}>
     */
    private function criteria(\stdClass $q): array
    {
        $raw = json_decode((string) $q->criteria, true);

        return array_values(array_map(fn ($c): array => ['key' => (string) ($c['key'] ?? ''), 'label' => (string) ($c['label'] ?? ''), 'weight' => (string) ($c['weight'] ?? '0')], is_array($raw) ? $raw : []));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function questionnaireInput(array $input, ?\stdClass $existing): array
    {
        $name = trim((string) ($input['name'] ?? ($existing === null ? '' : $existing->name)));
        if ($name === '') {
            throw CareersAccess::invalid('name', (string) trans('careers.reviews.name_required'));
        }
        $scaleMax = $input['scale_max'] ?? ($existing === null ? 5 : (int) $existing->scale_max);
        if (! is_int($scaleMax) || $scaleMax < 2 || $scaleMax > 10) {
            throw CareersAccess::invalid('scale_max', (string) trans('careers.reviews.scale_invalid'));
        }
        $criteria = $input['criteria'] ?? ($existing === null ? null : json_decode((string) $existing->criteria, true));
        if (! is_array($criteria) || $criteria === []) {
            throw CareersAccess::invalid('criteria', (string) trans('careers.reviews.criteria_required'));
        }
        $clean = [];
        $keys = [];
        foreach (array_values($criteria) as $i => $c) {
            $label = is_array($c) && is_string($c['label'] ?? null) ? trim($c['label']) : '';
            $weight = is_array($c) ? ($c['weight'] ?? null) : null;
            $key = is_array($c) && is_string($c['key'] ?? null) && preg_match('/^[a-z0-9_]{1,40}$/', $c['key']) === 1 ? $c['key'] : null;
            if ($label === '' || $key === null || ! (is_int($weight) || (is_string($weight) && is_numeric($weight))) || (float) $weight <= 0 || isset($keys[$key])) {
                throw CareersAccess::invalid("criteria.{$i}", (string) trans('careers.reviews.criteria_invalid'));
            }
            $keys[$key] = true;
            $clean[] = ['key' => $key, 'label' => $label, 'weight' => (string) $weight];
        }
        $low = $input['low_cutoff'] ?? ($existing === null ? null : $existing->low_cutoff);
        $high = $input['high_cutoff'] ?? ($existing === null ? null : $existing->high_cutoff);
        foreach (['low_cutoff' => $low, 'high_cutoff' => $high] as $f => $v) {
            if (! (is_int($v) || (is_string($v) && is_numeric($v)) || is_float($v)) || (float) $v < 1 || (float) $v > $scaleMax) {
                throw CareersAccess::invalid($f, (string) trans('careers.reviews.cutoff_invalid'));
            }
        }
        if ((float) $high < (float) $low) {
            throw CareersAccess::invalid('high_cutoff', (string) trans('careers.reviews.cutoff_invalid'));
        }
        $description = $input['description'] ?? ($existing === null ? null : $existing->description);

        return ['name' => $name, 'description' => is_string($description) && trim($description) !== '' ? trim($description) : null,
            'criteria' => json_encode($clean, JSON_THROW_ON_ERROR), 'scale_max' => $scaleMax, 'low_cutoff' => (string) $low, 'high_cutoff' => (string) $high];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function reviewInput(array $input, bool $creating): array
    {
        $out = [];
        if ($creating || array_key_exists('name', $input)) {
            $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
            if ($name === '') {
                throw CareersAccess::invalid('name', (string) trans('careers.reviews.name_required'));
            }
            $out['name'] = $name;
        }
        foreach (['org_unit_id' => 'org_units', 'performance_cycle_id' => 'performance_cycles', 'potential_questionnaire_id' => 'potential_questionnaires'] as $f => $table) {
            if (! array_key_exists($f, $input)) {
                continue;
            }
            $v = $input[$f];
            if ($v !== null && (! is_string($v) || preg_match('/^[0-9a-f-]{36}$/i', $v) !== 1 || ! DB::table($table)->where('id', $v)->exists())) {
                throw CareersAccess::invalid($f, (string) trans('careers.reference_invalid'));
            }
            if ($f === 'potential_questionnaire_id' && $v !== null && DB::table($table)->where('id', $v)->value('status') !== 'active') {
                throw CareersAccess::invalid($f, (string) trans('careers.reviews.questionnaire_archived'));
            }
            $out[$f] = $v;
        }
        if (array_key_exists('scheduled_on', $input)) {
            $v = $input['scheduled_on'];
            if ($v !== null && (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1)) {
                throw CareersAccess::invalid('scheduled_on', (string) trans('careers.date_invalid'));
            }
            $out['scheduled_on'] = $v;
        }
        if (array_key_exists('summary', $input)) {
            $out['summary'] = is_string($input['summary']) && trim($input['summary']) !== '' ? trim($input['summary']) : null;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function participantIds(mixed $raw, string $creator): array
    {
        if (! is_array($raw)) {
            throw CareersAccess::invalid('participant_user_ids', (string) trans('careers.reviews.participants_invalid'));
        }
        $ids = array_values(array_unique(array_filter($raw, 'is_string')));
        foreach ($ids as $u) {
            if (preg_match('/^[0-9a-f-]{36}$/i', $u) !== 1 || ! DB::table('users')->where('id', $u)->where('status', 'active')->exists()) {
                throw CareersAccess::invalid('participant_user_ids', (string) trans('careers.reviews.participants_invalid'));
            }
            // Solo participan quienes pueden ver revisiones de talento (dato reservado).
            if (! $this->access->has($u, self::VIEW)) {
                throw CareersAccess::invalid('participant_user_ids', (string) trans('careers.reviews.participant_without_permission'));
            }
        }

        return array_values(array_diff($ids, [$creator]));
    }

    /**
     * @param  array<int, string>  $users
     */
    private function writeParticipants(string $reviewId, array $users, string $creator): void
    {
        DB::table('talent_review_participants')->where('talent_review_id', $reviewId)->delete();
        DB::table('talent_review_participants')->insert(['tenant_id' => TenancyScope::requireTenant(), 'talent_review_id' => $reviewId, 'user_id' => $creator, 'role' => 'facilitator']);
        foreach ($users as $u) {
            DB::table('talent_review_participants')->insert(['tenant_id' => TenancyScope::requireTenant(), 'talent_review_id' => $reviewId, 'user_id' => $u, 'role' => 'member']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function presentQuestionnaire(\stdClass $q): array
    {
        return ['id' => (string) $q->id, 'name' => (string) $q->name, 'description' => $q->description, 'criteria' => $this->criteria($q),
            'scale_max' => (int) $q->scale_max, 'low_cutoff' => NineBox::decimal((string) $q->low_cutoff), 'high_cutoff' => NineBox::decimal((string) $q->high_cutoff),
            'status' => (string) $q->status, 'in_use' => DB::table('talent_assessments')->where('potential_questionnaire_id', $q->id)->exists(),
            'archived_at' => DevelopmentPlans::ts($q->archived_at), 'created_at' => DevelopmentPlans::ts($q->created_at)];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r, bool $detail): array
    {
        $participants = DB::table('talent_review_participants as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.talent_review_id', $r->id)
            ->orderBy('p.role')->orderBy('u.display_name')->get(['p.user_id', 'p.role', 'u.display_name']);

        return [
            'id' => (string) $r->id, 'name' => (string) $r->name, 'org_unit_id' => $r->org_unit_id,
            'org_unit_name' => $r->org_unit_id === null ? null : DB::table('org_units')->where('id', $r->org_unit_id)->value('name'),
            'performance_cycle_id' => $r->performance_cycle_id, 'potential_questionnaire_id' => $r->potential_questionnaire_id,
            'scheduled_on' => $r->scheduled_on, 'status' => (string) $r->status, 'started_at' => DevelopmentPlans::ts($r->started_at),
            'closed_at' => DevelopmentPlans::ts($r->closed_at), 'summary' => $r->summary,
            'participants' => $participants->map(fn (\stdClass $p): array => ['user_id' => (string) $p->user_id, 'role' => (string) $p->role, 'name' => $p->display_name])->all(),
            'agreements' => $detail ? $this->agreements((string) $r->id) : [],
            'snapshot' => $detail && $r->snapshot !== null ? json_decode((string) $r->snapshot, true) : null,
            'allowed_actions' => array_values(array_intersect($this->machine->allowedActions((string) $r->status), [M::START, M::CLOSE])),
            'created_at' => DevelopmentPlans::ts($r->created_at), 'updated_at' => DevelopmentPlans::ts($r->updated_at),
        ];
    }
}
