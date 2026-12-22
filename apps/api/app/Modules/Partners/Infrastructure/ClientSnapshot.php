<?php

namespace App\Modules\Partners\Infrastructure;

use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * EST-1 · EST-4 · RN-EST-05 · Lo que el tablero de cartera ve de una organización cliente: solo estados, conteos y
 * fechas (nunca montos). Se llama ya dentro del contexto de esa organización (ClientWorkspace::read).
 */
final class ClientSnapshot
{
    /**
     * @return array{headcount: int, payroll_period: string|null, payroll_status: string|null, pending_filings: int, next_deadline: string|null, compliance: string}
     */
    public function summary(): array
    {
        $today = LocalDate::string();
        $period = DB::table('payroll_periods')->where('kind', 'regular')->orderByDesc('period_year')->orderByDesc('period_number')
            ->first(['period_year', 'period_number', 'status']);
        $deadlines = array_filter([
            DB::table('compliance_obligations')->whereNull('deleted_at')->where('applies', true)->whereIn('status', ['at_risk', 'non_compliant', 'unknown'])
                ->whereNotNull('due_on')->min('due_on'),
            DB::table('statutory_filings')->whereNotIn('status', ['submitted', 'accepted', 'rectified'])->whereNotNull('due_on')->min('due_on'),
        ]);

        return [
            'headcount' => DB::table('employments')->whereNull('deleted_at')->where('status', 'active')->count(),
            'payroll_period' => $period === null ? null : sprintf('%04d-%02d', $period->period_year, $period->period_number),
            'payroll_status' => $period === null ? null : (string) $period->status,
            'pending_filings' => DB::table('statutory_filings')->whereNotIn('status', ['submitted', 'accepted', 'rectified'])->count(),
            'next_deadline' => $deadlines === [] ? null : (string) min($deadlines),
            'compliance' => $this->light($today),
        ];
    }

    /**
     * Vencimientos de la organización: obligaciones de cumplimiento y declaraciones aún no presentadas.
     *
     * @return list<array{kind: string, id: string, name: string, legal_entity_id: string, due_on: string|null, status: string, link: string}>
     */
    public function deadlines(): array
    {
        $items = [];
        foreach (DB::table('compliance_obligations')->whereNull('deleted_at')->where('applies', true)
            ->whereIn('status', ['at_risk', 'non_compliant', 'unknown'])->get(['id', 'name', 'legal_entity_id', 'due_on', 'status']) as $o) {
            $items[] = ['kind' => 'obligation', 'id' => (string) $o->id, 'name' => (string) $o->name, 'legal_entity_id' => (string) $o->legal_entity_id,
                'due_on' => $o->due_on === null ? null : (string) $o->due_on, 'status' => (string) $o->status, 'link' => '/cumplimiento?obligacion='.$o->id];
        }
        foreach (DB::table('statutory_filings')->whereNotIn('status', ['submitted', 'accepted', 'rectified'])
            ->get(['id', 'kind', 'period_code', 'legal_entity_id', 'due_on', 'status']) as $f) {
            $items[] = ['kind' => 'filing', 'id' => (string) $f->id, 'name' => strtoupper((string) $f->kind).' '.$f->period_code,
                'legal_entity_id' => (string) $f->legal_entity_id, 'due_on' => $f->due_on === null ? null : (string) $f->due_on,
                'status' => (string) $f->status, 'link' => '/nomina/declaraciones?archivo='.$f->id];
        }

        return $items;
    }

    /** Semáforo de cumplimiento: rojo si hay algo incumplido o vencido, ámbar si hay riesgo o sin evaluar, verde si no. */
    private function light(string $today): string
    {
        $q = DB::table('compliance_obligations')->whereNull('deleted_at')->where('applies', true);
        if ((clone $q)->where('status', 'non_compliant')->exists() || (clone $q)->where('status', '<>', 'compliant')->where('due_on', '<', $today)->exists()) {
            return 'red';
        }

        return (clone $q)->whereIn('status', ['at_risk', 'unknown'])->exists() ? 'amber' : 'green';
    }
}
