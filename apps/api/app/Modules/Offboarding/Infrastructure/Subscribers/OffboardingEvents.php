<?php

namespace App\Modules\Offboarding\Infrastructure\Subscribers;

use App\Modules\Offboarding\Application\OffboardingProcesses;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingProcess;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;

/**
 * OFF-1 · OFF-4 · OFF-5 · El proceso de salida reacciona al cese y a la liquidación:
 * - offboarding.started (cese registrado, COL-11) → abre el proceso (RN-OFF-01), con el módulo de salida.
 * - offboarding.cancelled (cese revertido) → cancela el proceso y omite las tareas no ejecutadas (RN-OFF-08).
 * - employee.terminated (cese efectivo) → desactiva accesos y deja el acceso de ex colaborador (RN-OFF-02). Esto corre
 *   aunque la organización no tenga el módulo: es seguridad.
 * - settlement.paid / settlement.documents_issued → completa solas las tareas de liquidación y documentos (OFF-5).
 * Todo es idempotente: una entrega doble no duplica procesos, tareas ni efectos.
 */
final class OffboardingEvents implements DomainEventSubscriber
{
    public function __construct(private readonly OffboardingProcesses $processes, private readonly ModuleGate $modules) {}

    public function consumerName(): string
    {
        return 'offboarding.process';
    }

    public function handles(): array
    {
        return [
            DomainEventTypes::OFFBOARDING_STARTED,
            DomainEventTypes::OFFBOARDING_CANCELLED,
            DomainEventTypes::EMPLOYEE_TERMINATED,
            DomainEventTypes::SETTLEMENT_PAID,
            DomainEventTypes::SETTLEMENT_DOCUMENTS_ISSUED,
        ];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            $p = $event->payload;
            $employment = (string) ($p['employment_id'] ?? '');
            if ($event->event_type === DomainEventTypes::EMPLOYEE_TERMINATED) {
                $this->processes->revokeAccess($employment, (string) ($p['termination_date'] ?? LocalDate::string()));

                return;
            }
            if (! $this->modules->isEnabled('onboarding')) {
                return;
            }
            match ($event->event_type) {
                DomainEventTypes::OFFBOARDING_STARTED => $this->processes->open((string) ($p['termination_id'] ?? '')),
                DomainEventTypes::OFFBOARDING_CANCELLED => isset($p['termination_id']) ? $this->processes->terminationReverted((string) $p['termination_id']) : null,
                default => $this->syncFor($employment),
            };
        });
    }

    private function syncFor(string $employmentId): void
    {
        $process = OffboardingProcess::query()->where('employment_id', $employmentId)->whereIn('status', ['in_progress', 'pending_settlement'])->first();
        if ($process !== null) {
            $this->processes->sync($process, null);
        }
    }
}
