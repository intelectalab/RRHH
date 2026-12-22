<?php

namespace App\Modules\Performance\Infrastructure\Inbox;

use App\Modules\Performance\Infrastructure\Models\FeedbackRequest;
use App\Shared\Inbox\InboxSource;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * FBK-3 · Las solicitudes de feedback por responder aparecen en Pendientes de quien debe responderlas.
 */
final class FeedbackRequestInboxSource implements InboxSource
{
    public function kind(): string
    {
        return 'feedback_request';
    }

    public function permission(): string
    {
        return 'performance.feedback.create';
    }

    public function items(string $userId, int $limit): array
    {
        return $this->query($userId)->orderByRaw('due_on asc nulls last')->orderBy('created_at')->limit($limit)->get()
            ->map(fn (FeedbackRequest $r): array => [
                'id' => (string) $r->id,
                'type' => 'feedback_request',
                'title' => (string) trans('performance.feedback.inbox_title', ['name' => (string) DB::table('users')->where('id', $r->requester_user_id)->value('display_name')]),
                'subtitle' => $r->question,
                'due_at' => $r->due_on?->toDateString(),
                'overdue' => $r->due_on !== null && $r->due_on->lt(LocalDate::today()),
                'created_at' => $r->created_at?->toIso8601String(),
                'href' => '/talento/conversaciones?tab=feedback&request='.$r->id,
            ])->values()->all();
    }

    public function count(string $userId): int
    {
        return $this->query($userId)->count();
    }

    /**
     * @return Builder<FeedbackRequest>
     */
    private function query(string $userId): Builder
    {
        return FeedbackRequest::query()->where('asked_user_id', $userId)->where('status', 'pending');
    }
}
