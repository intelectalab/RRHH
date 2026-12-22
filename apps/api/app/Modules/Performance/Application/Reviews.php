<?php

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Domain\ResultCalculator;
use App\Modules\Performance\Domain\ReviewStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DES-4 · Ejecución de la evaluación (ME-26).
 *
 * - Cada evaluador ve sus evaluaciones (también en la bandeja de pendientes) y el formulario que le toca: las
 *   preguntas que aplican a su relación con el evaluado y, en las secciones que lo piden, las competencias del perfil
 *   del puesto congelado del evaluado (CMP-2), con los niveles de la escala.
 * - Guardado parcial: guardar respuestas empieza la evaluación (empezar); enviar exige lo obligatorio y bloquea la
 *   edición (RN-DES-03). RRHH reabre con motivo mientras la campaña sigue en evaluación, o cancela con motivo.
 * - Las respuestas son del evaluador: nadie más las lee una por una (el evaluado ve resultados agregados al publicarse,
 *   RN-DES-06; RRHH ve el estado y el avance, no el contenido).
 */
final class Reviews
{
    public function __construct(
        private readonly ReviewStateMachine $machine,
        private readonly ReviewForms $forms,
        private readonly ReviewerNetwork $network,
        private readonly ReviewAccess $access,
        private readonly ResultCalculator $calculator,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly GoalAttainment $goals,
        private readonly PeriodFeedback $periodFeedback,
    ) {}

    /**
     * Evaluaciones que el usuario tiene que responder y sus propias participaciones.
     *
     * @return array<string, mixed>
     */
    public function mine(string $userId): array
    {
        $mine = $this->access->employmentIdsOf($userId);
        $reviews = DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')->whereNull('c.deleted_at')
            ->whereIn('r.reviewer_employment_id', $mine)->where('r.nomination_status', 'approved')->whereNotIn('r.status', ['cancelled', 'declined'])
            ->whereIn('c.status', ['in_progress', 'calibration', 'results_published', 'closed'])
            ->orderByRaw("CASE WHEN r.status IN ('pending','in_progress') THEN 0 ELSE 1 END")->orderBy('c.evaluation_due_on')->limit(500)->get(['r.*']);
        $participations = DB::table('performance_cycle_participants as p')->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')
            ->whereNull('c.deleted_at')->whereIn('p.employment_id', $mine)->whereIn('c.status', ['in_progress', 'calibration', 'results_published', 'closed'])
            ->where('p.status', '!=', 'excluded')->orderByDesc('c.period_end')->get(['p.id', 'p.performance_cycle_id', 'c.name', 'c.status', 'c.kind', 'p.results_published_at', 'p.acknowledged_at']);

        // DES-3 · Pares propuestos que me toca validar como jefe del evaluado.
        $nominations = DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')->whereNull('c.deleted_at')->where('c.status', 'in_progress')
            ->whereIn('p.manager_employment_id', $mine)->where('r.nomination_status', 'proposed')->orderBy('r.created_at')
            ->get(['r.id', 'r.relationship', 'r.nomination_note', 'r.reviewer_employment_id', 'p.employment_id', 'c.name as cycle_name']);

        return [
            'nominations' => $nominations->map(fn (\stdClass $n): array => ['id' => (string) $n->id, 'relationship' => (string) $n->relationship,
                'cycle_name' => (string) $n->cycle_name, 'person_name' => $this->access->nameOf((string) $n->employment_id),
                'reviewer_name' => $this->access->nameOf($n->reviewer_employment_id), 'note' => $n->nomination_note])->all(),
            'reviews' => $reviews->map(fn (\stdClass $r): array => $this->present($r, false))->all(),
            'participations' => $participations->map(fn (\stdClass $p): array => ['id' => (string) $p->id, 'cycle_id' => (string) $p->performance_cycle_id,
                'cycle_name' => (string) $p->name, 'cycle_status' => (string) $p->status, 'kind' => (string) $p->kind,
                'results_available' => $p->results_published_at !== null, 'acknowledged' => $p->acknowledged_at !== null,
                'can_nominate_peers' => $p->status === 'in_progress' && $p->kind === 'd360'])->all(),
        ];
    }

