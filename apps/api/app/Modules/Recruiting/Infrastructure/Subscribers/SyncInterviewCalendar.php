<?php

namespace App\Modules\Recruiting\Infrastructure\Subscribers;

use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * ENT-1 · La entrevista en el calendario externo de los entrevistadores por el puerto de calendario (regla 8).
 * Idempotente por entrevista y versión: reintentar no duplica el evento. La referencia queda en la entrevista.
 */
final class SyncInterviewCalendar implements DomainEventSubscriber
{
    public function __construct(private readonly IntegrationManager $integrations) {}

    public function consumerName(): string
    {
        return 'recruiting.sync_interview_calendar';
    }

    public function handles(): array
    {
        return [DomainEventTypes::INTERVIEW_SCHEDULED, DomainEventTypes::INTERVIEW_RESCHEDULED, DomainEventTypes::INTERVIEW_CANCELLED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            /** @var array<string, mixed> $p */
            $p = $event->payload;
            $id = (string) ($p['interview_id'] ?? '');
            $ref = DB::table('interviews')->where('id', $id)->value('calendar_event_ref');
            $calendar = $this->integrations->calendar();
            if ($event->event_type === DomainEventTypes::INTERVIEW_CANCELLED) {
                if ($ref !== null) {
                    $calendar->cancelEvent((string) $ref);
                }

                return;
            }
            $attendees = [];
            foreach ((array) ($p['interviewer_emails_enc'] ?? []) as $enc) {
                $attendees[] = Crypt::decryptString((string) $enc);
            }
            $newRef = $calendar->upsertEvent('interview:'.$id.':'.(int) ($p['sequence'] ?? 0), [
                'title' => (string) trans('interviews.mail.ics_summary', ['job' => (string) ($p['job_title'] ?? '')]),
                'starts_at' => (string) $p['starts_at'], 'ends_at' => (string) $p['ends_at'],
                'location' => isset($p['location']) ? (string) $p['location'] : null, 'meeting_url' => isset($p['meeting_url']) ? (string) $p['meeting_url'] : null,
                'attendees' => $attendees,
            ], $ref === null ? null : (string) $ref);
            DB::table('interviews')->where('id', $id)->update(['calendar_event_ref' => $newRef]);
        });
    }
}
