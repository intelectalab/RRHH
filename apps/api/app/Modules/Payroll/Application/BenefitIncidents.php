<?php

namespace App\Modules\Payroll\Application;

use App\Shared\Payroll\BenefitPayrollCharges;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * BNF-5 · Los cargos de beneficios llegan al periodo abierto como incidencias con su origen (source benefit, tipo
 * benefit_enrollment y la inscripción). El monto lo da el puerto BenefitPayrollCharges; aquí solo se programa.
 *
 * Es idempotente: recalcular actualiza el monto de lo ya programado si cambió y deja sin efecto (rechazada, con
 * motivo) la incidencia de una inscripción que ya no genera cargo, sin borrar nada. Lo aplicado no se toca.
 */
final class BenefitIncidents
{
    public function __construct(private readonly BenefitPayrollCharges $charges) {}

    public function prepare(string $employmentId, string $periodId): int
    {
        $p = DB::table('payroll_periods')->where('id', $periodId)->first(['id', 'kind', 'status', 'starts_on', 'ends_on']);
        if ($p === null || (string) $p->kind !== 'regular' || in_array((string) $p->status, ['approved', 'closed', 'paid', 'accounted'], true)) {
            return 0;
        }
        $charges = $this->charges->charges($employmentId, substr((string) $p->starts_on, 0, 10), substr((string) $p->ends_on, 0, 10));
        $tenant = TenancyScope::requireTenant();

        return DB::transaction(function () use ($charges, $periodId, $employmentId, $tenant): int {
            $existing = DB::table('payroll_incidents')->where('payroll_period_id', $periodId)->where('employment_id', $employmentId)
                ->where('source', 'benefit')->where('source_type', 'benefit_enrollment')->whereNull('deleted_at')->lockForUpdate()->get();
            $seen = [];
            $written = 0;
            foreach ($charges as $c) {
                $match = $existing->first(fn (object $i): bool => (string) $i->source_id === $c['enrollment_id'] && (string) $i->payroll_concept_id === $c['concept_id']);
                if ($match !== null) {
                    $seen[] = (string) $match->id;
                    if (in_array((string) $match->status, ['pending', 'approved'], true) && (string) $match->amount !== $c['amount']) {
                        DB::table('payroll_incidents')->where('id', $match->id)->update(['amount' => $c['amount'], 'currency' => $c['currency']]);
                        $written++;
                    }

                    continue;
                }
                DB::table('payroll_incidents')->insert(['tenant_id' => $tenant, 'payroll_period_id' => $periodId, 'employment_id' => $employmentId,
                    'payroll_concept_id' => $c['concept_id'], 'amount' => $c['amount'], 'currency' => $c['currency'], 'source' => 'benefit',
                    'source_type' => 'benefit_enrollment', 'source_id' => $c['enrollment_id'], 'notes' => $c['benefit_name'], 'status' => 'approved']);
                $written++;
            }
            foreach ($existing as $i) {
                if (! in_array((string) $i->id, $seen, true) && in_array((string) $i->status, ['pending', 'approved'], true)) {
                    DB::table('payroll_incidents')->where('id', $i->id)->update(['status' => 'rejected', 'notes' => trim(((string) $i->notes).' · '.trans('payroll.incidents.benefit_without_charge'))]);
                    $written++;
                }
            }

            return $written;
        });
    }
}