    /**
     * Listado para RRHH: estado de las evaluaciones de las personas de su alcance (sin respuestas).
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(string $userId, ?string $cycleId, ?string $status): array
    {
        $q = DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')->whereNull('c.deleted_at');
        $mine = $this->access->employmentIdsOf($userId);
        if ($this->access->has($userId, 'performance.cycles.update')) {
            // RRHH: las de su alcance (sin respuestas) y las propias como evaluador.
            $scope = $this->access->scopeSql($userId, 'performance.cycles.update');
            if ($scope !== null) {
                [$sql, $bindings] = $scope;
                $q->where(fn ($w) => $w->whereIn('r.reviewer_employment_id', $mine)->orWhereRaw("p.employment_id IN ({$sql})", $bindings));
            }
        } else {
            $q->whereIn('r.reviewer_employment_id', $mine)->where('r.nomination_status', 'approved');
        }
        if ($cycleId !== null) {
            $q->where('c.id', $cycleId);
        }
        if ($status !== null) {
            $q->where('r.status', $status);
        }

        return $q->orderBy('c.evaluation_due_on')->limit(1000)->get(['r.*'])->map(fn (\stdClass $r): array => $this->present($r, false))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        $r = $this->find($id);
        $reviewer = $this->isReviewer($userId, $r);
        if (! $reviewer && ! $this->administers($userId, $r)) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->present($r, $reviewer, $reviewer ? $userId : null);
    }

    /**
     * Guardado parcial (el evaluador). Si estaba asignada, la empieza.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function save(string $id, array $input, string $userId): array
    {
        $r = $this->find($id);
        if (! $this->isReviewer($userId, $r)) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $this->assertCycleOpen($r);
        if (! in_array($r->status, ['pending', 'in_progress'], true)) {
            // RN-DES-03 · Enviada: solo se edita si RRHH la reabre.
            throw new InvalidTransitionException((string) $r->status, $this->machine->allowedActions((string) $r->status));
        }
        $answers = $this->validatedAnswers($r, $input['answers'] ?? [], false);

        return DB::transaction(function () use ($r, $answers, $input, $userId): array {
            if ($r->status === 'pending') {
                $this->start($r);
            }
            $this->store($r, $answers);
            if (array_key_exists('overall_comment', $input)) {
                DB::table('reviews')->where('id', $r->id)->update(['overall_comment' => is_string($input['overall_comment']) ? $input['overall_comment'] : null]);
            }

            return $this->show((string) $r->id, $userId);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, string $userId, array $input = []): array
    {
        $r = $this->find($id);
        $reason = is_string($input['reason'] ?? null) ? trim((string) $input['reason']) : null;
        if (in_array($action, ['start', 'submit'], true) && ! $this->isReviewer($userId, $r)) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        if (in_array($action, ['reopen', 'cancel'], true) && ! $this->administers($userId, $r)) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        if (in_array($action, ['reopen', 'cancel'], true) && ($reason === null || $reason === '')) {
            throw ValidationException::withMessages(['reason' => [(string) trans('performance.cycles.reason_required')]]);
        }
        if ($r->nomination_status !== 'approved' || ! $this->machine->can((string) $r->status, $action)) {
            throw new InvalidTransitionException((string) $r->status, $this->machine->allowedActions((string) $r->status));
        }
        $this->assertCycleOpen($r);

        return DB::transaction(function () use ($r, $action, $userId, $reason, $input): array {
            $cycleId = (string) $r->cycle_id;
            switch ($action) {
                case 'start':
                    $this->start($r);
                    break;
                case 'submit':
                    if (isset($input['answers'])) {
                        $this->store($r, $this->validatedAnswers($r, $input['answers'], false));
                    }
                    if (array_key_exists('overall_comment', $input)) {
                        DB::table('reviews')->where('id', $r->id)->update(['overall_comment' => is_string($input['overall_comment']) ? $input['overall_comment'] : null]);
                    }
                    $this->assertComplete($r);
                    $score = $this->reviewScore($r);
                    DB::table('reviews')->where('id', $r->id)->update(['status' => 'submitted', 'submitted_at' => now(), 'overall_score' => $score,
                        'started_at' => $r->started_at ?? now()]);
                    $this->outbox->record(DomainEventTypes::REVIEW_SUBMITTED, 'review', (string) $r->id, ['review_id' => (string) $r->id, 'cycle_id' => $cycleId]);
                    $this->syncParticipant((string) $r->performance_cycle_participant_id);
                    break;
                case 'reopen':
                    DB::table('reviews')->where('id', $r->id)->update(['status' => 'in_progress', 'reopened_at' => now(), 'reopen_reason' => $reason, 'submitted_at' => null, 'overall_score' => null]);
                    $this->outbox->record(DomainEventTypes::REVIEW_REOPENED, 'review', (string) $r->id, ['review_id' => (string) $r->id, 'cycle_id' => $cycleId, 'reason' => $reason]);
                    $this->syncParticipant((string) $r->performance_cycle_participant_id);
                    break;
                case 'cancel':
                    $this->network->cancel((string) $r->id, (string) $reason);
                    $this->syncParticipant((string) $r->performance_cycle_participant_id);
                    break;
            }
            $this->audit->record('review.'.$action, 'review', (string) $r->id, ['status' => (string) $r->status],
                ['status' => DB::table('reviews')->where('id', $r->id)->value('status')], $reason);

            return $this->present($this->find((string) $r->id), $this->isReviewer($userId, $r), $this->isReviewer($userId, $r) ? $userId : null);
        });
    }

    /**
     * Formulario de una evaluación: secciones con las preguntas que aplican a la relación y las competencias del perfil.
     *
     * @return array<string, mixed>
     */
    public function form(\stdClass $r): array
    {
        $templateId = (string) ($r->participant_template_id ?? $r->cycle_template_id);
        $template = DB::table('review_templates')->where('id', $templateId)->first();
        $levels = $this->forms->levelsOf($template?->rating_scale_id);
        $scale = $template?->rating_scale_id === null ? null : DB::table('rating_scales')->where('id', $template->rating_scale_id)->first(['min_value', 'max_value']);
        $sections = [];
        $attainment = null;
        foreach ($this->forms->sectionsOf($templateId) as $s) {
            $questions = array_values(array_filter($s['questions'], fn (array $q): bool => $q['applies_to'] === null || $q['applies_to'] === [] || in_array($r->relationship, $q['applies_to'], true)));
            $competencies = $s['competencies_from_job_profile'] ? $this->profileCompetencies($r->job_profile_id) : [];
            if ($questions === [] && $competencies === [] && ! in_array($s['kind'], ['summary', 'goals'], true)) {
                continue;
            }
            $section = ['id' => $s['id'], 'title' => $s['title'], 'kind' => $s['kind'], 'weight' => $s['weight'], 'questions' => $questions, 'competencies' => $competencies];
            if ($s['kind'] === 'goals') {
                // OKR-5 · Los objetivos y su cumplimiento vienen del módulo de objetivos: no se redigitan.
                $attainment ??= $this->goals->forParticipant((string) $r->performance_cycle_participant_id);
                $section['goals'] = $attainment['goals'];
                $section['attainment_pct'] = $attainment['attainment_pct'];
                $section['goals_rating'] = $this->goals->rating($attainment['attainment_pct'], $scale?->min_value === null ? null : (string) $scale->min_value,
                    $scale?->max_value === null ? null : (string) $scale->max_value);
                $section['goals_frozen_at'] = $attainment['frozen_at'] === null ? null : CarbonImmutable::parse($attainment['frozen_at'])->toIso8601String();
            }
            $sections[] = $section;
        }

        return ['template_id' => $templateId, 'template_name' => $template?->name, 'version' => $template === null ? null : (int) $template->version,
            'scale' => $scale === null ? null : ['min_value' => (string) $scale->min_value, 'max_value' => (string) $scale->max_value, 'levels' => $levels], 'sections' => $sections];
    }

