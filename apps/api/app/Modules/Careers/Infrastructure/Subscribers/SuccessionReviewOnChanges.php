<?php

namespace App\Modules\Careers\Infrastructure\Subscribers;

use App\Modules\Careers\Application\Succession;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * RN-CAR-09 · Si el sucesor o el titular cesan o cambian de posición, el plan de sucesión se marca «por revisar».
 * Consume el cese, la promoción, el traslado y la posición vacante. Idempotente: un plan ya «por revisar» solo
 * actualiza el motivo; un plan archivado no se toca.
 */
final class SuccessionReviewOnChanges implements DomainEventSubscriber
{
    public function __construct(private readonly Succession $succession) {}

    public function consumerName(): string
    {
        return 'careers.succession_review_on_changes';
    }

    public function handles(): array
    {
        return [DomainEventTypes::EMPLOYEE_TERMINATED, DomainEventTypes::EMPLOYEE_PROMOTED, DomainEventTypes::EMPLOYEE_TRANSFERRED, DomainEventTypes::POSITION_VACATED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            DB::transaction(function () use ($event): void {
                if ($event->event_type === DomainEventTypes::POSITION_VACATED) {
                    $position = (string) ($event->payload['position_id'] ?? '');
                    if ($position !== '') {
                        $this->succession->flagForPosition($position, 'position_vacated');
                    }

                    return;
                }
                $employment = (string) ($event->payload['employment_id'] ?? $event->payload['employee_id'] ?? '');
                if ($employment === '') {
                    return;
                }
                $reason = $event->event_type === DomainEventTypes::EMPLOYEE_TERMINATED ? 'terminated' : 'moved';
                $this->succession->flagForEmployment($employment, $reason);
            });
        });
    }
}
