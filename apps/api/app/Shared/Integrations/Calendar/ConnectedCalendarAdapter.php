<?php

namespace App\Shared\Integrations\Calendar;

use App\Shared\Integrations\Ports\CalendarPort;
use App\Shared\Integrations\Sync\ConnectorGateway;
use App\Shared\Security\BlindIndex;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * INT-6 · Calendario de la organización: si tiene una integración de calendario activa, el evento (entrevista, 1:1…)
 * se crea por su conector en el calendario de cada asistente que conectó el suyo (sincronización opcional por usuario
 * y por organización). Sin integración responde el calendario de respaldo (la invitación igual llega por correo con su
 * archivo .ics). La clave de idempotencia evita duplicar el evento en un reintento.
 */
final class ConnectedCalendarAdapter implements CalendarPort
{
    private const PREFIX = 'cal:';

    public function __construct(private readonly CalendarPort $fallback, private readonly ConnectorGateway $gateway) {}

    public function upsertEvent(string $idempotencyKey, array $event, ?string $externalReference): string
    {
        $integration = $this->integration();
        if ($integration === null) {
            return $this->fallback->upsertEvent($idempotencyKey, $event, $externalReference);
        }
        $records = [];
        foreach ($this->linkedAttendees($integration, $event['attendees']) as $userId => $account) {
            $records[] = ['key' => $idempotencyKey.':'.$userId, 'calendar' => $account, 'title' => $event['title'], 'starts_at' => $event['starts_at'], 'ends_at' => $event['ends_at'],
                'location' => $event['location'], 'meeting_url' => $event['meeting_url']];
        }
        if ($records !== []) {
            $this->gateway->context($integration)->push('calendar_events', $records, $idempotencyKey);
        }

        return self::PREFIX.$integration.':'.$idempotencyKey;
    }

    public function cancelEvent(string $externalReference): void
    {
        if (! str_starts_with($externalReference, self::PREFIX)) {
            $this->fallback->cancelEvent($externalReference);

            return;
        }
        [, $integration, $key] = explode(':', $externalReference, 3) + [null, '', ''];
        if (DB::table('integrations')->where('id', $integration)->where('status', 'active')->whereNull('deleted_at')->exists()) {
            $this->gateway->context((string) $integration)->push('calendar_cancellations', [['key' => (string) $key]], 'cancel:'.$key);
        }
    }

    public function providerName(): string
    {
        return $this->integration() === null ? $this->fallback->providerName() : 'connected_calendar';
    }

    public function isFake(): bool
    {
        return $this->integration() === null ? $this->fallback->isFake() : false;
    }

    private function integration(): ?string
    {
        return TenancyScope::current() === null ? null : $this->gateway->active(['calendar']);
    }

    /**
     * Usuarios con calendario conectado a la integración y reuniones habilitadas, por su correo.
     *
     * @param  list<string>  $emails
     * @return array<string, string> user_id => cuenta de calendario
     */
    private function linkedAttendees(string $integration, array $emails): array
    {
        $out = [];
        foreach ($emails as $email) {
            $userId = DB::table('user_identities')->where('kind', 'email')->where('identifier_hash', BlindIndex::for('email', $email))->value('user_id');
            if ($userId === null) {
                continue;
            }
            $linked = DB::table('calendar_links')->where('user_id', $userId)->where('integration_id', $integration)->where('status', 'active')->where('sync_meetings', true)->exists();
            if ($linked) {
                $out[(string) $userId] = $email;
            }
        }

        return $out;
    }
}
