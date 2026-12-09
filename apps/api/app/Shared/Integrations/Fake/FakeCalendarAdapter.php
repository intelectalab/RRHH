<?php

namespace App\Shared\Integrations\Fake;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\CalendarPort;

/**
 * ENT-1 · Calendario falso: guarda en memoria los eventos vigentes. Idempotente por clave, como un proveedor real; las
 * pruebas consultan $events para comprobar qué quedó agendado.
 */
final class FakeCalendarAdapter implements CalendarPort
{
    /** @var array<string, array{title: string, starts_at: string, ends_at: string, attendees: list<string>}> */
    public array $events = [];

    /** @var array<string, string> clave de idempotencia => referencia */
    private array $byKey = [];

    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    public function upsertEvent(string $idempotencyKey, array $event, ?string $externalReference): string
    {
        $ref = $externalReference ?? ($this->byKey[$idempotencyKey] ?? 'fake_cal_'.substr(hash('sha256', $idempotencyKey), 0, 12));
        $this->byKey[$idempotencyKey] = $ref;
        $this->events[$ref] = ['title' => $event['title'], 'starts_at' => $event['starts_at'], 'ends_at' => $event['ends_at'], 'attendees' => $event['attendees']];
        $this->recorder?->record('fake_calendar', 'upsert', 0.0, 'success', null, []);

        return $ref;
    }

    public function cancelEvent(string $externalReference): void
    {
        unset($this->events[$externalReference]);
        $this->recorder?->record('fake_calendar', 'cancel', 0.0, 'success', null, []);
    }

    public function providerName(): string
    {
        return 'fake_calendar';
    }

    public function isFake(): bool
    {
        return true;
    }
}
