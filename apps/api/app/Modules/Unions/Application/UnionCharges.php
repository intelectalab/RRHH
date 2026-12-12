<?php

namespace App\Modules\Unions\Application;

use App\Shared\Payroll\UnionPayrollCharges;
use App\Shared\Permissions\ModuleGate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SIN-2 · SIN-4 · Cargos sindicales de una relación en un periodo (puerto UnionPayrollCharges).
 *
 *  - Cuota: afiliación vigente en el rango, sindicato activo, autorización del trabajador con su documento
 *    (RN-SIN-01). Monto fijo del sindicato o porcentaje del sueldo base vigente al cierre del rango, proporcional a los
 *    días de afiliación dentro del rango (RN-SIN-02: la desafiliación corta el descuento desde su fecha). Concepto: el
 *    del sindicato o, si no tiene, el concepto cuota_sindical del paquete Perú.
 *  - Cláusulas económicas: convenio activo, cláusula con concepto y monto, vigencia de la cláusula (o del convenio)
 *    dentro del rango y trabajador del ámbito (RN-SIN-04): afiliados al sindicato o todos los de la empresa, y los
 *    filtros del ámbito (sedes, unidades, puestos) sobre la asignación vigente al cierre del rango. El monto de la
 *    cláusula es el del periodo; no se prorratea.
 *  - Sin el módulo contratado no hay cargos.
 */
final class UnionCharges implements UnionPayrollCharges
{
    public function __construct(private readonly ModuleGate $modules) {}

    public function charges(string $employmentId, string $from, string $to): array
    {
        if ($this->modules->accessTo('compliance') === ModuleGate::NONE) {
            return [];
        }

        return array_merge($this->dues($employmentId, $from, $to), $this->clauses($employmentId, $from, $to));
    }

