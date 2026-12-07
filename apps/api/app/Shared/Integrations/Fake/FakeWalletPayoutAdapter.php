<?php

namespace App\Shared\Integrations\Fake;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\WalletPayoutPort;

/**
 * PRE-5 · Billetera digital falsa. Confirma el pago al instante, salvo que la cuenta termine en «0000» (rechazo por
 * cuenta inexistente) o que la prueba fije otro resultado en $next. Es idempotente: la misma clave devuelve el mismo
 * resultado y no cuenta un pago nuevo, como debe hacer un proveedor real.
 */
final class FakeWalletPayoutAdapter implements WalletPayoutPort
{
    /** Pagos efectivamente ordenados (uno por clave de idempotencia). */
    public int $payments = 0;

    /** Resultado forzado para el próximo pago nuevo: confirmed, rejected o pending. */
    public ?string $next = null;

    /** @var array<string, array{status: 'confirmed'|'rejected'|'pending', external_id: string, reason: string|null}> */
    private array $byKey = [];

    /** @var array<string, array{status: 'confirmed'|'rejected'|'pending', external_id: string, reason: string|null}> */
    private array $byId = [];

    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    public function pay(string $idempotencyKey, string $walletAccount, string $amount, string $currency, string $description): array
    {
        $start = hrtime(true);
        if (isset($this->byKey[$idempotencyKey])) {
            return $this->byKey[$idempotencyKey];
        }
        $this->payments++;
        $status = $this->next ?? (str_ends_with($walletAccount, '0000') ? 'rejected' : 'confirmed');
        $this->next = null;
        /** @var 'confirmed'|'rejected'|'pending' $status */
        $result = ['status' => $status, 'external_id' => 'fake_wallet_'.substr(hash('sha256', $idempotencyKey), 0, 16),
            'reason' => $status === 'rejected' ? 'account_not_found' : null];
        $this->byKey[$idempotencyKey] = $result;
        $this->byId[$result['external_id']] = $result;
        $this->recorder?->record('fake_wallet', 'pay', (hrtime(true) - $start) / 1e6, 'success', null, []);

        return $result;
    }

    public function status(string $externalId): array
    {
        return $this->byId[$externalId] ?? ['status' => 'pending', 'external_id' => $externalId, 'reason' => null];
    }

    /** Lo que el proveedor resolvió después para un pago pendiente (la prueba simula la conciliación). */
    public function settle(string $externalId, string $status, ?string $reason = null): void
    {
        /** @var 'confirmed'|'rejected'|'pending' $status */
        $this->byId[$externalId] = ['status' => $status, 'external_id' => $externalId, 'reason' => $reason];
        foreach ($this->byKey as $k => $r) {
            if ($r['external_id'] === $externalId) {
                $this->byKey[$k] = $this->byId[$externalId];
            }
        }
    }

    public function providerName(): string
    {
        return 'fake_wallet';
    }

    public function isFake(): bool
    {
        return true;
    }
}
