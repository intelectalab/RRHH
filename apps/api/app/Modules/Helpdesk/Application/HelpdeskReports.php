<?php

namespace App\Modules\Helpdesk\Application;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * HSD-7 · Reportes de la mesa de ayuda y HSD-4 · carga por agente.
 *
 * - Volumen por estado, tiempos promedio (primera respuesta y resolución, en horas corridas), cumplimiento de SLA
 *   por tipo y por cola, satisfacción y motivos frecuentes; artículos más usados y tipos con solicitudes sin
 *   ningún artículo enlazado (qué falta documentar).
 * - RN-HSD-05 · Lo confidencial (por tipo o por cola) no aparece en estos reportes generales.
 * - Cumplimiento: una solicitud cumple su plazo si no se marcó como incumplida; solo se cuentan las que tenían plazo.
 */
final class HelpdeskReports
{
    /**
     * @param  array{from?: string|null, to?: string|null, queue_id?: string|null, category_id?: string|null}  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters): array
    {
        $base = fn (): Builder => $this->base($filters);
        $total = $base()->count();
        $byStatus = $base()->groupBy('t.status')->selectRaw('t.status, count(*) AS n')->pluck('n', 'status')->map(fn ($n): int => (int) $n)->all();
        $times = $base()->selectRaw('avg(extract(epoch FROM (t.first_responded_at - t.created_at)) / 3600) FILTER (WHERE t.first_responded_at IS NOT NULL) AS first_response,
            avg(extract(epoch FROM (t.resolved_at - t.created_at)) / 3600) FILTER (WHERE t.resolved_at IS NOT NULL) AS resolution,
            avg(t.satisfaction_rating) FILTER (WHERE t.satisfaction_rating IS NOT NULL) AS satisfaction,
            count(*) FILTER (WHERE t.satisfaction_rating IS NOT NULL) AS ratings,
            count(*) FILTER (WHERE t.satisfaction_requested_at IS NOT NULL) AS surveys')->first();

        return [
            'total' => $total,
            'by_status' => $byStatus,
            'avg_first_response_hours' => $this->round($times->first_response ?? null),
            'avg_resolution_hours' => $this->round($times->resolution ?? null),
            'satisfaction_avg' => $this->round($times->satisfaction ?? null),
            'satisfaction_count' => (int) ($times->ratings ?? 0),
            'satisfaction_response_rate' => (int) ($times->surveys ?? 0) === 0 ? null : round(100 * (int) ($times->ratings ?? 0) / (int) ($times->surveys ?? 1), 1),
            'sla' => $this->compliance($base()),
            'by_category' => $this->grouped($base(), 't.ticket_category_id', 'c.name'),
            'by_queue' => $this->grouped($base(), 't.ticket_queue_id', 'q.name'),
            'top_articles' => $this->topArticles($filters),
            'categories_without_articles' => $this->withoutArticles($filters),
        ];
    }

    /**
     * HSD-4 · Carga por agente: abiertas asignadas por estado y vencidas, en las colas visibles.
     *
     * @param  list<string>|null  $queueIds  null = todas las colas
     * @return list<array<string, mixed>>
     */
    public function workload(?array $queueIds): array
    {
        $q = DB::table('tickets as t')->join('users as u', 'u.id', '=', 't.assignee_user_id')->whereNull('t.deleted_at')
            ->whereIn('t.status', ['new', 'in_progress', 'waiting_info'])
            ->when($queueIds !== null, fn ($w) => $w->whereIn('t.ticket_queue_id', $queueIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $queueIds))
            ->groupBy('t.assignee_user_id', 'u.display_name')
            ->selectRaw("t.assignee_user_id, u.display_name,
                count(*) AS open_total,
                count(*) FILTER (WHERE t.status = 'new') AS new_count,
                count(*) FILTER (WHERE t.status = 'in_progress') AS in_progress_count,
                count(*) FILTER (WHERE t.status = 'waiting_info') AS waiting_count,
                count(*) FILTER (WHERE t.resolution_breached OR t.first_response_breached OR (t.sla_paused_at IS NULL AND t.resolution_due_at < now())) AS overdue_count")
            ->orderByDesc('open_total')->get();

        return array_values($q->map(fn (object $r): array => [
            'user_id' => (string) $r->assignee_user_id, 'name' => (string) $r->display_name, 'open' => (int) $r->open_total,
            'new' => (int) $r->new_count, 'in_progress' => (int) $r->in_progress_count, 'waiting_info' => (int) $r->waiting_count,
            'overdue' => (int) $r->overdue_count,
        ])->all());
    }

    /** @param  array{from?: string|null, to?: string|null, queue_id?: string|null, category_id?: string|null}  $filters */
    private function base(array $filters): Builder
    {
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $queue = $filters['queue_id'] ?? null;
        $category = $filters['category_id'] ?? null;

        return DB::table('tickets as t')
            ->join('ticket_categories as c', 'c.id', '=', 't.ticket_category_id')
            ->leftJoin('ticket_queues as q', 'q.id', '=', 't.ticket_queue_id')
            ->whereNull('t.deleted_at')
            ->where('c.is_confidential', false)->where(fn ($w) => $w->whereNull('q.id')->orWhere('q.is_confidential', false))
            ->when($from !== null, fn ($w) => $w->where('t.created_at', '>=', $from))
            ->when($to !== null, fn ($w) => $w->where('t.created_at', '<', date('Y-m-d', (int) strtotime($to.' +1 day'))))
            ->when($queue !== null, fn ($w) => $w->where('t.ticket_queue_id', $queue))
            ->when($category !== null, fn ($w) => $w->where('t.ticket_category_id', $category));
    }

    /** @return array{with_target: int, met: int, breached: int, compliance_pct: ?float, first_response_breached: int, resolution_breached: int} */
    private function compliance(Builder $q): array
    {
        $r = $q->selectRaw('count(*) FILTER (WHERE t.resolution_due_at IS NOT NULL OR t.first_response_due_at IS NOT NULL) AS with_target,
            count(*) FILTER (WHERE (t.resolution_due_at IS NOT NULL OR t.first_response_due_at IS NOT NULL) AND (t.resolution_breached OR t.first_response_breached)) AS breached,
            count(*) FILTER (WHERE t.first_response_breached) AS fr, count(*) FILTER (WHERE t.resolution_breached) AS res')->first();
        $with = (int) ($r->with_target ?? 0);
        $breached = (int) ($r->breached ?? 0);

        return [
            'with_target' => $with, 'met' => $with - $breached, 'breached' => $breached,
            'compliance_pct' => $with === 0 ? null : round(100 * ($with - $breached) / $with, 1),
            'first_response_breached' => (int) ($r->fr ?? 0), 'resolution_breached' => (int) ($r->res ?? 0),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function grouped(Builder $q, string $key, string $name): array
    {
        $rows = $q->groupBy($key, $name)->selectRaw("$key AS id, $name AS name, count(*) AS total,
            count(*) FILTER (WHERE t.resolution_due_at IS NOT NULL OR t.first_response_due_at IS NOT NULL) AS with_target,
            count(*) FILTER (WHERE t.resolution_breached OR t.first_response_breached) AS breached,
            avg(extract(epoch FROM (t.resolved_at - t.created_at)) / 3600) FILTER (WHERE t.resolved_at IS NOT NULL) AS resolution,
            avg(t.satisfaction_rating) FILTER (WHERE t.satisfaction_rating IS NOT NULL) AS satisfaction")
            ->orderByDesc('total')->get();

        return array_values($rows->map(fn (object $r): array => [
            'id' => $r->id === null ? null : (string) $r->id, 'name' => $r->name === null ? null : (string) $r->name, 'total' => (int) $r->total,
            'compliance_pct' => (int) $r->with_target === 0 ? null : round(100 * ((int) $r->with_target - (int) $r->breached) / (int) $r->with_target, 1),
            'breached' => (int) $r->breached,
            'avg_resolution_hours' => $this->round($r->resolution), 'satisfaction_avg' => $this->round($r->satisfaction),
        ])->all());
    }

    /**
     * @param  array{from?: string|null, to?: string|null, queue_id?: string|null, category_id?: string|null}  $filters
     * @return list<array<string, mixed>>
     */
    private function topArticles(array $filters): array
    {
        $rows = $this->base($filters)->join('ticket_article_links as l', 'l.ticket_id', '=', 't.id')->join('kb_articles as a', 'a.id', '=', 'l.kb_article_id')
            ->whereNull('a.deleted_at')->groupBy('a.id', 'a.title', 'a.view_count')
            ->selectRaw("a.id, a.title, a.view_count, count(*) FILTER (WHERE l.kind = 'suggested') AS suggested, count(*) FILTER (WHERE l.kind = 'used_in_resolution') AS used")
            ->orderByRaw('count(*) DESC')->limit(10)->get();

        return array_values($rows->map(fn (object $r): array => [
            'id' => (string) $r->id, 'title' => (string) $r->title, 'views' => (int) $r->view_count, 'suggested' => (int) $r->suggested, 'used' => (int) $r->used,
        ])->all());
    }

    /**
     * Tipos con solicitudes en el periodo y ninguna con artículo enlazado: lo que conviene documentar.
     *
     * @param  array{from?: string|null, to?: string|null, queue_id?: string|null, category_id?: string|null}  $filters
     * @return list<array{id: string, name: string, tickets: int}>
     */
    private function withoutArticles(array $filters): array
    {
        $rows = $this->base($filters)->groupBy('c.id', 'c.name')
            ->selectRaw('c.id, c.name, count(*) AS tickets, count(*) FILTER (WHERE EXISTS (SELECT 1 FROM ticket_article_links l WHERE l.ticket_id = t.id)) AS with_article')
            ->orderByDesc('tickets')->get();

        return array_values($rows->filter(fn (object $r): bool => (int) $r->with_article === 0)
            ->map(fn (object $r): array => ['id' => (string) $r->id, 'name' => (string) $r->name, 'tickets' => (int) $r->tickets])->all());
    }

    private function round(mixed $v): ?float
    {
        return $v === null ? null : round((float) $v, 1);
    }
}
