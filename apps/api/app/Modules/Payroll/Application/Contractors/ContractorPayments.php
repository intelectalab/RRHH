<?php

namespace App\Modules\Payroll\Application\Contractors;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * LOC-3 · Pago de recibos por honorarios con los mismos lotes y archivos bancarios que la planilla
 * (payroll_payment_batches de tipo «contractor»).
 *
 * - Solo entran recibos con conformidad (RN-LOC-03) que no estén ya en un lote vigente; la retención se recalcula a la
 *   fecha de pago con los parámetros y la suspensión vigentes, y el abono es el neto.
 * - Un lote por banco y moneda, con un abono por recibo a la cuenta del prestador. Quien no tiene cuenta registrada se
 *   lista aparte (no se arma el lote con él).
 * - Al confirmar el lote (PayrollPayments::confirm), los abonos pagados dejan sus recibos pagados con la referencia
 *   del banco; los rechazados vuelven a estar disponibles para otro lote.
 */
final class ContractorPayments
{
    public function __construct(
        private readonly ContractorInvoices $invoices,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>|null  $invoiceIds
     * @return array{batches: list<string>, without_account: list<array<string, mixed>>}
     */
    public function prepare(string $legalEntityId, string $paymentDate, ?array $invoiceIds, ?string $userId): array
    {
        return DB::transaction(function () use ($legalEntityId, $paymentDate, $invoiceIds, $userId): array {
            $q = DB::table('contractor_invoices AS i')->join('contractors AS c', 'c.id', '=', 'i.contractor_id')
                ->where('c.legal_entity_id', $legalEntityId)->whereNull('c.deleted_at')
                ->whereNotExists(fn ($s) => $s->from('payroll_payment_items AS pi')->join('payroll_payment_batches AS b', 'b.id', '=', 'pi.payroll_payment_batch_id')
                    ->whereColumn('pi.contractor_invoice_id', 'i.id')->whereNotIn('b.status', ['cancelled', 'rejected'])->whereNotIn('pi.status', ['rejected', 'returned']))
                ->lockForUpdate();
            if ($invoiceIds !== null) {
                $rows = (clone $q)->whereIn('i.id', $invoiceIds)->get(['i.*', 'c.bank_code', 'c.bank_account_number_enc', 'c.bank_currency', 'c.business_name']);
                if ($rows->count() !== count(array_unique($invoiceIds))) {
                    throw new AyniException('validation_failed', 422, (string) trans('contractors.invoice_not_payable'),
                        [['field' => 'invoice_ids', 'rule' => 'exists', 'message' => (string) trans('contractors.invoice_not_payable')]]);
                }
                // RN-LOC-03 · Sin conformidad del responsable del servicio, el recibo no entra al lote de pago.
                $notApproved = $rows->filter(fn ($r) => (string) $r->status !== 'approved');
                if ($notApproved->isNotEmpty()) {
                    throw new AyniException('validation_failed', 422, (string) trans('contractors.not_approved'),
                        array_values($notApproved->map(fn ($r) => ['field' => 'invoice_ids.'.$r->id, 'rule' => 'not_approved', 'message' => (string) trans('contractors.not_approved')])->all()));
                }
            } else {
                $rows = (clone $q)->where('i.status', 'approved')->get(['i.*', 'c.bank_code', 'c.bank_account_number_enc', 'c.bank_currency', 'c.business_name']);
            }
            if ($rows->isEmpty()) {
                throw new AyniException('nothing_to_pay', 409, (string) trans('contractors.nothing_to_pay'));
            }
            $groups = [];
            $without = [];
            foreach ($rows as $r) {
                if ($r->bank_account_number_enc === null) {
                    $without[] = ['contractor_invoice_id' => (string) $r->id, 'contractor_id' => (string) $r->contractor_id, 'contractor_name' => $r->business_name];

                    continue;
                }
                $amounts = $this->invoices->prepareForPayment($r, $paymentDate);
                $key = ($r->bank_code ?? '').'|'.trim((string) $r->currency);
                $groups[$key][] = ['id' => (string) $r->id, 'net' => $amounts['net'], 'currency' => trim((string) $r->currency), 'bank_code' => $r->bank_code];
            }
            $tenant = TenancyScope::requireTenant();
            $batches = [];
            foreach ($groups as $items) {
                $total = BigDecimal::zero();
                foreach ($items as $it) {
                    $total = $total->plus(BigDecimal::of($it['net']));
                }
                $batchId = (string) DB::table('payroll_payment_batches')->insertGetId([
                    'tenant_id' => $tenant, 'payroll_period_id' => null, 'legal_entity_id' => $legalEntityId, 'kind' => 'contractor', 'channel' => 'bank_file',
                    'bank_code' => $items[0]['bank_code'], 'status' => 'draft', 'total_amount' => (string) $total->toScale(2), 'currency' => $items[0]['currency'],
                    'payment_date' => $paymentDate, 'items_count' => count($items), 'generated_by_user_id' => $userId,
                ]);
                foreach ($items as $it) {
                    DB::table('payroll_payment_items')->insert(['tenant_id' => $tenant, 'payroll_payment_batch_id' => $batchId, 'employment_id' => null,
                        'contractor_invoice_id' => $it['id'], 'amount' => $it['net'], 'currency' => $it['currency'], 'status' => 'pending']);
                }
                $this->audit->record('payroll_payment_batch.prepared', 'payroll_payment_batch', $batchId, null,
                    ['kind' => 'contractor', 'items' => count($items), 'payment_date' => $paymentDate]);
                $batches[] = $batchId;
            }

            return ['batches' => $batches, 'without_account' => $without];
        });
    }

    /**
     * Abonos del lote para el archivo bancario: la cuenta registrada del prestador.
     *
     * @return list<array{employee_code: string|null, document_number: string|null, name: string, account_type: string, account_number: string, interbank_code: string|null, amount: string, currency: string, reference: string}>
     */
    public function bankItems(string $batchId): array
    {
        $rows = DB::table('payroll_payment_items AS pi')->join('contractor_invoices AS i', 'i.id', '=', 'pi.contractor_invoice_id')
            ->join('contractors AS c', 'c.id', '=', 'i.contractor_id')->leftJoin('people AS p', 'p.id', '=', 'c.person_id')
            ->where('pi.payroll_payment_batch_id', $batchId)->orderBy('c.business_name')->orderBy('pi.id')
            ->get(['pi.id', 'pi.amount', 'pi.currency', 'c.tax_id_enc', 'c.business_name', 'c.bank_account_type', 'c.bank_account_number_enc', 'c.bank_interbank_code_enc',
                'p.first_names', 'p.paternal_surname', 'p.maternal_surname']);
        $items = [];
        foreach ($rows as $r) {
            if ($r->bank_account_number_enc === null) {
                throw new AyniException('account_changed', 409, (string) trans('payroll.payments.account_changed'));
            }
            $name = $r->paternal_surname !== null ? trim($r->paternal_surname.' '.($r->maternal_surname ?? '').' '.$r->first_names) : (string) $r->business_name;
            $items[] = [
                'employee_code' => null, 'document_number' => FieldCipher::decrypt((string) $r->tax_id_enc), 'name' => $name,
                'account_type' => (string) ($r->bank_account_type ?? 'savings'), 'account_number' => FieldCipher::decrypt((string) $r->bank_account_number_enc),
                'interbank_code' => $r->bank_interbank_code_enc === null ? null : FieldCipher::decrypt((string) $r->bank_interbank_code_enc),
                'amount' => (string) BigDecimal::of((string) $r->amount)->toScale(2), 'currency' => trim((string) $r->currency), 'reference' => (string) $r->id,
            ];
        }

        return $items;
    }

    /**
     * Confirmación del banco: los abonos pagados dejan sus recibos pagados (dentro de la misma transacción del lote).
     */
    public function settleBatch(string $batchId, string $paymentDate, string $reference): void
    {
        $paid = DB::table('payroll_payment_items')->where('payroll_payment_batch_id', $batchId)->where('status', 'paid')->whereNotNull('contractor_invoice_id')->get(['id', 'contractor_invoice_id']);
        foreach ($paid as $p) {
            $i = DB::table('contractor_invoices')->where('id', $p->contractor_invoice_id)->lockForUpdate()->first();
            if ($i !== null && (string) $i->status === 'approved') {
                $this->invoices->settle($i, $paymentDate, $reference, (string) $p->id);
            }
        }
    }

    /**
     * Abonos del lote para mostrarlos (nombre del prestador, número del recibo).
     *
     * @return list<array<string, mixed>>
     */
    public function batchItems(string $batchId, bool $amounts): array
    {
        $rows = DB::table('payroll_payment_items AS pi')->join('contractor_invoices AS i', 'i.id', '=', 'pi.contractor_invoice_id')
            ->join('contractors AS c', 'c.id', '=', 'i.contractor_id')->where('pi.payroll_payment_batch_id', $batchId)->orderBy('c.business_name')->orderBy('pi.id')
            ->get(['pi.id', 'pi.amount', 'pi.currency', 'pi.status', 'pi.rejection_reason', 'i.id AS invoice_id', 'i.invoice_series', 'i.invoice_number', 'c.business_name']);

        return array_values($rows->map(fn ($r): array => array_filter([
            'id' => (string) $r->id, 'contractor_invoice_id' => (string) $r->invoice_id, 'employee_name' => (string) $r->business_name,
            'invoice_number' => $r->invoice_series === null ? (string) $r->invoice_number : $r->invoice_series.'-'.$r->invoice_number,
            'status' => (string) $r->status, 'rejection_reason' => $r->rejection_reason,
            'amount' => $amounts ? ['amount' => (string) BigDecimal::of((string) $r->amount)->toScale(2), 'currency' => trim((string) $r->currency)] : null,
        ], fn ($v) => $v !== null))->all());
    }
}