    /** @return list<array{source_type: 'union_membership', source_id: string, label: string, concept_id: string, amount: string, currency: string}> */
    private function dues(string $employmentId, string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        $days = (int) $start->diffInDays($end) + 1;
        $default = DB::table('payroll_concepts')->where('code', 'cuota_sindical')->whereNull('deleted_at')->value('id');
        $rows = DB::table('union_memberships as m')->join('unions as u', 'u.id', '=', 'm.union_id')
            ->where('m.employment_id', $employmentId)->whereNull('m.deleted_at')->whereNull('u.deleted_at')->where('u.status', 'active')
            ->where('m.dues_authorized', true)->whereNotNull('m.authorization_document_id')
            ->where('m.valid_from', '<=', $to)->where(fn ($q) => $q->whereNull('m.valid_to')->orWhere('m.valid_to', '>=', $from))
            ->get(['m.id', 'm.valid_from', 'm.valid_to', 'u.name', 'u.dues_concept_id', 'u.dues_calculation', 'u.dues_amount', 'u.dues_percentage', 'u.currency']);
        $out = [];
        foreach ($rows as $r) {
            $concept = $r->dues_concept_id ?? $default;
            if ($concept === null) {
                continue;
            }
            $a = max($start, CarbonImmutable::parse((string) $r->valid_from));
            $b = $r->valid_to === null ? $end : min($end, CarbonImmutable::parse((string) $r->valid_to));
            $active = (int) $a->diffInDays($b, false) + 1;
            if ($active <= 0) {
                continue;
            }
            if ((string) $r->dues_calculation === 'percentage') {
                $comp = DB::table('employment_compensations')->where('employment_id', $employmentId)->whereNull('deleted_at')->where('valid_from', '<=', $to)
                    ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $to))->orderByDesc('valid_from')->first(['base_salary', 'currency']);
                if ($comp === null || $r->dues_percentage === null) {
                    continue;
                }
                $monthly = BigDecimal::of((string) $comp->base_salary)->multipliedBy((string) $r->dues_percentage)->dividedBy(100, 4, RoundingMode::HALF_UP);
                $currency = (string) $comp->currency;
            } else {
                if ($r->dues_amount === null) {
                    continue;
                }
                $monthly = BigDecimal::of((string) $r->dues_amount);
                $currency = (string) ($r->currency ?? 'PEN');
            }
            $amount = $monthly->multipliedBy($active)->dividedBy($days, 2, RoundingMode::HALF_UP);
            if ($amount->isPositive()) {
                $out[] = ['source_type' => 'union_membership', 'source_id' => (string) $r->id, 'label' => (string) trans('unions.dues_label', ['union' => (string) $r->name]),
                    'concept_id' => (string) $concept, 'amount' => (string) $amount, 'currency' => $currency];
            }
        }

        return $out;
    }

    /** @return list<array{source_type: 'collective_agreement_clause', source_id: string, label: string, concept_id: string, amount: string, currency: string}> */
    private function clauses(string $employmentId, string $from, string $to): array
    {
        $employment = DB::table('employments')->where('id', $employmentId)->first(['legal_entity_id']);
        if ($employment === null) {
            return [];
        }
        $rows = DB::table('collective_agreement_clauses as c')->join('collective_agreements as a', 'a.id', '=', 'c.collective_agreement_id')
            ->where('a.status', 'active')->whereNull('a.deleted_at')->where('a.legal_entity_id', $employment->legal_entity_id)
            ->where('c.kind', 'economic')->whereNotNull('c.payroll_concept_id')->whereNotNull('c.amount')
            ->whereRaw('COALESCE(c.valid_from, a.valid_from) <= ?::date', [$to])->whereRaw('(COALESCE(c.valid_to, a.valid_to) IS NULL OR COALESCE(c.valid_to, a.valid_to) >= ?::date)', [$from])
            ->whereRaw('a.valid_from <= ?::date', [$to])->whereRaw('(a.valid_to IS NULL OR a.valid_to >= ?::date)', [$from])
            ->get(['c.id', 'c.title', 'c.payroll_concept_id', 'c.amount', 'c.currency', 'a.id as agreement_id', 'a.title as agreement', 'a.union_id', 'a.coverage', 'a.scope_filters']);
        $out = [];
        foreach ($rows as $r) {
            if (! $this->inScope($employmentId, $r, $from, $to)) {
                continue;
            }
            $out[] = ['source_type' => 'collective_agreement_clause', 'source_id' => (string) $r->id,
                'label' => (string) trans('unions.clause_label', ['clause' => (string) $r->title, 'agreement' => (string) $r->agreement]),
                'concept_id' => (string) $r->payroll_concept_id, 'amount' => (string) BigDecimal::of((string) $r->amount)->toScale(2), 'currency' => (string) ($r->currency ?? 'PEN')];
        }

        return $out;
    }

    /**
     * El trabajador está en el ámbito del convenio en el rango (RN-SIN-04).
     */
    public function inScope(string $employmentId, \stdClass $agreement, string $from, string $to): bool
    {
        if ((string) $agreement->coverage === 'members_only') {
            $member = DB::table('union_memberships')->where('employment_id', $employmentId)->where('union_id', $agreement->union_id)->whereNull('deleted_at')
                ->where('valid_from', '<=', $to)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))->exists();
            if (! $member) {
                return false;
            }
        }
        $filters = json_decode((string) ($agreement->scope_filters ?? 'null'), true);
        if (! is_array($filters) || $filters === []) {
            return true;
        }
        $a = DB::table('employment_assignments')->where('employment_id', $employmentId)->whereNull('deleted_at')->where('valid_from', '<=', $to)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $to))->orderByDesc('valid_from')->first(['site_id', 'org_unit_id', 'job_profile_id']);
        if ($a === null) {
            return false;
        }
        foreach (['site_ids' => 'site_id', 'org_unit_ids' => 'org_unit_id', 'job_profile_ids' => 'job_profile_id'] as $key => $col) {
            $list = $filters[$key] ?? [];
            if (is_array($list) && $list !== [] && ! in_array((string) $a->{$col}, $list, true)) {
                return false;
            }
        }

        return true;
    }
}
