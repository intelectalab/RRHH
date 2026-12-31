<?php

namespace App\Modules\Onboarding\Application;

use App\Modules\Onboarding\Domain\ProbationReviewStateMachine;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingProcess;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingTask;
use App\Modules\Onboarding\Infrastructure\Models\ProbationReview;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Permissions\DataScope;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\LocalDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ONB-6 · Evaluación del periodo de prueba (RN-ONB-10).
 *
 * - Una tarea diaria crea la evaluación para el jefe vigente cuando faltan onboarding.evaluacion_prueba_anticipacion_dias
 *   (o menos) para el fin del periodo de prueba (del contrato firmado o vigente; si no, de la relación laboral), le
 *   avisa y, si hay proceso de onboarding, le agrega la tarea «Evaluar periodo de prueba».
 * - El formulario es el formulario breve configurado en la plantilla de onboarding (formularios de evaluación de DES-2).
 *   Sin formulario configurado, el jefe registra solo su recomendación y su comentario.
 * - El jefe envía respuestas y recomendación (confirmar o no superar); RRHH recibe el aviso y registra la decisión con su
 *   autor y su motivo. Ninguna regla confirma ni cesa de forma automática (la salida se inicia en offboarding).
 */
final class ProbationService
{
    public const MANAGE = 'onboarding.processes.complete';

    public const VIEW = 'onboarding.processes.view';

    public function __construct(
        private readonly ProbationReviewStateMachine $machine,
        private readonly ParameterResolver $parameters,
        private readonly MasterData $masterData,
        private readonly Notifier $notifier,
        private readonly OutboxWriter $outbox,
        private readonly AuditLogger $audit,
        private readonly DataScope $scope,
        private readonly ProcessService $processes,
    ) {}

    /**
     * Crea las evaluaciones cuyo aviso corresponde a la fecha (idempotente: una por relación laboral y fecha de fin).
     */
    public function createDue(string $today): int
    {
        $from = CarbonImmutable::parse($today);
        $rows = DB::table('employments as e')->where('e.status', 'active')->whereNull('e.deleted_at')
            ->select(['e.id', 'e.tenant_id', 'e.legal_entity_id', 'e.person_id'])
            ->selectRaw("COALESCE((SELECT max(k.trial_period_ends_on) FROM contracts k WHERE k.employment_id = e.id AND k.deleted_at IS NULL AND k.status IN ('signed','active')), e.probation_ends_on) AS ends_on")
            ->get();
        $created = 0;
        foreach ($rows as $row) {
            if ($row->ends_on === null || (string) $row->ends_on < $today) {
                continue;
            }
            $days = $this->anticipation((string) $row->legal_entity_id);
            if ((string) $row->ends_on > $from->addDays($days)->toDateString()) {
                continue;
            }
            if (ProbationReview::query()->where('employment_id', $row->id)->where('probation_ends_on', $row->ends_on)->exists()) {
                continue;
            }
            $this->create($row, (string) $row->ends_on, $today);
            $created++;
        }

        return $created;
    }

