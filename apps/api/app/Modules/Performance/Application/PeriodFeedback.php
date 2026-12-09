<?php

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Infrastructure\Models\OneOnOneItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * FBK-4 · Feedback y compromisos de 1:1 del periodo evaluado, de solo lectura, para quien evalúa.
 *
 * - El periodo es el de la campaña (period_start a period_end).
 * - Feedback según su visibilidad (RN-FBK-02): el jefe que evalúa ve el compartido con el jefe; en la autoevaluación,
 *   el evaluado ve el que recibió. Pares, reportes y otros evaluadores no ven feedback ajeno. Nunca se expone el
 *   feedback privado de su autor ni el autor de un feedback anónimo.
 * - Compromisos de las reuniones 1:1 del evaluado con ese jefe (o, en la autoevaluación, con sus jefes) creados en el
 *   periodo; los privados nunca se exponen (RN-FBK-01).
 */
final class PeriodFeedback
{
    public function __construct(private readonly ContinuousFeedback $feedback) {}

    /**
     * @return array{period_start: string, period_end: string, feedback: list<array<string, mixed>>, commitments: list<array<string, mixed>>}|null
     */
    public function forReview(\stdClass $r, string $userId): ?array
    {
        $cycle = DB::table('performance_cycles')->where('id', $r->cycle_id)->first(['period_start', 'period_end']);
        if ($cycle === null) {
            return null;
        }
        $from = (string) $cycle->period_start;
        $to = (string) $cycle->period_end;
        $evaluee = (string) $r->evaluee_employment_id;
        $isManager = $r->relationship === 'manager';
        $isSelf = $r->relationship === 'self';
        $feedback = ($isManager || $isSelf) ? $this->feedback->forReview($evaluee, $userId, $isManager, $isSelf, $from, $to) : [];

        $series = DB::table('one_on_one_series')->whereNull('deleted_at')->where('report_employment_id', $evaluee);
        if ($isManager) {
            $series->where('manager_employment_id', (string) $r->reviewer_employment_id);
        } elseif (! $isSelf) {
            $series->whereRaw('false');
        }
        $commitments = array_values(OneOnOneItem::query()->where('kind', 'commitment')->where('is_private', false)
            ->whereIn('one_on_one_meeting_id', DB::table('one_on_one_meetings')->whereIn('one_on_one_series_id', $series->select('id'))->select('id'))
            ->whereBetween('created_at', [CarbonImmutable::parse($from)->startOfDay(), CarbonImmutable::parse($to)->endOfDay()])
            ->orderBy('due_on')->get()
            ->map(fn (OneOnOneItem $i): array => ['id' => $i->id, 'content' => $i->content, 'due_on' => $i->due_on?->toDateString(), 'status' => $i->status,
                'completed_at' => $i->completed_at?->toIso8601String()])->all());

        return ['period_start' => $from, 'period_end' => $to, 'feedback' => $feedback, 'commitments' => $commitments];
    }
}
