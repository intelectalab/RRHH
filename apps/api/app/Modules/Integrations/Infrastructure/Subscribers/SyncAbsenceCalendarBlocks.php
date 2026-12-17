<?php

namespace App\Modules\Integrations\Infrastructure\Subscribers;

use App\Modules\Integrations\Infrastructure\Calendar\CalendarSyncHandler;
use App\Shared\Integrations\Sync\ConnectorGateway;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * INT-6 · Una ausencia aprobada bloquea el calendario del colaborador que conectó el suyo con «bloquear por
 * ausencias»; si se cancela, el bloqueo se retira. Sale por el conector con clave de idempotencia: un reintento no
 * duplica el bloqueo. El motivo de la ausencia no viaja (solo «Fuera de la oficina»).
 */
final class SyncAbsenceCalendarBlocks implements DomainEventSubscriber
{
    public function __construct(private readonly ConnectorGateway $gateway) {}

    public function consumerName(): string
    {
        return 'integrations.absence_calendar_blocks';
    }

    public function handles(): array
    {
        return [DomainEventTypes::ABSENCE_APPROVED, DomainEventTypes::ABSENCE_CANCELLED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            $integration = $this->gateway->active(['calendar']);
            if ($integration === null) {
                return;
            }
            /** @var array<string, mixed> $p */
            $p = $event->payload;
            $absence = (string) ($p['absence_request_id'] ?? '');
            $users = DB::table('employments AS e')->join('users AS u', 'u.person_id', '=', 'e.person_id')->where('e.id', (string) ($p['employment_id'] ?? ''))
                ->whereNull('u.deleted_at')->pluck('u.id')->map(fn ($v): string => (string) $v)->all();
            $links = DB::table('calendar_links')->where('integration_id', $integration)->whereIn('user_id', $users)->where('status', 'active')->where('block_absences', true)->get(['user_id', 'account_email_enc']);
            if ($links->isEmpty()) {
                return;
            }
            $context = $this->gateway->context($integration);
            $records = [];
            foreach ($links as $l) {
                $key = 'absence:'.$absence.':'.$l->user_id;
                $records[] = $event->event_type === DomainEventTypes::ABSENCE_CANCELLED ? ['key' => $key] : ['key' => $key,
                    'calendar' => $l->account_email_enc === null ? CalendarSyncHandler::primaryEmail((string) $l->user_id) : FieldCipher::decrypt((string) $l->account_email_enc),
                    'kind' => 'out_of_office', 'all_day' => true, 'title' => (string) trans('integrations.calendar.out_of_office'),
                    'starts_on' => (string) ($p['starts_on'] ?? ''), 'ends_on' => (string) ($p['ends_on'] ?? '')];
            }
            $resource = $event->event_type === DomainEventTypes::ABSENCE_CANCELLED ? 'calendar_cancellations' : 'calendar_events';
            $context->push($resource, $records, $resource.':absence:'.$absence);
        });
    }
}