    /**
     * Evaluaciones visibles: RRHH ve las de su alcance; el jefe, las de su equipo.
     *
     * @param  list<string>  $statuses
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, bool $hr, array $statuses): array
    {
        $query = ProbationReview::query()->orderBy('probation_ends_on');
        $this->scoped($query, $userId, $hr);
        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }

        return array_values($query->limit(500)->get()->map(fn (ProbationReview $r): array => $this->present($r, $userId, $hr, false))->all());
    }

    public function find(string $id, string $userId, bool $hr): ProbationReview
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $query = ProbationReview::query()->whereKey($id);
        $this->scoped($query, $userId, $hr);
        $review = $query->first();
        abort_unless($review instanceof ProbationReview, 404);

        return $review;
    }

    /**
     * El jefe responde el formulario breve y recomienda.
     *
     * @param  array<string, mixed>  $input
     */
    public function submit(ProbationReview $review, string $userId, array $input): ProbationReview
    {
        if (! $this->isManager($review, $userId)) {
            throw new AyniException('forbidden', 403, (string) trans('onboarding.probation.only_manager'));
        }
        $next = $this->machine->getNextState($review->status, ProbationReviewStateMachine::SUBMIT);
        $form = $this->form($review);
        [$answers, $score] = $this->validatedAnswers($form, $input['answers'] ?? []);

        return DB::transaction(function () use ($review, $userId, $input, $next, $answers, $score): ProbationReview {
            $review->forceFill(['status' => $next, 'answers' => $answers, 'score' => $score, 'recommendation' => $input['recommendation'],
                'recommendation_comment' => $input['comment'] ?? null, 'submitted_by_user_id' => $userId, 'submitted_at' => now()])->save();
            $this->completeTask($review, $userId);
            $this->audit->record('onboarding.probation.submitted', 'probation_review', $review->id, ['status' => 'pending'],
                ['status' => $next, 'recommendation' => $review->recommendation, 'score' => $score]);
            $this->outbox->record(DomainEventTypes::PROBATION_REVIEW_SUBMITTED, 'probation_review', $review->id, [
                'probation_review_id' => $review->id, 'employment_id' => $review->employment_id, 'recommendation' => $review->recommendation,
            ]);
            $this->notifier->notify('onboarding.probation_to_decide', $this->hrUsers(), [
                'employee' => $this->employeeName($review), 'ends_on' => $review->probation_ends_on?->toDateString() ?? '',
                'recommendation' => (string) trans('onboarding.probation.recommendation_'.$review->recommendation),
            ], 'probation_review', $review->id);

            return $review->refresh();
        });
    }

    /** RRHH registra la decisión con su autor y su motivo. */
    public function decide(ProbationReview $review, string $userId, string $decision, string $reason): ProbationReview
    {
        $from = $review->status;
        $next = $this->machine->getNextState($from, ProbationReviewStateMachine::DECIDE);

        return DB::transaction(function () use ($review, $userId, $decision, $reason, $from, $next): ProbationReview {
            $review->forceFill(['status' => $next, 'decision' => $decision, 'decision_reason' => $reason, 'decided_by_user_id' => $userId, 'decided_at' => now()])->save();
            $this->completeTask($review, $userId);
            $this->audit->record('onboarding.probation.decided', 'probation_review', $review->id, ['status' => $from],
                ['status' => $next, 'decision' => $decision, 'recommendation' => $review->recommendation], $reason);
            $this->outbox->record(DomainEventTypes::PROBATION_DECIDED, 'probation_review', $review->id, [
                'probation_review_id' => $review->id, 'employment_id' => $review->employment_id, 'decision' => $decision, 'decided_by_user_id' => $userId,
            ]);

            return $review->refresh();
        });
    }

    public function cancel(ProbationReview $review, string $reason): ProbationReview
    {
        $from = $review->status;
        $next = $this->machine->getNextState($from, ProbationReviewStateMachine::CANCEL);

        return DB::transaction(function () use ($review, $reason, $from, $next): ProbationReview {
            $review->forceFill(['status' => $next, 'cancelled_at' => now(), 'cancellation_reason' => $reason])->save();
            $task = $review->onboarding_task_id === null ? null : OnboardingTask::query()->whereKey($review->onboarding_task_id)->first();
            if ($task instanceof OnboardingTask && in_array($task->status, ['pending', 'in_progress', 'blocked'], true)) {
                $task->forceFill(['status' => 'skipped', 'skip_reason' => $reason])->save();
                $this->refreshProgress($task);
            }
            $this->audit->record('onboarding.probation.cancelled', 'probation_review', $review->id, ['status' => $from], ['status' => $next], $reason);

            return $review->refresh();
        });
    }

