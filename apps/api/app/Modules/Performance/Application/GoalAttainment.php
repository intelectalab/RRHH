<?php

namespace App\Modules\Performance\Application;

use Illuminate\Support\Facades\DB;

/**
 * OKR-5 · Cumplimiento de objetivos del periodo para la evaluación de desempeño.
 *
 * - Se leen los objetivos individuales del evaluado del ciclo de objetivos de la campaña (o, sin ciclo, los que se
 *   cruzan con el periodo evaluado), aprobados: activos, en riesgo, logrados, no logrados o cerrados. No se redigitan.
 * - Cumplimiento de cada objetivo: su calificación de cierre si la tiene, o su avance (RN-OKR-01). El de la sección
 *   es el promedio ponderado por el peso de cada objetivo (sin pesos, todos valen igual), tope 100.
 * - Ese porcentaje se lleva a la escala del formulario: mínimo + (máximo − mínimo) × cumplimiento / 100. Es la nota de
 *   la sección «objetivos» en cada evaluación, con el peso que le da el formulario de la campaña.
 * - Mientras la campaña está abierta el dato es vivo; al cerrarla queda congelado en el evaluado (goals_snapshot).
 *
 * Es aritmética de porcentajes y calificaciones (no montos): dos decimales para el cumplimiento y tres para la nota.
 */
final class GoalAttainment
{
    public const VISIBLE_STATUSES = ['active', 'at_risk', 'achieved', 'missed', 'closed'];

    /**
     * Cumplimiento vigente o congelado de un evaluado.
     *
     * @return array{goals: list<array<string, mixed>>, attainment_pct: string|null, goal_cycle_id: string|null, frozen_at: string|null}
     */
    public function forParticipant(string $participantId): array
    {
        $p = DB::table('performance_cycle_participants as p')->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')
            ->where('p.id', $participantId)->first(['p.employment_id', 'p.goals_snapshot', 'p.goals_frozen_at', 'c.goal_cycle_id', 'c.period_start', 'c.period_end']);
        if ($p === null) {
            return ['goals' => [], 'attainment_pct' => null, 'goal_cycle_id' => null, 'frozen_at' => null];
        }
        if ($p->goals_snapshot !== null) {
            /** @var array{goals?: list<array<string, mixed>>, attainment_pct?: string|null, goal_cycle_id?: string|null} $snap */
            $snap = json_decode((string) $p->goals_snapshot, true) ?: [];

            return ['goals' => $snap['goals'] ?? [], 'attainment_pct' => $snap['attainment_pct'] ?? null,
                'goal_cycle_id' => $snap['goal_cycle_id'] ?? null, 'frozen_at' => $p->goals_frozen_at === null ? null : (string) $p->goals_frozen_at];
        }

        return $this->live((string) $p->employment_id, $p->goal_cycle_id === null ? null : (string) $p->goal_cycle_id, (string) $p->period_start, (string) $p->period_end)
            + ['frozen_at' => null];
    }

    /**
     * @return array{goals: list<array<string, mixed>>, attainment_pct: string|null, goal_cycle_id: string|null}
     */
    public function live(string $employmentId, ?string $goalCycleId, string $periodStart, string $periodEnd): array
    {
        $q = DB::table('goals as g')->leftJoin('goal_cycles as gc', 'gc.id', '=', 'g.goal_cycle_id')->whereNull('g.deleted_at')
            ->where('g.level', 'individual')->where('g.owner_employment_id', $employmentId)->whereIn('g.status', self::VISIBLE_STATUSES);
        if ($goalCycleId !== null) {
            $q->where('g.goal_cycle_id', $goalCycleId);
        } else {
            // Sin ciclo vinculado: objetivos cuyo periodo (o el de su ciclo) se cruza con el evaluado.
            $q->whereRaw('COALESCE(g.starts_on, gc.starts_on, ?::date) <= ?::date', [$periodStart, $periodEnd])
                ->whereRaw('COALESCE(g.due_on, gc.ends_on, ?::date) >= ?::date', [$periodEnd, $periodStart]);
        }
        $rows = $q->orderBy('g.title')->get(['g.id', 'g.title', 'g.weight', 'g.progress_pct', 'g.final_score', 'g.status', 'g.goal_cycle_id', 'gc.name as cycle_name']);
        $goals = [];
        $num = 0.0;
        $den = 0.0;
        foreach ($rows as $g) {
            $score = $g->final_score !== null ? (float) $g->final_score : (float) $g->progress_pct;
            $weight = $g->weight === null ? 1.0 : max(0.0, (float) $g->weight);
            $num += min(100.0, max(0.0, $score)) * $weight;
            $den += $weight;
            $goals[] = ['goal_id' => (string) $g->id, 'title' => (string) $g->title, 'status' => (string) $g->status,
                'weight' => $g->weight === null ? null : (string) $g->weight, 'progress_pct' => number_format((float) $g->progress_pct, 2, '.', ''),
                'final_score' => $g->final_score === null ? null : number_format((float) $g->final_score, 2, '.', ''),
                'attainment_pct' => number_format(min(100.0, max(0.0, $score)), 2, '.', ''), 'cycle_name' => $g->cycle_name];
        }

        return ['goals' => $goals, 'attainment_pct' => $den > 0 ? number_format($num / $den, 2, '.', '') : null, 'goal_cycle_id' => $goalCycleId];
    }

    /** Nota de la sección en la escala del formulario, o null si no hay objetivos. */
    public function rating(?string $attainmentPct, ?string $scaleMin, ?string $scaleMax): ?string
    {
        if ($attainmentPct === null) {
            return null;
        }
        $min = $scaleMin === null ? 0.0 : (float) $scaleMin;
        $max = $scaleMax === null ? 100.0 : (float) $scaleMax;

        return number_format($min + ($max - $min) * ((float) $attainmentPct) / 100, 3, '.', '');
    }

    /**
     * Respuestas sintéticas de las secciones «objetivos» para el cálculo (una por sección, con la nota del evaluado).
     *
     * @param  array<int, array{id: string, kind: string}>  $sections
     * @return list<array{section_id: string, competency_id: null, rating: string}>
     */
    public function answers(array $sections, string $participantId, ?string $templateId): array
    {
        $goalSections = array_values(array_filter($sections, fn (array $s): bool => $s['kind'] === 'goals'));
        if ($goalSections === []) {
            return [];
        }
        $scale = $templateId === null ? null : DB::table('review_templates as t')->join('rating_scales as s', 's.id', '=', 't.rating_scale_id')
            ->where('t.id', $templateId)->first(['s.min_value', 's.max_value']);
        $rating = $this->rating($this->forParticipant($participantId)['attainment_pct'], $scale?->min_value === null ? null : (string) $scale->min_value,
            $scale?->max_value === null ? null : (string) $scale->max_value);
        if ($rating === null) {
            return [];
        }

        return array_map(fn (array $s): array => ['section_id' => $s['id'], 'competency_id' => null, 'rating' => $rating], $goalSections);
    }

    /** Congela el cumplimiento de todos los evaluados de una campaña (al cerrarla). */
    public function freezeCycle(string $cycleId): int
    {
        $count = 0;
        $ids = DB::table('performance_cycle_participants')->where('performance_cycle_id', $cycleId)->whereNull('goals_snapshot')->pluck('id');
        foreach ($ids as $id) {
            $live = $this->forParticipant((string) $id);
            unset($live['frozen_at']);
            DB::table('performance_cycle_participants')->where('id', $id)->update(['goals_snapshot' => json_encode($live), 'goals_frozen_at' => now()]);
            $count++;
        }

        return $count;
    }
}
