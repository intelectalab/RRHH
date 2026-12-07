<?php

namespace App\Modules\Payroll\Application\Loans;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Security\FieldCipher;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * PRE-5 · Pago de adelantos por billetera digital (RN-PRE-09). Ordenar el pago no llama al proveedor: deja el
 * adelanto «pendiente de pago» con su medio (billetera, proveedor y cuenta enmascarada) y un evento en outbox en la
 * misma transacción. El suscriptor llama al adaptador con la clave de idempotencia del adelanto, así un reintento no
 * paga dos veces. Con la confirmación, el adelanto pasa a «Pagado» (su descuento queda en el periodo); con el
 * rechazo, se revierte: queda cancelado, sin descuento, con el motivo del proveedor. Los pendientes se concilian.
 */
final class WalletPayouts
{
    public function __construct(
        private readonly SalaryAdvances $advances,
        private readonly IntegrationManager $integrations,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function request(string $id, ?string $userId): array
    {
        return DB::transaction(function () use ($id): array {
            $a = DB::table('salary_advances')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($a === null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if ((string) $a->status !== 'approved' || $a->payout_status === 'pending') {
                throw new InvalidTransitionException((string) $a->status, $this->advances->allowed((string) $a->status));
            }
            if ((string) $a->payout_channel !== 'wallet') {
                throw new AyniException('payout_channel_not_wallet', 422, (string) trans('payroll.advances.not_wallet'));
            }
            $account = $this->walletAccount((string) $a->employment_id);
            DB::table('salary_advances')->where('id', $id)->update(['payout_status' => 'pending', 'payout_provider' => $this->integrations->wallet()->providerName(),
                'payout_account_masked' => $account['masked'], 'payout_requested_at' => now(), 'payout_failure_reason' => null, 'payout_external_id' => null]);
            $this->audit->record('salary_advance.payout_requested', 'salary_advance', $id, ['payout_status' => $a->payout_status],
                ['payout_status' => 'pending', 'channel' => 'wallet', 'account' => $account['masked']]);
            $this->outbox->record(DomainEventTypes::ADVANCE_PAYOUT_REQUESTED, 'salary_advance', $id, ['advance_id' => $id, 'employment_id' => (string) $a->employment_id]);

            return $this->advances->show($id);
        });
    }

    /** Suscriptor: ordena el pago al proveedor (idempotente por adelanto) y aplica la respuesta. */
    public function process(string $id): void
    {
        $a = DB::table('salary_advances')->where('id', $id)->whereNull('deleted_at')->first();
        if ($a === null || $a->payout_status !== 'pending' || (string) $a->status !== 'approved') {
            return;
        }
        $account = $this->walletAccount((string) $a->employment_id);
        $amount = (string) BigDecimal::of((string) ($a->approved_amount ?? $a->requested_amount))->toScale(2);
        $result = $this->integrations->wallet()->pay('salary_advance:'.$id, $account['number'], $amount, (string) $a->currency,
            (string) trans('payroll.advances.wallet_description', ['period' => (string) $a->period_code]));
        $this->apply($id, $result);
    }

    /**
     * Concilia los pagos que quedaron pendientes con el estado que informa el proveedor.
     *
     * @return int adelantos resueltos
     */
    public function reconcile(): int
    {
        $done = 0;
        foreach (DB::table('salary_advances')->whereNull('deleted_at')->where('status', 'approved')->where('payout_status', 'pending')
            ->whereNotNull('payout_external_id')->pluck('payout_external_id', 'id') as $id => $external) {
            $result = $this->integrations->wallet()->status((string) $external);
            if ($result['status'] !== 'pending') {
                $this->apply((string) $id, $result);
                $done++;
            }
        }

        return $done;
    }

    /**
     * @param  array{status: 'confirmed'|'rejected'|'pending', external_id: string, reason: string|null}  $result
     */
    private function apply(string $id, array $result): void
    {
        DB::transaction(function () use ($id, $result): void {
            $a = DB::table('salary_advances')->where('id', $id)->lockForUpdate()->first();
            if ($a === null || $a->payout_status !== 'pending' || (string) $a->status !== 'approved') {
                return;
            }
            if ($result['status'] === 'pending') {
                DB::table('salary_advances')->where('id', $id)->update(['payout_external_id' => $result['external_id']]);

                return;
            }
            if ($result['status'] === 'confirmed') {
                DB::table('salary_advances')->where('id', $id)->update(['payout_status' => 'confirmed', 'payout_external_id' => $result['external_id']]);
                // RN-PRE-09 · Solo con la confirmación del proveedor el adelanto queda pagado.
                $this->advances->transition($id, 'pay', null, null, $result['external_id']);

                return;
            }
            $reason = (string) ($result['reason'] ?? 'rejected');
            DB::table('salary_advances')->where('id', $id)->update(['payout_status' => 'rejected', 'payout_external_id' => $result['external_id'], 'payout_failure_reason' => $reason]);
            // El rechazo revierte el adelanto: no se pagó, así que no hay nada que descontar.
            $this->advances->transition($id, 'cancel', null, (string) trans('payroll.advances.wallet_rejected', ['reason' => $reason]));
            $this->outbox->record(DomainEventTypes::ADVANCE_PAYOUT_REJECTED, 'salary_advance', $id, ['advance_id' => $id, 'employment_id' => (string) $a->employment_id, 'reason' => $reason]);
        });
    }

    /**
     * Billetera activa del trabajador (person_bank_accounts de tipo wallet).
     *
     * @return array{number: string, masked: string}
     */
    private function walletAccount(string $employmentId): array
    {
        $enc = DB::table('person_bank_accounts')->where('employment_id', $employmentId)->whereNull('deleted_at')->where('account_type', 'wallet')
            ->where('status', 'active')->orderByDesc('created_at')->value('account_number_enc');
        if ($enc === null) {
            throw new AyniException('no_wallet_account', 422, (string) trans('payroll.advances.no_wallet_account'));
        }
        $number = FieldCipher::decrypt((string) $enc);

        return ['number' => $number, 'masked' => str_repeat('•', max(0, mb_strlen($number) - 4)).mb_substr($number, -4)];
    }
}
