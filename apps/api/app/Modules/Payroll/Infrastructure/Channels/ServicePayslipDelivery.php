<?php

namespace App\Modules\Payroll\Infrastructure\Channels;

use App\Modules\Payroll\Application\Payslips\Payslips;
use App\Shared\Exceptions\AyniException;
use App\Shared\Payroll\PayslipDelivery;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * WHA-3 · Entrega de la boleta por WhatsApp: el colaborador abre el PDF con un enlace de un solo uso. Abrirlo cuenta
 * como vista y descarga del titular (RN-BOL-02, el mismo registro que el portal), deja la entrega por el canal en
 * payslip_deliveries y el acceso a datos de sueldo en el registro de accesos (RN-BOL-06).
 */
final class ServicePayslipDelivery implements PayslipDelivery
{
    private const VISIBLE = ['published', 'viewed', 'acknowledged'];

    public function __construct(private readonly Payslips $payslips) {}

    public function latestFor(array $employmentIds): ?array
    {
        if ($employmentIds === []) {
            return null;
        }
        $p = DB::table('payslips AS s')->join('payroll_periods AS pp', 'pp.id', '=', 's.payroll_period_id')
            ->whereIn('s.employment_id', $employmentIds)->whereIn('s.status', self::VISIBLE)
            ->orderByDesc('pp.ends_on')->orderByDesc('s.created_at')
            ->first(['s.id', 's.number', 'pp.period_year', 'pp.period_number', 'pp.kind']);
        if ($p === null) {
            return null;
        }

        return ['id' => (string) $p->id, 'number' => (string) $p->number, 'period' => (string) trans('payroll.payslips.period_label', [
            'year' => (string) $p->period_year, 'number' => sprintf('%02d', (int) $p->period_number), 'kind' => (string) trans('payroll.payslips.period_kinds.'.$p->kind),
        ])];
    }

    public function openFor(string $payslipId, string $userId, string $channel, ?string $ip): array
    {
        $p = DB::table('payslips AS s')->join('employments AS e', 'e.id', '=', 's.employment_id')->join('users AS u', 'u.person_id', '=', 'e.person_id')
            ->where('s.id', $payslipId)->where('u.id', $userId)->whereIn('s.status', self::VISIBLE)->first(['s.id', 's.employment_id']);
        if ($p === null) {
            throw new AyniException('not_found', 404);
        }
        $file = $this->payslips->file($payslipId, $userId);
        DB::transaction(function () use ($p, $payslipId, $userId, $channel, $ip): void {
            $this->payslips->recordView($payslipId, true, $ip);
            DB::table('payslip_deliveries')->upsert([[
                'tenant_id' => TenancyScope::requireTenant(), 'payslip_id' => $payslipId, 'employment_id' => $p->employment_id, 'channel' => $channel,
                'status' => 'viewed', 'published_at' => now(), 'first_viewed_at' => now(), 'downloaded_at' => now(), 'first_viewed_ip' => $ip,
            ]], ['tenant_id', 'payslip_id', 'channel'], ['downloaded_at', 'updated_at']);
            $this->payslips->logAccess($payslipId, $userId, 'download', $ip);
        });

        return $file;
    }
}
