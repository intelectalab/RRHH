<?php

namespace App\Modules\Payroll\Application\Payments;

use App\Modules\Payroll\Application\PayrollPayments;
use App\Modules\Payroll\Domain\PaymentBatchStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Integrations\Sync\ConnectorGateway;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * INT-3 · Envío de lotes de pago por la conexión directa del banco, con el archivo como alternativa.
 *
 * - Pedir el envío exige el lote generado (mismos abonos que el archivo); aprobarlo debe hacerlo otra persona (doble
 *   aprobación): recién ahí el lote pasa a «enviado» y la orden sale por la bandeja de salida.
 * - El suscriptor manda el lote con la clave del lote: si el banco no responde, el outbox reintenta y el banco no lo
 *   recibe dos veces (RN-INT-02). Mientras tanto el lote queda «pendiente de integración» visible (RN-INT-03) y el
 *   archivo sigue disponible para pagarlo a mano.
 * - Leer el resultado concilia el lote pago por pago: pagados, y rechazados con el motivo del banco; confirma el lote.
 * - Las cuentas y los montos solo viajan al adaptador; no van al evento ni a la auditoría.
 */
final class BankTransmissions
{
    public function __construct(
        private readonly PayrollPayments $payments,
        private readonly PaymentBatchStateMachine $machine,
        private readonly ConnectorGateway $gateway,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    public function request(string $batchId, mixed $integrationId, string $userId): array
    {
        $b = $this->payments->batch($batchId);
        if ($b->channel !== 'bank_file') {
            throw new AyniException('validation_failed', 422, (string) trans('integrations.bank.not_bank_channel'));
        }
        if ($b->status !== 'generated') {
            throw new AyniException('invalid_transition', 409, (string) trans('integrations.bank.not_generated'));
        }
        if ($b->transmission_status !== null) {
            throw new AyniException('invalid_transition', 409, (string) trans('integrations.bank.already_requested'));
        }
        $context = $this->gateway->context(is_string($integrationId) && preg_match('/^[0-9a-f-]{36}$/i', $integrationId) === 1 ? $integrationId : '00000000-0000-0000-0000-000000000000', $userId, ['bank']);
        if ($context->legalEntityId !== null && $context->legalEntityId !== (string) $b->legal_entity_id) {
            throw new AyniException('validation_failed', 422, (string) trans('integrations.errors.integration_unknown'),
                [['field' => 'integration_id', 'rule' => 'exists', 'message' => (string) trans('integrations.errors.integration_unknown')]]);
        }
        DB::transaction(function () use ($batchId, $context, $userId): void {
            DB::table('payroll_payment_batches')->where('id', $batchId)->update(['integration_id' => $context->integrationId, 'transmission_status' => 'pending_approval',
                'transmission_requested_by_user_id' => $userId, 'transmission_requested_at' => now(), 'transmission_error' => null, 'updated_at' => now()]);
            $this->audit->record('payroll_payment_batch.transmission_requested', 'payroll_payment_batch', $batchId, ['transmission_status' => null],
                ['transmission_status' => 'pending_approval', 'integration_id' => $context->integrationId]);
        });

        return $this->view($batchId);
    }

    /** @return array<string, mixed> */
    public function approve(string $batchId, string $userId): array
    {
        $b = $this->payments->batch($batchId);
        if ($b->transmission_status !== 'pending_approval') {
            throw new AyniException('invalid_transition', 409, (string) trans('integrations.bank.not_pending'));
        }
        if ((string) $b->transmission_requested_by_user_id === $userId) {
            throw new AyniException('same_approver', 409, (string) trans('integrations.bank.same_approver'));
        }
        $to = $this->machine->getNextState((string) $b->status, 'transmit');
        DB::transaction(function () use ($b, $batchId, $to, $userId): void {
            DB::table('payroll_payment_batches')->where('id', $batchId)->update(['status' => $to, 'transmission_status' => 'approved',
                'transmission_approved_by_user_id' => $userId, 'transmission_approved_at' => now(), 'updated_at' => now()]);
            $this->audit->record('payroll_payment_batch.transmission_approved', 'payroll_payment_batch', $batchId, ['status' => (string) $b->status, 'transmission_status' => 'pending_approval'],
                ['status' => $to, 'transmission_status' => 'approved']);
            $event = $this->outbox->record(DomainEventTypes::PAYMENT_BATCH_TRANSMISSION_APPROVED, 'payroll_payment_batch', $batchId,
                ['payroll_payment_batch_id' => $batchId, 'integration_id' => (string) $b->integration_id]);
            $this->outbox->deliverSoon($event);
        });

        return $this->view($batchId);
    }

    /** Envío al banco (suscriptor). Idempotente: un lote ya enviado no se reenvía y la clave del lote evita duplicar. */
    public function transmit(string $batchId): void
    {
        $b = $this->payments->batch($batchId);
        if (! in_array($b->transmission_status, ['approved', 'failed'], true) || $b->status !== 'sent') {
            return;
        }
        $context = $this->gateway->context((string) $b->integration_id, null, ['bank'], false);
        $items = [];
        foreach ($this->payments->bankItems($b) as $i) {
            $items[] = ['key' => (string) $i['reference'], 'name' => $i['name'], 'account_type' => $i['account_type'], 'account_number' => $i['account_number'],
                'interbank_code' => $i['interbank_code'], 'amount' => $i['amount'], 'currency' => $i['currency']];
        }
        $record = ['key' => $batchId, 'payment_date' => substr((string) $b->payment_date, 0, 10), 'currency' => (string) $b->currency, 'total' => (string) $b->total_amount, 'items' => $items];
        try {
            $result = $context->push('payment_batches', [$record], 'payment-batch:'.$batchId)[0] ?? null;
        } catch (Throwable $e) {
            DB::table('payroll_payment_batches')->where('id', $batchId)->update(['transmission_status' => 'failed', 'transmission_error' => mb_substr((string) trans('integrations.errors.provider_unavailable'), 0, 500), 'updated_at' => now()]);

            throw $e;
        }
        $ok = $result !== null && $result['ok'];
        DB::table('payroll_payment_batches')->where('id', $batchId)->update(['transmission_status' => $ok ? 'sent' : 'failed',
            'external_reference' => $ok ? $result['external_id'] : $b->external_reference, 'transmission_error' => $ok ? null : mb_substr((string) ($result['error'] ?? ''), 0, 500), 'updated_at' => now()]);
        $this->audit->record('payroll_payment_batch.transmitted', 'payroll_payment_batch', $batchId, ['transmission_status' => (string) $b->transmission_status],
            ['transmission_status' => $ok ? 'sent' : 'failed', 'external_reference' => $ok ? $result['external_id'] : null]);
    }

    /** @return array<string, mixed> */
    public function fetchResults(string $batchId, ?string $userId): array
    {
        $b = $this->payments->batch($batchId);
        if ($b->status !== 'sent' || $b->integration_id === null || $b->transmission_status !== 'sent') {
            throw new AyniException('invalid_transition', 409, (string) trans('integrations.bank.not_sent'));
        }
        $context = $this->gateway->context((string) $b->integration_id, $userId, ['bank'], false);
        $records = array_values(array_filter($context->pull('payment_results', $b->external_reference === null ? null : (string) $b->external_reference, ['batch_key' => $batchId])['records'],
            fn (array $r): bool => (string) ($r['batch_key'] ?? $batchId) === $batchId));
        if ($records === []) {
            throw new AyniException('bank_results_pending', 409, (string) trans('integrations.bank.no_results'));
        }
        $key = $b->kind === 'contractor' ? 'contractor_invoice_id' : 'employment_id';
        $items = DB::table('payroll_payment_items')->where('payroll_payment_batch_id', $batchId)->get(['id', $key])->keyBy('id');
        $rejected = [];
        foreach ($records as $r) {
            $item = $items[(string) ($r['key'] ?? '')] ?? null;
            if ($item === null) {
                continue;
            }
            if (($r['status'] ?? 'paid') === 'rejected') {
                $rejected[] = [$key => (string) $item->{$key}, 'reason' => mb_substr((string) ($r['reason'] ?? trans('integrations.bank.rejected_by_bank')), 0, 300)];
            }
        }
        $result = $this->payments->confirm($batchId, $userId, (string) ($b->external_reference ?? 'H2H-'.$batchId), null, $rejected);
        DB::transaction(function () use ($records, $items, $batchId): void {
            foreach ($records as $r) {
                if (isset($items[(string) ($r['key'] ?? '')]) && isset($r['reference'])) {
                    DB::table('payroll_payment_items')->where('id', (string) $r['key'])->update(['reference' => mb_substr((string) $r['reference'], 0, 120), 'updated_at' => now()]);
                }
            }
            DB::table('payroll_payment_batches')->where('id', $batchId)->update(['transmission_status' => 'reconciled', 'updated_at' => now()]);
        });

        return $result + ['transmission' => $this->transmission($batchId)];
    }

    /** @return array<string, mixed> */
    public function view(string $batchId): array
    {
        return $this->payments->show($batchId, false, false) + ['transmission' => $this->transmission($batchId)];
    }

    /** @return array<string, mixed> */
    public function transmission(string $batchId): array
    {
        $b = $this->payments->batch($batchId);

        return ['integration_id' => $b->integration_id, 'status' => $b->transmission_status, 'requested_by_user_id' => $b->transmission_requested_by_user_id,
            'requested_at' => $b->transmission_requested_at, 'approved_by_user_id' => $b->transmission_approved_by_user_id, 'approved_at' => $b->transmission_approved_at,
            'error' => $b->transmission_error];
    }
}
