<?php

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Domain\ResultCalculator;
use App\Shared\Audit\AuditLogger;
use App\Shared\Documents\DocumentArchive;
use App\Shared\Documents\SimplePdf;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DES-4 · DES-6 · Resultados, publicación y devolución.
 *
 * - Al pasar a calibración se calcula el resultado de cada evaluado con los pesos de la campaña (RN-DES-04) y se guarda
 *   con su desglose por tipo de evaluador, competencia y sección (campo sensible).
 * - Publicar hace visibles los resultados al jefe y al evaluado (RN-DES-06), genera el informe individual en PDF y lo
 *   deja en el legajo, y avisa al evaluado.
 * - El informe muestra pares y subordinados agregados (RN-DES-02): con menos respuestas que el mínimo se juntan con
 *   «otros» o se omiten; los comentarios de esos tipos tampoco se muestran por debajo del mínimo, y nunca con nombre.
 * - El jefe (o RRHH) registra la reunión de devolución y el evaluado da su acuse con un comentario opcional.
 * - El resultado queda en la pestaña de desempeño de la ficha. Leer resultados ajenos exige
 *   performance.reviews.results.view y queda en el registro de accesos (regla 7).
 * - RN-DES-09: el resultado es un insumo para 9-box, compensación y sucesión; nada se decide de forma automática.
 */
final class ReviewResults
{
    public function __construct(
        private readonly ResultCalculator $calculator,
        private readonly ReviewForms $forms,
        private readonly ReviewAccess $access,
        private readonly DocumentArchive $archive,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly GoalAttainment $goals,
    ) {}

    /**
     * Calcula y guarda el resultado de cada evaluado de la campaña.
     */
    public function calculateCycle(string $cycleId): void
    {
        $c = DB::table('performance_cycles')->where('id', $cycleId)->first();
        if ($c === null) {
            return;
        }
        foreach (DB::table('performance_cycle_participants')->where('performance_cycle_id', $cycleId)->where('status', '!=', 'excluded')->get() as $p) {
            $r = $this->compute($c, $p);
            DB::table('performance_cycle_participants')->where('id', $p->id)->update(['final_score' => $r['score'], 'final_rating_label' => $r['label'],
                'result_breakdown' => json_encode($r), 'status' => 'completed']);
        }
    }

    /**
     * Publica los resultados de la campaña: evaluaciones publicadas, informe en el legajo y aviso al evaluado.
     */
    public function publish(\stdClass $cycle, ?string $userId): int
    {
        $participants = DB::table('performance_cycle_participants')->where('performance_cycle_id', $cycle->id)->where('status', '!=', 'excluded')->get();
        $ids = $participants->pluck('id');
        DB::table('reviews')->whereIn('performance_cycle_participant_id', $ids)->whereIn('status', ['submitted', 'calibrated'])->update(['status' => 'published']);
        foreach ($participants as $p) {
            $doc = $this->report($cycle, $p, $userId);
            DB::table('performance_cycle_participants')->where('id', $p->id)->update(['results_published_at' => now(), 'report_document_id' => $doc]);
            $user = $this->access->userOf((string) $p->employment_id);
            if ($user !== null) {
                $this->notifier->notify('performance.results_published', [$user], ['cycle' => (string) $cycle->name], 'performance_cycle', (string) $cycle->id);
            }
        }

        return $participants->count();
    }

    /**
     * Resultados de un evaluado: el propio, ya publicado; los ajenos, con permiso y alcance (queda en el registro).
     *
     * @return array<string, mixed>
     */
    public function results(\stdClass $p, string $userId): array
    {
        $own = $this->access->isEvaluee($userId, $p);
        if ($own && $p->results_published_at === null) {
            // RN-DES-06 · Sin publicar, el evaluado no ve resultados.
            throw new AyniException('results_not_published', 409, (string) trans('performance.results.not_published'));
        }
        if (! $own && ! $this->access->seesResults($userId, $p)) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        if (! $own) {
            DB::table('data_access_logs')->insert(['tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => 'api', 'data_category' => 'other',
                'subject_person_id' => DB::table('employments')->where('id', $p->employment_id)->value('person_id'), 'entity_type' => 'ReviewCycleParticipant',
                'entity_id' => $p->id, 'fields' => '{final_score,calibrated_score,result_breakdown,comments}', 'ip' => request()->ip(), 'occurred_at' => now()->format('Y-m-d H:i:s.uP')]);
        }

        return $this->view($p);
    }