    // ---------------------------------------------------------------- Internos

    public function find(string $id): \stdClass
    {
        $r = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')->whereNull('c.deleted_at')->where('r.id', $id)
            ->first(['r.*', 'c.id as cycle_id', 'c.name as cycle_name', 'c.status as cycle_status', 'c.evaluation_due_on', 'c.review_template_id as cycle_template_id',
                'p.review_template_id as participant_template_id', 'p.employment_id as evaluee_employment_id', 'p.job_profile_id', 'p.manager_employment_id']) : null;
        if ($r === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $r;
    }

    private function start(\stdClass $r): void
    {
        DB::table('reviews')->where('id', $r->id)->update(['status' => 'in_progress', 'started_at' => now()]);
        $this->outbox->record(DomainEventTypes::REVIEW_STARTED, 'review', (string) $r->id, ['review_id' => (string) $r->id, 'cycle_id' => (string) $r->cycle_id]);
    }

    private function assertCycleOpen(\stdClass $r): void
    {
        if ($r->cycle_status !== 'in_progress') {
            throw new AyniException('cycle_not_in_evaluation', 409, (string) trans('performance.reviews.cycle_closed'));
        }
    }

    private function isReviewer(string $userId, \stdClass $r): bool
    {
        return $r->reviewer_employment_id !== null && in_array((string) $r->reviewer_employment_id, $this->access->employmentIdsOf($userId), true);
    }

    private function administers(string $userId, \stdClass $r): bool
    {
        return $this->access->inScope($userId, 'performance.cycles.update', (string) $r->evaluee_employment_id);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function validatedAnswers(\stdClass $r, mixed $answers, bool $strict): array
    {
        if (! is_array($answers)) {
            throw ValidationException::withMessages(['answers' => [(string) trans('performance.reviews.answers_invalid')]]);
        }
        $form = $this->form($r);
        $questions = [];
        $competencySections = [];
        foreach ($form['sections'] as $s) {
            foreach ($s['questions'] as $q) {
                $questions[$q['id']] = $q + ['section_id' => $s['id']];
            }
            foreach ($s['competencies'] as $c) {
                $competencySections[$s['id']][$c['competency_id']] = true;
            }
        }
        $min = $form['scale'] === null ? null : (float) $form['scale']['min_value'];
        $max = $form['scale'] === null ? null : (float) $form['scale']['max_value'];
        $out = [];
        $errors = [];
        foreach (array_values($answers) as $i => $a) {
            if (! is_array($a)) {
                $errors["answers.{$i}"] = [(string) trans('performance.reviews.answers_invalid')];

                continue;
            }
            $rating = $a['rating'] ?? null;
            if ($rating !== null && $rating !== '' && (! is_numeric($rating) || $min === null || (float) $rating < $min || (float) $rating > $max)) {
                $errors["answers.{$i}.rating"] = [(string) trans('performance.reviews.rating_out_of_scale')];

                continue;
            }
            $comment = is_string($a['comment'] ?? null) ? $a['comment'] : null;
            $qid = $a['question_id'] ?? null;
            if (is_string($qid) && isset($questions[$qid])) {
                $q = $questions[$qid];
                if ($q['kind'] === 'text' && $rating !== null && $rating !== '') {
                    $errors["answers.{$i}.rating"] = [(string) trans('performance.reviews.text_no_rating')];

                    continue;
                }
                $out[] = ['question_id' => $qid, 'section_id' => $q['section_id'], 'competency_id' => $q['competency_id'], 'rating' => $rating === '' ? null : $rating, 'comment' => $comment];

                continue;
            }
            $sid = $a['section_id'] ?? null;
            $cid = $a['competency_id'] ?? null;
            if (is_string($sid) && is_string($cid) && isset($competencySections[$sid][$cid])) {
                $out[] = ['question_id' => null, 'section_id' => $sid, 'competency_id' => $cid, 'rating' => $rating === '' ? null : $rating, 'comment' => $comment];

                continue;
            }
            $errors["answers.{$i}"] = [(string) trans('performance.reviews.answer_not_in_form')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $answers
     */
    private function store(\stdClass $r, array $answers): void
    {
        $tenant = TenancyScope::requireTenant();
        foreach ($answers as $a) {
            $q = DB::table('review_answers')->where('review_id', $r->id);
            $a['question_id'] !== null ? $q->where('review_template_question_id', $a['question_id'])
                : $q->whereNull('review_template_question_id')->where('review_template_section_id', $a['section_id'])->where('competency_id', $a['competency_id']);
            $values = ['rating' => $a['rating'] === null ? null : (string) $a['rating'], 'comment' => $a['comment']];
            if ($q->exists()) {
                $q->update($values);
            } else {
                DB::table('review_answers')->insert(['tenant_id' => $tenant, 'review_id' => $r->id, 'review_template_question_id' => $a['question_id'],
                    'review_template_section_id' => $a['section_id'], 'competency_id' => $a['competency_id']] + $values);
            }
        }
    }

    /**
     * Preguntas obligatorias completas: calificación en las de escala y comentario en las abiertas; cada competencia del
     * perfil, calificada.
     */
    private function assertComplete(\stdClass $r): void
    {
        $answers = DB::table('review_answers')->where('review_id', $r->id)->get();
        $byQuestion = $answers->whereNotNull('review_template_question_id')->keyBy('review_template_question_id');
        $missing = [];
        foreach ($this->form($r)['sections'] as $s) {
            foreach ($s['questions'] as $q) {
                if (! $q['is_required']) {
                    continue;
                }
                $a = $byQuestion[$q['id']] ?? null;
                $ok = $q['kind'] === 'text' ? ($a !== null && trim((string) $a->comment) !== '') : ($a !== null && $a->rating !== null);
                if (! $ok) {
                    $missing[] = $q['text'];
                }
            }
            foreach ($s['competencies'] as $c) {
                $a = $answers->first(fn (\stdClass $x): bool => $x->review_template_question_id === null && (string) $x->review_template_section_id === $s['id'] && (string) $x->competency_id === $c['competency_id']);
                if ($a === null || $a->rating === null) {
                    $missing[] = $c['name'];
                }
            }
        }
        if ($missing !== []) {
            throw ValidationException::withMessages(['answers' => [(string) trans('performance.reviews.incomplete', ['items' => implode(', ', array_slice($missing, 0, 5))])]]);
        }
    }

    private function reviewScore(\stdClass $r): ?string
    {
        $form = $this->form($r);
        $sections = array_map(fn (array $s): array => ['id' => $s['id'], 'kind' => $s['kind'], 'weight' => $s['weight']], $form['sections']);
        $answers = DB::table('review_answers')->where('review_id', $r->id)->get()->map(fn (\stdClass $a): array => ['section_id' => $a->review_template_section_id,
            'competency_id' => $a->competency_id, 'rating' => $a->rating])->all();
        $answers = array_merge($answers, $this->goals->answers($sections, (string) $r->performance_cycle_participant_id, $form['template_id']));

        return $this->calculator->calculate($sections, [['relationship' => (string) $r->relationship, 'answers' => $answers]], [], 1, $form['scale']['levels'] ?? [])['score'];
    }

    /** Estado del evaluado según sus evaluaciones vigentes. */
    private function syncParticipant(string $participantId): void
    {
        $open = DB::table('reviews')->where('performance_cycle_participant_id', $participantId)->where('nomination_status', 'approved')
            ->whereIn('status', ['pending', 'in_progress'])->exists();
        DB::table('performance_cycle_participants')->where('id', $participantId)->where('status', '!=', 'excluded')
            ->update(['status' => $open ? 'in_progress' : 'completed']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function profileCompetencies(?string $jobProfileId): array
    {
        if ($jobProfileId === null) {
            return [];
        }
        $rows = DB::table('job_profile_competencies as j')->join('competencies as c', 'c.id', '=', 'j.competency_id')->whereNull('c.deleted_at')
            ->where('j.job_profile_id', $jobProfileId)->orderBy('c.name')->get(['c.id', 'c.name', 'c.description', 'j.required_level']);
        $levels = DB::table('competency_levels')->whereIn('competency_id', $rows->pluck('id'))->orderBy('level')->get()->groupBy('competency_id');

        return $rows->map(fn (\stdClass $c): array => ['competency_id' => (string) $c->id, 'name' => (string) $c->name, 'description' => $c->description,
            'required_level' => (int) $c->required_level,
            'levels' => ($levels[$c->id] ?? collect())->map(fn (\stdClass $l): array => ['level' => (int) $l->level, 'name' => $l->name, 'behaviors' => $l->behaviors])->values()->all()])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r, bool $withAnswers, ?string $viewerUserId = null): array
    {
        if (! isset($r->cycle_id)) {
            $r = $this->find((string) $r->id);
        }
        $evaluee = $this->access->nameOf((string) $r->evaluee_employment_id);
        $data = [
            'id' => (string) $r->id, 'performance_cycle_id' => (string) $r->cycle_id, 'cycle_name' => (string) $r->cycle_name, 'cycle_status' => (string) $r->cycle_status,
            'participant_id' => (string) $r->performance_cycle_participant_id, 'employment_id' => (string) $r->evaluee_employment_id, 'person_name' => $evaluee,
            'reviewer_employment_id' => $r->reviewer_employment_id, 'reviewer_name' => $this->access->nameOf($r->reviewer_employment_id),
            'relationship' => (string) $r->relationship, 'status' => (string) $r->status, 'nomination_status' => (string) $r->nomination_status,
            'due_on' => $r->evaluation_due_on, 'overdue' => $r->evaluation_due_on !== null && in_array($r->status, ['pending', 'in_progress'], true) && CarbonImmutable::parse((string) $r->evaluation_due_on)->lt(LocalDate::today()),
            'started_at' => $this->ts($r->started_at), 'submitted_at' => $this->ts($r->submitted_at), 'reopen_reason' => $r->reopen_reason,
            'cancellation_reason' => $r->cancellation_reason,
            'allowed_actions' => $r->cycle_status === 'in_progress' && $r->nomination_status === 'approved' ? $this->machine->allowedActions((string) $r->status) : [],
            'created_at' => $this->ts($r->created_at), 'updated_at' => $this->ts($r->updated_at),
        ];
        if ($withAnswers) {
            $data['overall_score'] = $r->overall_score === null ? null : (string) $r->overall_score;
            $data['overall_comment'] = $r->overall_comment;
            $data['form'] = $this->form($r);
            $data['answers'] = DB::table('review_answers')->where('review_id', $r->id)->get()->map(fn (\stdClass $a): array => ['question_id' => $a->review_template_question_id,
                'section_id' => $a->review_template_section_id, 'competency_id' => $a->competency_id, 'rating' => $a->rating === null ? null : (string) $a->rating, 'comment' => $a->comment])->all();
            // FBK-4 · Feedback y compromisos de 1:1 del periodo, de solo lectura y según su visibilidad, para quien evalúa.
            if ($viewerUserId !== null) {
                $data['period_feedback'] = $this->periodFeedback->forReview($r, $viewerUserId);
            }
        }

        return $data;
    }

    private function ts(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
