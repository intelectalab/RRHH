<?php

namespace App\Modules\Payroll\Infrastructure\Subscribers;

use App\Modules\Payroll\Application\Loans\WalletPayouts;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;

/**
 * PRE-5 · Ordena a la billetera el pago de un adelanto (RN-PRE-09). Idempotente: el adaptador recibe la clave del
 * adelanto y el servicio no vuelve a llamar si el pago ya no está pendiente.
 */
final class PayAdvanceByWallet implements DomainEventSubscriber
{
    public function __construct(private readonly WalletPayouts $payouts) {}

    public function consumerName(): string
    {
        return 'payroll.advance_wallet_payout';
    }

    public function handles(): array
    {
        return [DomainEventTypes::ADVANCE_PAYOUT_REQUESTED];
    }

    public function handle(OutboxEvent $event): void
    {
        $id = (string) ($event->payload['advance_id'] ?? '');
        if ($id === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, fn () => $this->payouts->process($id));
    }
}