    /**
     * Pestaña de desempeño de la ficha: resultados publicados de la relación laboral.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forEmployment(string $employmentId, string $userId): array
    {
        $own = in_array($employmentId, $this->access->employmentIdsOf($userId), true);
        if (! $own && ! $this->access->inScope($userId, 'performance.reviews.results.view', $employmentId)) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $rows = DB::table('performance_cycle_participants as p')->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')->whereNull('c.deleted_at')
            ->where('p.employment_id', $employmentId)->whereNotNull('p.results_published_at')->orderByDesc('c.period_end')
            ->get(['p.*', 'c.name as cycle_name', 'c.kind', 'c.period_start', 'c.period_end']);
        if (! $own && $rows->isNotEmpty()) {
            DB::table('data_access_logs')->insert(['tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => 'api', 'data_category' => 'other',
                'subject_person_id' => DB::table('employments')->where('id', $employmentId)->value('person_id'), 'entity_type' => 'PerformanceResults',
                'entity_id' => null, 'fields' => '{final_score,calibrated_score,rating_label}', 'ip' => request()->ip(), 'occurred_at' => now()->format('Y-m-d H:i:s.uP')]);
        }

        return $rows->map(fn (\stdClass $r): array => ['participant_id' => (string) $r->id, 'cycle_id' => (string) $r->performance_cycle_id, 'cycle_name' => (string) $r->cycle_name,
            'kind' => (string) $r->kind, 'period_start' => (string) $r->period_start, 'period_end' => (string) $r->period_end,
            'score' => $this->dec($r->calibrated_score ?? $r->final_score), 'rating_label' => $r->calibrated_rating_label ?? $r->final_rating_label,
            'calibrated' => $r->calibrated_score !== null, 'feedback_held_at' => $this->ts($r->feedback_held_at), 'acknowledged_at' => $this->ts($r->acknowledged_at),
            'report_document_id' => $r->report_document_id])->all();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function feedbackMeeting(\stdClass $p, array $input, string $userId): void
    {
        if (! $this->access->isManagerOf($userId, $p) && ! $this->access->administers($userId, $p)) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $status = DB::table('performance_cycles')->where('id', $p->performance_cycle_id)->value('status');
        if ($status !== 'results_published') {
            throw new InvalidTransitionException((string) $status, []);
        }
        $held = $input['held_at'] ?? null;
        if (! is_string($held) || strtotime($held) === false || CarbonImmutable::parse($held)->gt(now()->addDay())) {
            throw ValidationException::withMessages(['held_at' => [(string) trans('validation.date', ['attribute' => 'held_at'])]]);
        }
        $notes = is_string($input['notes'] ?? null) ? trim((string) $input['notes']) : null;
        DB::table('performance_cycle_participants')->where('id', $p->id)->update(['feedback_held_at' => CarbonImmutable::parse($held), 'feedback_notes' => $notes,
            'feedback_by_user_id' => $userId]);
        $this->audit->record('performance_cycle_participant.feedback_meeting', 'performance_cycle_participant', (string) $p->id, null, ['held_at' => $held]);
    }

    /**
     * El evaluado da acuse de sus resultados publicados (comentario opcional).
     *
     * @param  array<string, mixed>  $input
     */
    public function acknowledge(\stdClass $p, array $input, string $userId): void
    {
        if (! $this->access->isEvaluee($userId, $p)) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $status = DB::table('performance_cycles')->where('id', $p->performance_cycle_id)->value('status');
        if ($p->results_published_at === null || $p->acknowledged_at !== null || ! in_array($status, ['results_published', 'closed'], true)) {
            throw new InvalidTransitionException($p->acknowledged_at !== null ? 'acknowledged' : (string) $status, []);
        }
        $comment = is_string($input['comment'] ?? null) ? trim((string) $input['comment']) : null;
        DB::transaction(function () use ($p, $comment): void {
            DB::table('performance_cycle_participants')->where('id', $p->id)->update(['acknowledged_at' => now(), 'acknowledgement_comment' => $comment === '' ? null : $comment]);
            DB::table('reviews')->where('performance_cycle_participant_id', $p->id)->where('status', 'published')->update(['status' => 'acknowledged']);
            $this->audit->record('performance_cycle_participant.acknowledged', 'performance_cycle_participant', (string) $p->id, null, ['acknowledged' => true]);
            $this->outbox->record(DomainEventTypes::REVIEW_ACKNOWLEDGED, 'performance_cycle_participant', (string) $p->id,
                ['participant_id' => (string) $p->id, 'cycle_id' => (string) $p->performance_cycle_id]);
        });
    }