    /**
     * Formulario breve de la evaluación: secciones de preguntas del formulario de DES-2 (sin objetivos ni competencias
     * del perfil, que no aplican a un periodo de prueba).
     *
     * @return array{template_id: string|null, template_name: string|null, scale: array<string, mixed>|null, sections: list<array<string, mixed>>}
     */
    public function form(ProbationReview $review): array
    {
        $templateId = $review->review_template_id;
        if ($templateId === null) {
            return ['template_id' => null, 'template_name' => null, 'scale' => null, 'sections' => []];
        }
        $template = DB::table('review_templates')->where('id', $templateId)->first(['name', 'rating_scale_id']);
        $scale = $template?->rating_scale_id === null ? null : DB::table('rating_scales')->where('id', $template->rating_scale_id)->first(['min_value', 'max_value']);
        $sections = [];
        // Formularios de evaluación de DES-2: se leen sus tablas (el módulo de desempeño no se importa, regla de límites).
        $rows = DB::table('review_template_sections')->where('review_template_id', $templateId)->where('kind', '!=', 'goals')->orderBy('sort_order')->get();
        $questions = DB::table('review_template_questions')->whereIn('review_template_section_id', $rows->pluck('id'))->orderBy('sort_order')->get()->groupBy('review_template_section_id');
        foreach ($rows as $s) {
            $list = [];
            foreach ($questions[$s->id] ?? [] as $q) {
                $applies = $q->applies_to === null ? [] : array_filter(explode(',', trim((string) $q->applies_to, '{}')));
                if ($applies !== [] && ! in_array('manager', $applies, true)) {
                    continue;
                }
                $list[] = ['id' => (string) $q->id, 'text' => (string) $q->text, 'kind' => (string) $q->kind, 'is_required' => (bool) $q->is_required, 'help_text' => $q->help_text];
            }
            if ($list !== []) {
                $sections[] = ['id' => (string) $s->id, 'title' => (string) $s->title, 'kind' => (string) $s->kind, 'questions' => $list];
            }
        }

        return ['template_id' => $templateId, 'template_name' => $template?->name,
            'scale' => $scale === null ? null : ['min_value' => (string) $scale->min_value, 'max_value' => (string) $scale->max_value,
                'levels' => DB::table('rating_scale_levels')->where('rating_scale_id', $template->rating_scale_id)->orderBy('value')->get()
                    ->map(fn (\stdClass $l): array => ['value' => (string) $l->value, 'label' => (string) $l->label, 'description' => $l->description])->values()->all()],
            'sections' => $sections];
    }

    public function isManager(ProbationReview $review, string $userId): bool
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        if ($person === null) {
            return false;
        }
        $managers = array_filter([$review->manager_employment_id, $this->masterData->managerAt($review->employment_id, LocalDate::string())]);

