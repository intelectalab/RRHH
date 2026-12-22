<?php

namespace App\Modules\Onboarding\Infrastructure\Inbox;

use App\Modules\Onboarding\Infrastructure\Models\OnboardingTask;
use App\Shared\Inbox\InboxSource;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ONB-4 · Cada responsable ve sus tareas de onboarding en la bandeja de pendientes: las asignadas a su usuario y,
 * si es el nuevo colaborador, las suyas aunque se crearan antes de que tuviera cuenta. Solo de procesos en curso.
 */
final class OnboardingTaskInboxSource implements InboxSource
{
    public function kind(): string
    {
        return 'onboarding_task';
    }

    public function permission(): string
    {
        return 'onboarding.processes.complete_task';
    }

    public function items(string $userId, int $limit): array
    {
        return $this->query($userId)->orderByRaw('onboarding_tasks.due_on asc nulls last')->orderBy('onboarding_tasks.sort_order')->limit($limit)
            ->get(['onboarding_tasks.*'])
            ->map(fn (OnboardingTask $t): array => [
                'id' => (string) $t->id,
                'type' => (string) $t->task_kind,
                'title' => (string) $t->title,
                'subtitle' => $this->subjectName((string) $t->onboarding_process_id),
                'due_at' => $t->due_on?->toDateString(),
                'overdue' => $t->due_on !== null && $t->due_on->lt(LocalDate::today()),
                'created_at' => $t->created_at?->toIso8601String(),
                'href' => '/personas/onboarding?id='.$t->onboarding_process_id,
            ])->values()->all();
    }

    public function count(string $userId): int
    {
        return $this->query($userId)->count();
    }

    /**
     * @return Builder<OnboardingTask>
     */
    private function query(string $userId): Builder
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');

        return OnboardingTask::query()
            ->join('onboarding_processes as p', 'p.id', '=', 'onboarding_tasks.onboarding_process_id')
            ->where('p.status', 'in_progress')
            ->whereIn('onboarding_tasks.status', ['pending', 'in_progress'])
            ->where(function ($q) use ($userId, $person): void {
                $q->where('onboarding_tasks.assignee_user_id', $userId);
                if (is_string($person)) {
                    $q->orWhere(fn ($w) => $w->whereNull('onboarding_tasks.assignee_user_id')->where('onboarding_tasks.assignee_kind', 'new_hire')->where('p.person_id', $person));
                }
            });
    }

    private function subjectName(string $processId): ?string
    {
        $row = DB::table('onboarding_processes as p')->join('people as pe', 'pe.id', '=', 'p.person_id')->where('p.id', $processId)
            ->first(['pe.first_names', 'pe.paternal_surname']);

        return $row === null ? null : trim($row->first_names.' '.$row->paternal_surname);
    }
}