    /**
     * Resultado para mostrar: puntaje (calibrado si lo hubo), desglose con nombres de competencias y comentarios
     * agregados según anonimato.
     *
     * @return array<string, mixed>
     */
    public function view(\stdClass $p): array
    {
        $c = DB::table('performance_cycles')->where('id', $p->performance_cycle_id)->first();
        $b = $p->result_breakdown === null ? null : json_decode((string) $p->result_breakdown, true);
        $names = DB::table('competencies')->whereIn('id', array_column($b['by_competency'] ?? [], 'competency_id'))->pluck('name', 'id');
        $sections = DB::table('review_template_sections')->whereIn('id', array_column($b['by_section'] ?? [], 'section_id'))->pluck('title', 'id');
        $min = (int) ($c->min_anonymous_responses ?? 3);
        $comments = DB::table('review_answers as a')->join('reviews as r', 'r.id', '=', 'a.review_id')
            ->where('r.performance_cycle_participant_id', $p->id)->whereIn('r.status', ['submitted', 'calibrated', 'published', 'acknowledged'])
            ->whereNotNull('a.comment')->where('a.comment', '!=', '')->get(['r.relationship', 'a.comment']);
        $overall = DB::table('reviews')->where('performance_cycle_participant_id', $p->id)->whereIn('status', ['submitted', 'calibrated', 'published', 'acknowledged'])
            ->whereNotNull('overall_comment')->where('overall_comment', '!=', '')->get(['relationship', 'overall_comment as comment']);
        $all = $comments->concat($overall)->groupBy('relationship');
        $counts = DB::table('reviews')->where('performance_cycle_participant_id', $p->id)->whereIn('status', ['submitted', 'calibrated', 'published', 'acknowledged'])
            ->groupBy('relationship')->selectRaw('relationship, count(*) AS n')->pluck('n', 'relationship');
        $byRel = [];
        foreach ($all as $rel => $items) {
            if (in_array($rel, ResultCalculator::ANONYMOUS_RELATIONSHIPS, true) && (int) ($counts[$rel] ?? 0) < $min) {
                continue;
            }
            $list = $items->pluck('comment')->map(fn ($v): string => (string) $v)->all();
            sort($list);
            $byRel[] = ['relationship' => (string) $rel, 'comments' => $list];
        }

        return [
            'participant_id' => (string) $p->id, 'cycle_id' => (string) $p->performance_cycle_id, 'cycle_name' => $c?->name, 'kind' => $c?->kind,
            'period_start' => $c?->period_start, 'period_end' => $c?->period_end, 'person_name' => $this->access->nameOf((string) $p->employment_id),
            'final_score' => $this->dec($p->final_score), 'final_rating_label' => $p->final_rating_label,
            'calibrated_score' => $this->dec($p->calibrated_score), 'calibrated_rating_label' => $p->calibrated_rating_label,
            'score' => $this->dec($p->calibrated_score ?? $p->final_score), 'rating_label' => $p->calibrated_rating_label ?? $p->final_rating_label,
            'by_relationship' => $b['by_relationship'] ?? [], 'hidden_relationships' => $b['hidden'] ?? [],
            'by_competency' => array_map(fn (array $x): array => $x + ['name' => $names[$x['competency_id']] ?? null], $b['by_competency'] ?? []),
            'by_section' => array_map(fn (array $x): array => $x + ['title' => $sections[$x['section_id']] ?? null], $b['by_section'] ?? []),
            'comments' => $byRel, 'min_anonymous_responses' => $min,
            'results_published_at' => $this->ts($p->results_published_at), 'feedback_held_at' => $this->ts($p->feedback_held_at),
            'feedback_notes' => $p->feedback_notes, 'acknowledged_at' => $this->ts($p->acknowledged_at), 'acknowledgement_comment' => $p->acknowledgement_comment,
            'report_document_id' => $p->report_document_id,
            'explanation' => (string) trans('performance.results.explanation', ['min' => $min]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function compute(\stdClass $c, \stdClass $p): array
    {
        $templateId = (string) ($p->review_template_id ?? $c->review_template_id);
        $sections = array_map(fn (array $s): array => ['id' => $s['id'], 'kind' => $s['kind'], 'weight' => $s['weight']], $this->forms->sectionsOf($templateId));
        $reviews = DB::table('reviews')->where('performance_cycle_participant_id', $p->id)->whereIn('status', ['submitted', 'calibrated', 'published', 'acknowledged'])->get();
        $answers = DB::table('review_answers')->whereIn('review_id', $reviews->pluck('id'))->get()->groupBy('review_id');
        // OKR-5 · La sección de objetivos se califica con el cumplimiento del evaluado (igual para cada evaluación).
        $goalAnswers = $this->goals->answers($sections, (string) $p->id, $templateId);
        $input = $reviews->map(fn (\stdClass $r): array => ['relationship' => (string) $r->relationship, 'answers' => array_merge(($answers[$r->id] ?? collect())
            ->map(fn (\stdClass $a): array => ['section_id' => $a->review_template_section_id, 'competency_id' => $a->competency_id, 'rating' => $a->rating])->all(), $goalAnswers)])->all();
        $scale = DB::table('review_templates')->where('id', $templateId)->value('rating_scale_id');

        return $this->calculator->calculate($sections, $input, ['self' => $c->self_weight, 'manager' => $c->manager_weight, 'peer' => $c->peer_weight,
            'direct_report' => $c->report_weight, 'other' => $c->other_weight], (int) $c->min_anonymous_responses, $this->forms->levelsOf($scale === null ? null : (string) $scale));
    }

    /**
     * Informe individual en PDF en el legajo, visible para el colaborador.
     */
    private function report(\stdClass $cycle, \stdClass $p, ?string $userId): ?string
    {
        $fresh = DB::table('performance_cycle_participants')->where('id', $p->id)->first();
        if ($fresh === null) {
            return null;
        }
        $v = $this->view($fresh);
        $lines = [(string) trans('performance.report.person', ['name' => $v['person_name'] ?? '']), (string) trans('performance.report.cycle', ['name' => $cycle->name,
            'from' => $cycle->period_start, 'to' => $cycle->period_end]), '', (string) trans('performance.report.score', ['score' => $v['score'] ?? '—', 'label' => $v['rating_label'] ?? '—']), ''];
        $lines[] = (string) trans('performance.report.by_relationship');
        foreach ($v['by_relationship'] as $r) {
            $lines[] = '  '.trans('performance.relationships.'.$r['relationship']).': '.($r['score'] ?? '—').' ('.$r['responses'].')';
        }
        if ($v['by_competency'] !== []) {
            $lines[] = '';
            $lines[] = (string) trans('performance.report.by_competency');
            foreach ($v['by_competency'] as $r) {
                $lines[] = '  '.($r['name'] ?? '').': '.($r['score'] ?? '—');
            }
        }
        $lines[] = '';
        $lines[] = (string) trans('performance.results.explanation', ['min' => $v['min_anonymous_responses']]);
        $employment = DB::table('employments')->where('id', $p->employment_id)->first(['person_id', 'legal_entity_id']);
        $title = (string) trans('performance.report.title', ['cycle' => $cycle->name]);

        return $this->archive->create([
            'category_id' => $this->archive->category('performance_reviews', (string) trans('performance.report.category'), 'performance.reviews.results.view'),
            'title' => $title, 'employment_id' => (string) $p->employment_id, 'person_id' => $employment?->person_id, 'legal_entity_id' => $employment?->legal_entity_id,
            'subject_type' => 'performance_cycle_participant', 'subject_id' => (string) $p->id, 'source' => 'generated', 'status' => 'active',
            'issued_on' => LocalDate::string(), 'classification' => 'confidential', 'visible_to_employee' => true,
        ], SimplePdf::render($title, implode("\n", $lines)), 'evaluacion-desempeno.pdf', 'application/pdf', $userId);
    }

    private function dec(mixed $v): ?string
    {
        return $v === null ? null : (string) $v;
    }

    private function ts(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
