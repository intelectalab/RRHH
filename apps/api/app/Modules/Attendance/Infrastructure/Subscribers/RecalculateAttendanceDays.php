<?php

namespace App\Modules\Attendance\Infrastructure\Subscribers;

use App\Modules\Attendance\Application\AttendanceDays;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * ASI-8 · El cálculo se rehace cuando cambia una marca (también la que llega con días de retraso de un reloj),
 * un turno, el horario o una ausencia. Solo fechas hasta hoy y como máximo 62 días por evento; el cálculo es
 * idempotente, así una entrega doble del evento no cambia nada.
 */
final class RecalculateAttendanceDays implements DomainEventSubscriber
{
    private const MAX_DAYS = 62;

    public function __construct(private readonly AttendanceDays $days, private readonly ModuleGate $modules) {}

    public function consumerName(): string
    {
        return 'attendance.recalculate_days';
    }

    public function handles(): array
    {
        return [
            DomainEventTypes::ATTENDANCE_PUNCHED,
            DomainEventTypes::ABSENCE_APPROVED,
            DomainEventTypes::ABSENCE_CANCELLED,
            DomainEventTypes::SHIFTS_PUBLISHED,
            DomainEventTypes::SHIFT_CHANGED,
            DomainEventTypes::SCHEDULE_ASSIGNED,
        ];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            if (! $this->modules->isEnabled('attendance')) {
                return;
            }
            $p = $event->payload;
            if ($event->event_type === DomainEventTypes::ATTENDANCE_PUNCHED) {
                $employment = (string) ($p['employee_id'] ?? '');
                $date = $this->days->dateOfPunch($employment, CarbonImmutable::parse((string) $p['punch_time']));
                $this->days->calculateRange($employment, $date, $date);

                return;
            }
            $employment = (string) ($p['employment_id'] ?? '');
            $from = (string) ($p['starts_on'] ?? $p['from'] ?? $p['date'] ?? $p['effective_from'] ?? '');
            $to = (string) ($p['ends_on'] ?? $p['to'] ?? $p['date'] ?? '');
            if ($employment === '' || $from === '') {
                return;
            }
            $today = LocalDate::string();
            $to = $to === '' ? $today : min($to, $today);
            if ($from > $to) {
                return;
            }
            $from = max($from, CarbonImmutable::parse($to)->subDays(self::MAX_DAYS - 1)->toDateString());
            $this->days->calculateRange($employment, $from, $to);
        });
    }
}
