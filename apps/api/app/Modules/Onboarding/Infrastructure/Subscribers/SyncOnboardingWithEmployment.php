<?php

namespace App\Modules\Onboarding\Infrastructure\Subscribers;

use App\Modules\Onboarding\Application\ProcessService;
use App\Modules\Onboarding\Infrastructure\Models\OnboardingProcess;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;

/**
 * ONB-4 · El alta de un colaborador crea (o inicia, si vino de un pre-ingreso) su proceso de onboarding sin
 * intervención. El ingreso anulado antes de empezar y el cese dentro del onboarding lo cancelan (RN-ONB-07, ME-08).
 * Solo actúa con el módulo onboarding contratado.
 */
final class SyncOnboardingWithEmployment implements DomainEventSubscriber
{
    public function __construct(private readonly ProcessService $processes, private readonly ModuleGate $modules) {}

    public function consumerName(): string
    {
        return 'onboarding.sync_with_employment';
    }

    public function handles(): array
    {
        return [DomainEventTypes::EMPLOYEE_HIRED, DomainEventTypes::EMPLOYEE_HIRE_CANCELLED, DomainEventTypes::EMPLOYEE_TERMINATED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            if (! $this->modules->isEnabled('onboarding')) {
                return;
            }
            $payload = (array) $event->payload;
            if ($event->event_type === DomainEventTypes::EMPLOYEE_HIRED) {
                $this->processes->startForHire($payload);

                return;
            }
            $employment = (string) ($payload['employment_id'] ?? $payload['employee_id'] ?? '');
            $reason = $event->event_type === DomainEventTypes::EMPLOYEE_TERMINATED ? 'employee_terminated' : 'hire_cancelled';
            OnboardingProcess::query()->where('kind', 'onboarding')->where('employment_id', $employment)
                ->whereIn('status', ['preboarding', 'in_progress', 'paused'])->get()
                ->each(fn (OnboardingProcess $p) => $this->processes->cancel($p, $reason));
        });
    }
}