        return $managers !== [] && DB::table('employments')->whereIn('id', $managers)->where('person_id', $person)->exists();
    }

    public function isHr(string $userId, bool $hasPermission, ProbationReview $review): bool
    {
        if (! $hasPermission) {
            return false;
        }
        $allowed = $this->scope->legalEntityIds($userId, self::MANAGE);
        $entity = DB::table('employments')->where('id', $review->employment_id)->value('legal_entity_id');

        return $allowed === null || in_array($entity, $allowed, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ProbationReview $r, string $userId, bool $canManage, bool $detail): array
    {
        $employment = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $r->employment_id)
            ->first(['e.legal_entity_id', 'e.hire_date', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname']);
        $manager = $r->manager_employment_id === null ? null : DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')
            ->where('e.id', $r->manager_employment_id)->first(['p.first_names', 'p.paternal_surname']);
        $hr = $this->isHr($userId, $canManage, $r);
        $isManager = $this->isManager($r, $userId);
        $actions = array_values(array_filter($this->machine->allowedActions($r->status), fn (string $a): bool => $a === ProbationReviewStateMachine::SUBMIT ? $isManager : $hr));
        $data = [
            'id' => $r->id, 'employment_id' => $r->employment_id, 'onboarding_process_id' => $r->onboarding_process_id,
            'person_name' => $employment === null ? null : trim($employment->first_names.' '.$employment->paternal_surname.' '.($employment->maternal_surname ?? '')),
            'legal_entity_id' => $employment?->legal_entity_id, 'hire_date' => $employment?->hire_date === null ? null : (string) $employment->hire_date,
            'manager_employment_id' => $r->manager_employment_id,
            'manager_name' => $manager === null ? null : trim($manager->first_names.' '.$manager->paternal_surname),
            'probation_ends_on' => $r->probation_ends_on?->toDateString(),
            'days_left' => $r->probation_ends_on === null ? null : (int) LocalDate::today()->diffInDays($r->probation_ends_on, false),
            'status' => $r->status, 'review_template_id' => $r->review_template_id,
            'score' => $r->score === null ? null : (string) $r->score, 'recommendation' => $r->recommendation, 'recommendation_comment' => $r->recommendation_comment,
            'submitted_by_name' => $this->userName($r->submitted_by_user_id), 'submitted_at' => $r->submitted_at?->toIso8601String(),
            'decision' => $r->decision, 'decision_reason' => $r->decision_reason,
            'decided_by_name' => $this->userName($r->decided_by_user_id), 'decided_at' => $r->decided_at?->toIso8601String(),
            'cancellation_reason' => $r->cancellation_reason, 'cancelled_at' => $r->cancelled_at?->toIso8601String(),
            'is_manager' => $isManager, 'allowed_actions' => $actions,
            'created_at' => $r->created_at?->toIso8601String(), 'updated_at' => $r->updated_at?->toIso8601String(),
        ];
        if ($detail) {
            $data['form'] = $this->form($r);
            $data['answers'] = $r->answers ?? [];
        }

        return $data;
    }

    // ---------------------------------------------------------------- Internos

    private function create(\stdClass $row, string $endsOn, string $today): void
    {
        DB::transaction(function () use ($row, $endsOn, $today): void {
            $manager = $this->masterData->managerAt((string) $row->id, $today);
            $process = OnboardingProcess::query()->where('kind', 'onboarding')->where('employment_id', $row->id)->whereIn('status', ['in_progress', 'paused', 'completed'])
                ->orderByDesc('reference_date')->first();
            $templateId = $process?->onboarding_template_id === null ? null
                : DB::table('onboarding_templates')->where('id', $process->onboarding_template_id)->value('probation_review_template_id');
            $managerUsers = $this->usersOfEmployment($manager);
            $review = new ProbationReview;
            $review->forceFill(['tenant_id' => $row->tenant_id, 'employment_id' => $row->id, 'onboarding_process_id' => $process?->id,
                'manager_employment_id' => $manager, 'probation_ends_on' => $endsOn, 'review_template_id' => $templateId, 'status' => 'pending'])->save();
            if ($process instanceof OnboardingProcess && in_array($process->status, ['in_progress', 'paused'], true)) {
                $task = new OnboardingTask;
                $task->forceFill(['tenant_id' => $row->tenant_id, 'onboarding_process_id' => $process->id, 'title' => (string) trans('onboarding.probation.task_title'),
                    'task_kind' => 'probation_review', 'assignee_kind' => 'manager', 'assignee_user_id' => $managerUsers[0] ?? null,
                    'due_on' => $endsOn, 'status' => 'pending', 'is_required' => true, 'subject_type' => 'probation_review', 'subject_id' => $review->id,
                    'sort_order' => 900])->save();
                $review->forceFill(['onboarding_task_id' => $task->id])->save();
                $this->processes->refreshProgress($process);
            }
            $this->outbox->record(DomainEventTypes::PROBATION_REVIEW_REQUESTED, 'probation_review', $review->id, [
                'probation_review_id' => $review->id, 'employment_id' => (string) $row->id, 'probation_ends_on' => $endsOn,
            ]);
            // Sin jefe vigente el aviso va a RRHH, que asigna o decide.
            $this->notifier->notify('onboarding.probation_review', $managerUsers !== [] ? $managerUsers : $this->hrUsers(),
                ['employee' => $this->employeeName($review), 'ends_on' => $endsOn], 'probation_review', $review->id);
        });
    }

    /**
     * @param  Builder<ProbationReview>  $query
     */
    private function scoped(Builder $query, string $userId, bool $hr): void
    {
        $allowed = $hr ? $this->scope->legalEntityIds($userId, self::VIEW) : [];
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        $own = $person === null ? [] : DB::table('employments')->where('person_id', $person)->pluck('id')->all();
        $query->where(function ($q) use ($allowed, $own, $hr): void {
            if ($hr && $allowed === null) {
                $q->whereRaw('true');

                return;
            }
            $q->whereIn('manager_employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own);
            if ($hr && $allowed !== []) {
                $q->orWhereIn('employment_id', DB::table('employments')->whereIn('legal_entity_id', $allowed)->select('id'));
            }
        });
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array{0: list<array{question_id: string, value: mixed}>, 1: string|null}
     */
    private function validatedAnswers(array $form, mixed $answers): array
    {
        if (! is_array($answers)) {
            throw ValidationException::withMessages(['answers' => [(string) trans('onboarding.probation.answers_invalid')]]);
        }
        $byId = [];
        foreach ($answers as $a) {
            if (is_array($a) && is_string($a['question_id'] ?? null)) {
                $byId[$a['question_id']] = $a['value'] ?? null;
            }
        }
        $min = $form['scale'] === null ? null : (float) $form['scale']['min_value'];
        $max = $form['scale'] === null ? null : (float) $form['scale']['max_value'];
        $out = [];
        $ratings = [];
        $errors = [];
        foreach ($form['sections'] as $s) {
            foreach ($s['questions'] as $q) {
                $value = $byId[$q['id']] ?? null;
                if ($value === null || $value === '') {
                    if ($q['is_required']) {
                        $errors['answers.'.$q['id']] = [(string) trans('onboarding.probation.answer_required')];
                    }

                    continue;
                }
                if ($q['kind'] === 'rating') {
                    if (! is_numeric($value) || ! is_finite((float) $value) || ($min !== null && (float) $value < $min) || ($max !== null && (float) $value > $max)) {
                        $errors['answers.'.$q['id']] = [(string) trans('onboarding.probation.answer_out_of_scale')];

                        continue;
                    }
                    $ratings[] = trim((string) $value);
                } elseif (! is_string($value) || mb_strlen($value) > 4000) {
                    $errors['answers.'.$q['id']] = [(string) trans('onboarding.probation.answers_invalid')];

                    continue;
                }
                $out[] = ['question_id' => $q['id'], 'value' => $value];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $score = null;
        if ($ratings !== []) {
            $sum = BigDecimal::zero();
            foreach ($ratings as $v) {
                $sum = $sum->plus($v);
            }
            $score = (string) $sum->dividedBy(count($ratings), 3, RoundingMode::DOWN);
        }

        return [$out, $score];
    }

    private function completeTask(ProbationReview $review, string $userId): void
    {
        $task = $review->onboarding_task_id === null ? null : OnboardingTask::query()->whereKey($review->onboarding_task_id)->first();
        if ($task instanceof OnboardingTask && in_array($task->status, ['pending', 'in_progress', 'blocked'], true)) {
            $task->forceFill(['status' => 'done', 'completed_at' => now(), 'completed_by_user_id' => $userId])->save();
            $this->refreshProgress($task);
        }
    }

    private function refreshProgress(OnboardingTask $task): void
    {
        $process = OnboardingProcess::query()->whereKey($task->onboarding_process_id)->first();
        if ($process instanceof OnboardingProcess) {
            $this->processes->refreshProgress($process);
        }
    }

    private function anticipation(string $legalEntityId): int
    {
        $value = $this->parameters->value('onboarding.evaluacion_prueba_anticipacion_dias', $legalEntityId);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : 15;
    }

    /**
     * @return list<string>
     */
    private function usersOfEmployment(?string $employmentId): array
    {
        if ($employmentId === null) {
            return [];
        }
        $person = DB::table('employments')->where('id', $employmentId)->value('person_id');

        return $person === null ? [] : array_values(DB::table('users')->where('person_id', $person)->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * @return list<string>
     */
    private function hrUsers(): array
    {
        $role = DB::table('roles')->where('system_role_code', 'rrhh')->value('id');

        return $role === null ? [] : array_values($this->notifier->usersWithRole((string) $role));
    }

    private function employeeName(ProbationReview $review): string
    {
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $review->employment_id)->first(['p.first_names', 'p.paternal_surname']);

        return $p === null ? '' : trim($p->first_names.' '.$p->paternal_surname);
    }

    private function userName(?string $userId): ?string
    {
        return $userId === null ? null : DB::table('users')->where('id', $userId)->value('display_name');
    }
}
