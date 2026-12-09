<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ENT-3 · Evaluación del candidato por los entrevistadores.
 *
 * - Cada entrevistador de la entrevista completa su formulario por su cuenta (también desde el celular): calificación
 *   por criterio dentro de la escala, comentario y su recomendación. Enviada, no se cambia.
 * - RN-ENT-01 · Un entrevistador no ve las evaluaciones de los demás hasta enviar la suya.
 * - La consolidación (promedio y dispersión por criterio, promedio ponderado y recomendaciones) se muestra cuando todos
 *   los entrevistadores enviaron su evaluación.
 * - RN-ENT-09 · La recomendación la registra siempre una persona; la IA puede sugerir preguntas, nunca evalúa.
 */
final class Scorecards
{
    public const RECOMMENDATIONS = ['strong_no', 'no', 'neutral', 'yes', 'strong_yes'];

    public function __construct(
        private readonly Interviews $interviews,
        private readonly ScorecardTemplates $templates,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function submit(array $input, string $userId): array
    {
        $interviewId = is_string($input['interview_id'] ?? null) ? (string) $input['interview_id'] : '';
        $interview = $this->interviews->find($interviewId);
        if (! in_array((string) $interview->status, ['scheduled', 'completed'], true)) {
            throw new AyniException('interview_not_evaluable', 422, (string) trans('interviews.not_evaluable'));
        }
        if (CarbonImmutable::parse((string) $interview->scheduled_start)->isFuture()) {
            throw new AyniException('interview_not_started', 422, (string) trans('interviews.not_started'));
        }
        if (! $this->isInterviewer($interviewId, $userId)) {
            throw new AyniException('not_an_interviewer', 403, (string) trans('interviews.not_an_interviewer'));
        }
        if (DB::table('interview_scorecards')->where('interview_id', $interviewId)->where('interviewer_user_id', $userId)->whereNotNull('submitted_at')->exists()) {
            throw new AyniException('already_submitted', 409, (string) trans('interviews.already_submitted'));
        }
        [$ratings, $recommendation, $comments, $overall] = $this->validated($input, $interview);

        return DB::transaction(function () use ($interviewId, $userId, $ratings, $recommendation, $comments, $overall): array {
            DB::table('interview_scorecards')->where('interview_id', $interviewId)->where('interviewer_user_id', $userId)->whereNull('submitted_at')->delete();
            $id = (string) DB::table('interview_scorecards')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'interview_id' => $interviewId,
                'interviewer_user_id' => $userId, 'overall_recommendation' => $recommendation, 'overall_score' => $overall, 'comments' => $comments,
                'submitted_at' => now()]);
            foreach ($ratings as $criterionId => [$rating, $comment]) {
                DB::table('interview_scorecard_ratings')->insert(['tenant_id' => TenancyScope::requireTenant(), 'interview_scorecard_id' => $id,
                    'scorecard_template_criterion_id' => $criterionId, 'rating' => $rating, 'comment' => $comment]);
            }
            $this->audit->record('scorecard.submitted', 'interview_scorecard', $id, null, ['interview_id' => $interviewId, 'recommendation' => $recommendation]);
            $this->outbox->record(DomainEventTypes::SCORECARD_SUBMITTED, 'interview_scorecard', $id, ['scorecard_id' => $id, 'interview_id' => $interviewId]);

            return $this->present($this->find($id));
        });
    }

    /**
     * Evaluaciones de una entrevista que puede ver este usuario (RN-ENT-01).
     *
     * @return array{data: list<array<string, mixed>>, hidden: bool}
     */
    public function forInterview(string $interviewId, string $viewerId): array
    {
        $this->interviews->find($interviewId);
        $hidden = $this->mustWait($interviewId, $viewerId);
        $q = DB::table('interview_scorecards')->where('interview_id', $interviewId)->whereNotNull('submitted_at')->orderBy('submitted_at');
        if ($hidden) {
            $q->where('interviewer_user_id', $viewerId);
        }

        return ['data' => array_values($q->get()->map(fn ($s) => $this->present($s))->all()), 'hidden' => $hidden];
    }

    /** RN-ENT-01: el entrevistador que aún no envió la suya no ve las de los demás. */
    public function mustWait(string $interviewId, string $viewerId): bool
    {
        return $this->isInterviewer($interviewId, $viewerId)
            && ! DB::table('interview_scorecards')->where('interview_id', $interviewId)->where('interviewer_user_id', $viewerId)->whereNotNull('submitted_at')->exists();
    }

    /**
     * Consolidación por criterio: promedio y dispersión (desviación estándar), mínimo y máximo; promedio general y
     * recomendaciones. Solo cuando todos los entrevistadores enviaron su evaluación.
     *
     * @return array<string, mixed>
     */
    public function consolidation(string $interviewId, string $viewerId): array
    {
        $interview = $this->interviews->find($interviewId);
        $interviewers = DB::table('interview_participants')->where('interview_id', $interviewId)->where('role', '!=', 'observer')->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        $submitted = DB::table('interview_scorecards')->where('interview_id', $interviewId)->whereNotNull('submitted_at')->get();
        $pending = array_values(array_diff($interviewers, $submitted->pluck('interviewer_user_id')->map(fn ($v) => (string) $v)->all()));
        $base = ['interview_id' => $interviewId, 'interviewers' => count($interviewers), 'submitted' => $submitted->count(), 'pending_user_ids' => $pending];
        if ($pending !== [] || $submitted->isEmpty() || $this->mustWait($interviewId, $viewerId)) {
            return $base + ['complete' => false, 'criteria' => [], 'overall' => null, 'recommendations' => []];
        }
        $criteria = $interview->scorecard_template_id === null ? [] : $this->templates->criteria((string) $interview->scorecard_template_id);
        $ratings = DB::table('interview_scorecard_ratings')->whereIn('interview_scorecard_id', $submitted->pluck('id'))->get()->groupBy('scorecard_template_criterion_id');
        $rows = [];
        foreach ($criteria as $c) {
            $values = array_values($ratings->get($c['id'], collect())->pluck('rating')->map(fn ($v) => (string) $v)->all());
            $rows[] = ['criterion_id' => $c['id'], 'name' => $c['name'], 'competency_id' => $c['competency_id'], 'weight' => $c['weight']] + self::stats($values);
        }
        $recs = array_fill_keys(self::RECOMMENDATIONS, 0);
        foreach ($submitted as $s) {
            if ($s->overall_recommendation !== null) {
                $recs[(string) $s->overall_recommendation]++;
            }
        }

        return $base + ['complete' => true, 'criteria' => $rows,
            'overall' => self::stats(array_values($submitted->pluck('overall_score')->filter(fn ($v) => $v !== null)->map(fn ($v) => (string) $v)->all())),
            'recommendations' => $recs];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $s): array
    {
        $name = DB::table('users')->where('id', $s->interviewer_user_id)->value('display_name');

        return ['id' => (string) $s->id, 'interview_id' => (string) $s->interview_id, 'interviewer_id' => (string) $s->interviewer_user_id,
            'interviewer_name' => $name === null ? null : (string) $name, 'recommendation' => $s->overall_recommendation,
            'overall_score' => $s->overall_score === null ? null : (string) BigDecimal::of((string) $s->overall_score)->toScale(2),
            'notes' => $s->comments, 'submitted_at' => $s->submitted_at === null ? null : CarbonImmutable::parse((string) $s->submitted_at)->toIso8601String(),
            'ratings' => DB::table('interview_scorecard_ratings')->where('interview_scorecard_id', $s->id)->get(['scorecard_template_criterion_id', 'rating', 'comment'])
                ->map(fn ($r) => ['criterion_id' => (string) $r->scorecard_template_criterion_id, 'rating' => (string) BigDecimal::of((string) $r->rating)->toScale(2),
                    'comment' => $r->comment])->values()->all()];
    }

    public function find(string $id): \stdClass
    {
        $s = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('interview_scorecards')->where('id', $id)->first() : null;
        if ($s === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $s;
    }

    public function isInterviewer(string $interviewId, string $userId): bool
    {
        return DB::table('interview_participants')->where('interview_id', $interviewId)->where('user_id', $userId)->where('role', '!=', 'observer')->exists();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: array<string, array{0: string, 1: string|null}>, 1: string, 2: string|null, 3: string|null}
     */
    private function validated(array $input, \stdClass $interview): array
    {
        $errors = [];
        $recommendation = $input['recommendation'] ?? null;
        if (! is_string($recommendation) || ! in_array($recommendation, self::RECOMMENDATIONS, true)) {
            $errors['recommendation'] = [(string) trans('interviews.recommendation_required')];
        }
        $comments = $input['notes'] ?? ($input['comments'] ?? null);
        if ($comments !== null && (! is_string($comments) || mb_strlen($comments) > 5000)) {
            $errors['notes'] = [(string) trans('validation.string', ['attribute' => 'notes'])];
        }
        $template = $interview->scorecard_template_id === null ? null : $this->templates->find((string) $interview->scorecard_template_id);
        $criteria = $template === null ? [] : $this->templates->criteria((string) $template->id);
        $given = [];
        foreach ((array) ($input['ratings'] ?? []) as $r) {
            if (is_array($r) && is_string($r['criterion_id'] ?? null)) {
                $given[(string) $r['criterion_id']] = $r;
            }
        }
        $ratings = [];
        $weighted = BigDecimal::zero();
        $weights = BigDecimal::zero();
        foreach ($criteria as $c) {
            $r = $given[$c['id']] ?? null;
            $value = $r['rating'] ?? null;
            if (! is_numeric($value) || (float) $value < (int) $template->scale_min || (float) $value > (int) $template->scale_max) {
                $errors['ratings.'.$c['id']] = [(string) trans('interviews.rating_out_of_scale', ['min' => (int) $template->scale_min, 'max' => (int) $template->scale_max])];

                continue;
            }
            $ratings[$c['id']] = [(string) $value, is_string($r['comment'] ?? null) ? mb_substr((string) $r['comment'], 0, 2000) : null];
            $w = BigDecimal::of($c['weight'] ?? '1');
            $weighted = $weighted->plus(BigDecimal::of((string) $value)->multipliedBy($w));
            $weights = $weights->plus($w);
        }
        $unknown = array_diff(array_keys($given), array_column($criteria, 'id'));
        if ($unknown !== []) {
            $errors['ratings'] = [(string) trans('interviews.unknown_criteria')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $overall = $weights->isZero() ? null : (string) $weighted->dividedBy($weights, 2, RoundingMode::HALF_UP);

        /** @var string $recommendation */
        return [$ratings, $recommendation, is_string($comments) ? $comments : null, $overall];
    }

    /**
     * @param  list<string>  $values
     * @return array{count: int, average: string|null, std_dev: string|null, min: string|null, max: string|null}
     */
    private static function stats(array $values): array
    {
        $n = count($values);
        if ($n === 0) {
            return ['count' => 0, 'average' => null, 'std_dev' => null, 'min' => null, 'max' => null];
        }
        $sum = BigDecimal::zero();
        foreach ($values as $v) {
            $sum = $sum->plus(BigDecimal::of($v));
        }
        $mean = $sum->dividedBy($n, 6, RoundingMode::HALF_UP);
        $sq = BigDecimal::zero();
        foreach ($values as $v) {
            $d = BigDecimal::of($v)->minus($mean);
            $sq = $sq->plus($d->multipliedBy($d));
        }
        // Dispersión: desviación estándar de la población de evaluadores.
        $std = $sq->dividedBy($n, 6, RoundingMode::HALF_UP)->sqrt(6);
        $sorted = $values;
        usort($sorted, fn ($a, $b) => BigDecimal::of($a)->compareTo(BigDecimal::of($b)));

        return ['count' => $n, 'average' => (string) $mean->toScale(2, RoundingMode::HALF_UP), 'std_dev' => (string) $std->toScale(2, RoundingMode::HALF_UP),
            'min' => (string) BigDecimal::of($sorted[0])->toScale(2), 'max' => (string) BigDecimal::of($sorted[$n - 1])->toScale(2)];
    }
}
