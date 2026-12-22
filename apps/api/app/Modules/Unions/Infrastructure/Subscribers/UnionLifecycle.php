<?php

namespace App\Modules\Unions\Infrastructure\Subscribers;

use App\Modules\Unions\Application\UnionLeaves;
use App\Modules\Unions\Application\UnionMemberships;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * SIN-1 · SIN-3 · El cese cierra las afiliaciones abiertas en la fecha de cese (la cuota deja de descontarse); una
 * licencia sindical aprobada o cancelada recalcula lo usado del cupo del año (idempotente: se recalcula desde las
 * ausencias, no se suma).
 */
final class UnionLifecycle implements DomainEventSubscriber
{
    public function __construct(private readonly UnionMemberships $memberships, private readonly UnionLeaves $leaves) {}

    public function consumerName(): string
    {
        return 'unions.lifecycle';
    }

    public function handles(): array
    {
        return [DomainEventTypes::EMPLOYEE_TERMINATED, DomainEventTypes::ABSENCE_APPROVED, DomainEventTypes::ABSENCE_CANCELLED];
    }

    public function handle(OutboxEvent $event): void
    {
        $employment = (string) ($event->payload['employment_id'] ?? $event->payload['employee_id'] ?? '');
        if ($employment === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($event, $employment): void {
            if ($event->event_type === DomainEventTypes::EMPLOYEE_TERMINATED) {
                $date = (string) ($event->payload['termination_date'] ?? '');
                $date = $date !== '' ? $date : (string) DB::table('employments')->where('id', $employment)->value('termination_date');
                if ($date !== '') {
                    $this->memberships->closeForTermination($employment, substr($date, 0, 10));
                }

                return;
            }
            $type = (string) ($event->payload['absence_type_id'] ?? '');
            if ($type === '' || DB::table('absence_types')->where('id', $type)->value('category') !== 'union') {
                return;
            }
            $this->leaves->recompute($employment, (int) substr((string) ($event->payload['starts_on'] ?? LocalDate::string()), 0, 4));
        });
    }
}
