<?php

namespace App\Modules\Performance\Infrastructure\Inbox;

use App\Shared\Inbox\InboxSource;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * DES-4 · Las evaluaciones pendientes aparecen en la bandeja de cada evaluador (WFL-9), y los pares propuestos en la
 * del jefe que debe validarlos (DES-3). Solo de campañas en evaluación.
 */
final class PendingReviewsInboxSource implements InboxSource
{
    public function kind(): string
    {
        return 'performance_review';
    }

    public function permission(): string
    {
        return 'performance.reviews.submit';
    }

    public function items(string $userId, int $limit): array
    {
        $today = LocalDate::today();
        $reviews = $this->reviews($userId)->orderBy('c.evaluation_due_on')->limit($limit)
            ->get(['r.id', 'r.relationship', 'r.created_at', 'c.name as cycle_name', 'c.evaluation_due_on', 'pe.first_names', 'pe.paternal_surname'])
            ->map(fn (\stdClass $r): array => [
                'id' => (string) $r->id,
                'type' => 'review_'.$r->relationship,
                'title' => (string) trans('performance.inbox.review', ['name' => trim($r->first_names.' '.$r->paternal_surname)]),
                'subtitle' => (string) $r->cycle_name,
                'due_at' => $r->evaluation_due_on,
                'overdue' => $r->evaluation_due_on !== null && CarbonImmutable::parse((string) $r->evaluation_due_on)->lt($today),
                'created_at' => CarbonImmutable::parse((string) $r->created_at)->toIso8601String(),
                'href' => '/mi/evaluaciones?review='.$r->id,
            ]);
        $nominations = $this->nominations($userId)->limit($limit)
            ->get(['r.id', 'r.created_at', 'c.name as cycle_name', 'c.evaluation_due_on', 'pe.first_names', 'pe.paternal_surname'])
            ->map(fn (\stdClass $r): array => [
                'id' => (string) $r->id,
                'type' => 'peer_nomination',
                'title' => (string) trans('performance.inbox.nomination', ['name' => trim($r->first_names.' '.$r->paternal_surname)]),
                'subtitle' => (string) $r->cycle_name,
                'due_at' => $r->evaluation_due_on,
                'overdue' => false,
                'created_at' => CarbonImmutable::parse((string) $r->created_at)->toIso8601String(),
                'href' => '/mi/evaluaciones?nomination='.$r->id,
            ]);

        return $reviews->concat($nominations)->take($limit)->values()->all();
    }

    public function count(string $userId): int
    {
        return $this->reviews($userId)->count() + $this->nominations($userId)->count();
    }

    private function reviews(string $userId): Builder
    {
        return $this->base()->whereIn('r.reviewer_employment_id', $this->mine($userId))->where('r.nomination_status', 'approved')
            ->whereIn('r.status', ['pending', 'in_progress']);
    }

    private function nominations(string $userId): Builder
    {
        return $this->base()->whereIn('p.manager_employment_id', $this->mine($userId))->where('r.nomination_status', 'proposed');
    }

    private function base(): Builder
    {
        return DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
            ->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')->join('employments as e', 'e.id', '=', 'p.employment_id')
            ->join('people as pe', 'pe.id', '=', 'e.person_id')->whereNull('c.deleted_at')->where('c.status', 'in_progress')->where('p.status', '!=', 'excluded');
    }

    /**
     * @return array<int, string>
     */
    private function mine(string $userId): array
    {
        return DB::table('users as u')->join('employments as e', 'e.person_id', '=', 'u.person_id')->where('u.id', $userId)->whereNull('e.deleted_at')
            ->pluck('e.id')->map(fn ($v): string => (string) $v)->all();
    }
}
