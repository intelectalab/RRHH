<?php

namespace App\Modules\Communications\Infrastructure\Inbox;

use App\Modules\Communications\Application\Audience;
use App\Shared\Inbox\InboxSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CIN-3 · RN-CIN-02 · Un comunicado con lectura obligatoria queda en los pendientes del destinatario hasta que confirma.
 */
final class PendingAcknowledgementsInboxSource implements InboxSource
{
    public function __construct(private readonly Audience $audience) {}

    public function kind(): string
    {
        return 'announcement';
    }

    public function permission(): string
    {
        return 'engagement.announcements.acknowledge';
    }

    public function items(string $userId, int $limit): array
    {
        return $this->query($userId)->orderBy('published_at')->limit($limit)->get(['id', 'title', 'kind', 'published_at', 'expires_at'])
            ->map(fn (\stdClass $p): array => [
                'id' => (string) $p->id,
                'type' => 'acknowledge_'.$p->kind,
                'title' => (string) trans('communications.inbox.acknowledge', ['title' => (string) $p->title]),
                'subtitle' => null,
                'due_at' => $p->expires_at === null ? null : CarbonImmutable::parse((string) $p->expires_at)->toIso8601String(),
                'overdue' => false,
                'created_at' => $p->published_at === null ? null : CarbonImmutable::parse((string) $p->published_at)->toIso8601String(),
                'href' => '/mi/comunicaciones?id='.$p->id,
            ])->all();
    }

    public function count(string $userId): int
    {
        return $this->query($userId)->count();
    }

    private function query(string $userId): Builder
    {
        return DB::table('posts')->whereNull('deleted_at')->where('status', 'published')->where('requires_read_confirmation', true)
            ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereIn('id', $this->audience->visiblePostIds($userId))
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('post_reads as r')->whereColumn('r.post_id', 'posts.id')
                ->where('r.user_id', $userId)->whereNotNull('r.confirmed_at'));
    }
}
