<?php

namespace App\Modules\Payroll\Application;

use App\Shared\Payroll\UnionPayrollCharges;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * SIN-2 · SIN-4 · Cuota sindical y cláusulas económicas de convenio como incidencias del periodo abierto (source
 * union, con el tipo y el registro de origen). El monto lo da el puerto UnionPayrollCharges; aquí solo se programa.
 * Idempotente como BenefitIncidents: recalcular ajusta el monto de lo programado y rechaza (con motivo, sin borrar) lo
 * que ya no corresponde, por ejemplo una desafiliación con fecha dentro del periodo. Lo aplicado no se toca.
 */
final class UnionIncidents
{
    public function __construct(private readonly UnionPayrollCharges $charges) {}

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
                ->where('source', 'union')->whereNull('deleted_at')->lockForUpdate()->get();
            $seen = [];
            $written = 0;
            foreach ($charges as $c) {
                $match = $existing->first(fn (\stdClass $i): bool => (string) $i->source_type === $c['source_type'] && (string) $i->source_id === $c['source_id']
                    && (string) $i->payroll_concept_id === $c['concept_id']);
                if ($match !== null) {
                    $seen[] = (string) $match->id;
                    if (in_array((string) $match->status, ['pending', 'approved'], true) && (string) $match->amount !== $c['amount']) {
                        DB::table('payroll_incidents')->where('id', $match->id)->update(['amount' => $c['amount'], 'currency' => $c['currency']]);
                        $written++;
                    }

                    continue;
                }
                DB::table('payroll_incidents')->insert(['tenant_id' => $tenant, 'payroll_period_id' => $periodId, 'employment_id' => $employmentId,
                    'payroll_concept_id' => $c['concept_id'], 'amount' => $c['amount'], 'currency' => $c['currency'], 'source' => 'union',
                    'source_type' => $c['source_type'], 'source_id' => $c['source_id'], 'notes' => $c['label'], 'status' => 'approved']);
                $written++;
            }
            foreach ($existing as $i) {
                if (! in_array((string) $i->id, $seen, true) && in_array((string) $i->status, ['pending', 'approved'], true)) {
                    DB::table('payroll_incidents')->where('id', $i->id)->update(['status' => 'rejected', 'notes' => trim(((string) $i->notes).' · '.trans('payroll.incidents.union_without_charge'))]);
                    $written++;
                }
            }

            return $written;
        });
    }
}
