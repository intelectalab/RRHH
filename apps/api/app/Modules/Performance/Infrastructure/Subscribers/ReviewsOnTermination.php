<?php

namespace App\Modules\Performance\Infrastructure\Subscribers;

use App\Modules\Performance\Application\ReviewerNetwork;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * RN-DES-07 · Si el evaluado cesa durante la campaña, se excluye y sus evaluaciones pendientes se cancelan; las que él
 * debía responder también se cancelan (RRHH asigna otro evaluador si corresponde). Idempotente: solo toca lo abierto.
 */
final class ReviewsOnTermination implements DomainEventSubscriber
{
    public function __construct(private readonly ReviewerNetwork $network) {}

    public function consumerName(): string
    {
        return 'performance.reviews_on_termination';
    }

    public function handles(): array
    {
        return [DomainEventTypes::EMPLOYEE_TERMINATED];
    }

    public function handle(OutboxEvent $event): void
    {
        $employment = (string) ($event->payload['employment_id'] ?? $event->payload['employee_id'] ?? '');
        if ($employment === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($employment): void {
            $reason = (string) trans('performance.network.terminated');
            DB::transaction(function () use ($employment, $reason): void {
                $participants = DB::table('performance_cycle_participants as p')->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')
                    ->where('p.employment_id', $employment)->whereIn('c.status', ['draft', 'in_progress'])->where('p.status', '!=', 'excluded')->pluck('p.id');
                foreach ($participants as $pid) {
                    DB::table('performance_cycle_participants')->where('id', $pid)->update(['status' => 'excluded', 'exclusion_reason' => $reason]);
                    $this->network->cancelFor((string) $pid, $reason);
                }
                $asReviewer = DB::table('reviews as r')->join('performance_cycle_participants as p', 'p.id', '=', 'r.performance_cycle_participant_id')
                    ->join('performance_cycles as c', 'c.id', '=', 'p.performance_cycle_id')->where('c.status', 'in_progress')
                    ->where('r.reviewer_employment_id', $employment)->whereIn('r.status', ['pending', 'in_progress'])->pluck('r.id');
                foreach ($asReviewer as $rid) {
                    $this->network->cancel((string) $rid, $reason);
                }
            });
        });
    }
}
