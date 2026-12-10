<?php

namespace App\Modules\Surveys\Infrastructure\Subscribers;

use App\Modules\Surveys\Application\SurveyAutomation;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;

/**
 * ENC-8 · La encuesta de salida se envía cuando el proceso de salida la pide (OFF-3 · RN-OFF-09 emite
 * offboarding.exit_survey_requested): la persona queda invitada a la encuesta automática de salida abierta de su
 * empresa (o de toda la organización). Sin encuesta de salida abierta, no hace nada. Idempotente: una persona se invita
 * una sola vez por encuesta.
 */
final class ExitSurveyOnOffboarding implements DomainEventSubscriber
{
    public function __construct(
        private readonly SurveyAutomation $automation,
        private readonly ModuleGate $modules,
    ) {}

    public function consumerName(): string
    {
        return 'surveys.exit_survey';
    }

    public function handles(): array
    {
        return [DomainEventTypes::OFFBOARDING_EXIT_SURVEY_REQUESTED];
    }

    public function handle(OutboxEvent $event): void
    {
        $employment = (string) ($event->payload['employment_id'] ?? '');
        if ($employment === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($employment): void {
            if ($this->modules->isEnabled('engagement')) {
                $this->automation->exitSurvey($employment);
            }
        });
    }
}
