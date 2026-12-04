<?php

namespace App\Shared\Integrations\Fake;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\AccountingErpPort;
use Throwable;

/**
 * ERP contable falso para desarrollo y pruebas: no envía nada. Acepta el asiento con una referencia determinista
 * por clave de idempotencia (reenviar la misma clave devuelve la misma referencia) y rechaza un asiento que no
 * cuadra, como lo haría un ERP.
 */
final class FakeAccountingErpAdapter implements AccountingErpPort
{
    /** @var array<string, array{accepted: bool, reference: string|null, message: string}> */
    private array $sent = [];

    private ?Throwable $nextException = null;

    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    public function failNext(Throwable $e): void
    {
        $this->nextException = $e;
    }

    /** @return array<string, array{accepted: bool, reference: string|null, message: string}> */
    public function sent(): array
    {
        return $this->sent;
    }

    public function send(array $entry, string $idempotencyKey): array
    {
        $start = hrtime(true);
        if ($this->nextException !== null) {
            $e = $this->nextException;
            $this->nextException = null;
            $this->recorder?->record('fake_accounting_erp', 'send', (hrtime(true) - $start) / 1e6, 'failed', $e->getMessage(), ['key' => $idempotencyKey]);

            throw $e;
        }
        if (isset($this->sent[$idempotencyKey])) {
            return $this->sent[$idempotencyKey];
        }
        $debit = (string) ($entry['total_debit']['amount'] ?? '0');
        $credit = (string) ($entry['total_credit']['amount'] ?? '0');
        $result = $debit === $credit
            ? ['accepted' => true, 'reference' => 'ERP-'.strtoupper(substr(hash('sha256', $idempotencyKey), 0, 10)), 'message' => 'ok']
            : ['accepted' => false, 'reference' => null, 'message' => 'El asiento no cuadra.'];
        $this->recorder?->record('fake_accounting_erp', 'send', (hrtime(true) - $start) / 1e6, 'success', null, ['key' => $idempotencyKey, 'accepted' => $result['accepted']]);

        return $this->sent[$idempotencyKey] = $result;
    }

    public function providerName(): string
    {
        return 'fake_accounting_erp';
    }

    public function isFake(): bool
    {
        return true;
    }
}
