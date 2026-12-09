<?php

namespace App\Modules\Learning\Infrastructure\Subscribers;

use App\Modules\Learning\Application\Enrollments;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;

/**
 * LMS-5 · RN-LMS-04 · Un nuevo ingreso o un cambio de puesto, unidad o sede inscribe a la persona en los cursos de las
 * reglas que ahora la alcanzan, sin intervención. RN-LMS-07 · Al cesar, sus inscripciones pendientes se cancelan (los
 * certificados se conservan). Idempotente: no duplica inscripciones abiertas ni cancela dos veces.
 */
final class LearningOnEmploymentChanges implements DomainEventSubscriber
{
    public function __construct(
        private readonly Enrollments $enrollments,
        private readonly ModuleGate $modules,
    ) {}

    public function consumerName(): string
    {
        return 'learning.employment_changes';
    }

    public function handles(): array
    {
        return [DomainEventTypes::EMPLOYEE_HIRED, DomainEventTypes::EMPLOYEE_UPDATED, DomainEventTypes::EMPLOYEE_TERMINATED];
    }

    public function handle(OutboxEvent $event): void
    {
        $employment = (string) ($event->payload['employment_id'] ?? $event->payload['employee_id'] ?? '');
        if ($employment === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($event, $employment): void {
            if (! $this->modules->isEnabled('learning')) {
                return;
            }
            match ($event->event_type) {
                DomainEventTypes::EMPLOYEE_TERMINATED => $this->enrollments->cancelForTermination($employment),
                DomainEventTypes::EMPLOYEE_HIRED => $this->enrollments->applyRulesFor($employment, true),
                default => $this->enrollments->applyRulesFor($employment, false),
            };
        });
    }
}
