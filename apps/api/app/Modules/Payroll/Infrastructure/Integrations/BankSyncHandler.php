<?php

namespace App\Modules\Payroll\Infrastructure\Integrations;

use App\Modules\Payroll\Application\Payments\BankTransmissions;
use App\Shared\Exceptions\AyniException;
use App\Shared\Integrations\Sync\SyncContext;
use App\Shared\Integrations\Sync\SyncHandler;
use Illuminate\Support\Facades\DB;

/** INT-3 · Sincronización del banco: lee el resultado de los lotes enviados por esta conexión y los concilia. */
final class BankSyncHandler implements SyncHandler
{
    public function __construct(private readonly BankTransmissions $transmissions) {}

    public function categories(): array
    {
        return ['bank'];
    }

    public function resources(): array
    {
        return ['payment_results'];
    }

    public function direction(string $resource): string
    {
        return 'inbound';
    }

    public function run(SyncContext $context, string $resource): array
    {
        $total = 0;
        $log = [];
        foreach (DB::table('payroll_payment_batches')->where('integration_id', $context->integrationId)->where('status', 'sent')->where('transmission_status', 'sent')->pluck('id') as $id) {
            try {
                $this->transmissions->fetchResults((string) $id, $context->userId);
                $total++;
            } catch (AyniException $e) {
                $log[] = ['key' => (string) $id, 'message' => $e->getMessage()];
            }
        }

        return ['total' => $total, 'failed' => 0, 'log' => $log];
    }
}
