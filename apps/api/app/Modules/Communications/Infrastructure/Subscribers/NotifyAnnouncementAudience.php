<?php

namespace App\Modules\Communications\Infrastructure\Subscribers;

use App\Modules\Communications\Application\Audience;
use App\Modules\Communications\Application\CompanyEvents;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * CIN-2 · Al publicarse, se avisa al segmento por los canales elegidos (aplicación y, si se pidió, correo; RN-NOT-02:
 * el aviso externo solo lleva el título y el enlace). Los comunicados con lectura obligatoria usan su propio aviso.
 * CIN-4 · Al cancelarse un evento, se avisa a los inscritos. Idempotente por el registro de eventos procesados.
 */
final class NotifyAnnouncementAudience implements DomainEventSubscriber
{
    public function __construct(
        private readonly Audience $audience,
        private readonly CompanyEvents $events,
        private readonly Notifier $notifier,
    ) {}

    public function consumerName(): string
    {
        return 'communications.notify_announcement_audience';
    }

    public function handles(): array
    {
        return [DomainEventTypes::ANNOUNCEMENT_PUBLISHED, DomainEventTypes::COMPANY_EVENT_CANCELLED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            if ($event->event_type === DomainEventTypes::COMPANY_EVENT_CANCELLED) {
                $this->events->notifyCancelled((string) ($event->payload['calendar_event_id'] ?? ''), (string) ($event->payload['reason'] ?? ''));

                return;
            }
            $post = DB::table('posts')->where('id', (string) ($event->payload['post_id'] ?? ''))->first();
            if ($post === null || $post->status !== 'published') {
                return;
            }
            $users = array_column($this->audience->recipients($post), 'user_id');
            if ($users === []) {
                return;
            }
            $channels = (array) (json_decode((string) $post->channels, true) ?: ['in_app']);
            $category = $post->requires_read_confirmation ? 'announcements.ack_required'
                : (in_array('email', $channels, true) ? 'announcements.published_email' : 'announcements.published');
            $this->notifier->notify($category, $users, ['title' => (string) $post->title], 'post', (string) $post->id);
        });
    }
}
