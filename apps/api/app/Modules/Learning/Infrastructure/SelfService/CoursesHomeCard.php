<?php

namespace App\Modules\Learning\Infrastructure\SelfService;

use App\Shared\SelfService\HomeCard;
use Illuminate\Support\Facades\DB;

/** LMS-6 · Tarjeta del inicio: mis cursos abiertos con su avance y los vencidos. */
final class CoursesHomeCard implements HomeCard
{
    public function key(): string
    {
        return 'courses';
    }

    public function permission(): string
    {
        return 'learning.courses.view';
    }

    public function order(): int
    {
        return 36;
    }

    public function card(string $userId, string $employmentId): array
    {
        $rows = DB::table('enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')->where('e.employment_id', $employmentId)
            ->whereIn('e.status', ['not_started', 'in_progress', 'overdue', 'completed'])
            ->orderByRaw("CASE e.status WHEN 'overdue' THEN 0 WHEN 'in_progress' THEN 1 WHEN 'not_started' THEN 2 ELSE 3 END")->orderBy('e.due_on')
            ->get(['e.id', 'e.status', 'e.progress_pct', 'e.due_on', 'e.is_mandatory', 'c.title']);
        $open = $rows->whereIn('status', ['not_started', 'in_progress', 'overdue']);
        $overdue = $rows->where('status', 'overdue')->count();

        return [
            'href' => '/mi/cursos',
            'pending' => $overdue,
            'data' => [
                'open' => $open->count(), 'overdue' => $overdue, 'completed' => $rows->where('status', 'completed')->count(),
                'items' => $open->take(5)->map(fn ($r): array => ['id' => (string) $r->id, 'title' => (string) $r->title, 'status' => (string) $r->status,
                    'progress_pct' => (int) $r->progress_pct, 'due_on' => $r->due_on === null ? null : (string) $r->due_on, 'is_mandatory' => (bool) $r->is_mandatory])->values()->all(),
            ],
        ];
    }
}
