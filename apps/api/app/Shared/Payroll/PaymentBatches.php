<?php

namespace App\Shared\Payroll;

/**
 * GAS-6 · Puerto del lote de pagos de nómina para los módulos que originan pagos propios (reembolso de gastos):
 * mostrar, generar y descargar el archivo bancario con los formatos configurados, confirmar y anular. El módulo de
 * nómina lo implementa; quien lo usa crea los abonos del lote (tipo propio) y valida su alcance antes de llamar.
 */
interface PaymentBatches
{
    /** @return array<string, mixed> */
    public function show(string $batchId, bool $amounts, bool $withItems = true): array;

    /** @return array<string, mixed> */
    public function generate(string $batchId, ?string $userId, string $format = 'generic_csv'): array;

    /** @return array{name: string, mime: string, contents: string} */
    public function download(string $batchId, ?string $userId): array;

    /**
     * @param  list<array<string, string>>  $rejected
     * @return array<string, mixed>
     */
    public function confirm(string $batchId, ?string $userId, string $reference, ?string $paymentDate, array $rejected): array;

    /** @return array<string, mixed> */
    public function cancel(string $batchId, ?string $reason): array;
}
