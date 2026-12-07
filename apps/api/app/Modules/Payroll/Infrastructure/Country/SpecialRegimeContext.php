<?php

namespace App\Modules\Payroll\Infrastructure\Country;

use App\Modules\Payroll\Infrastructure\BenefitBases;
use App\Modules\Payroll\Infrastructure\PayrollParameters;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * NOM-11 · NOM-12 · Datos de los regímenes especiales del paquete Perú que el contexto de cálculo necesita
 * (docs/18 §4.3, §4.4 y §4.7). El núcleo no conoce los regímenes: pregunta por la estrategia del régimen
 * («construccion_civil», «agraria») y esta clase lee sus fuentes con vigencia.
 *
 * - Construcción civil: la asignación a obra con su categoría y especialidad (pe_construction_assignments). Solo
 *   aplica el régimen si la obra supera el costo mínimo en UIT (RN-PE-CC-01): si no, la relación va por el
 *   régimen por defecto del país. La tabla salarial vigente parte el periodo cuando cambia (RN-PE-CC-03).
 * - Agrario: la opción del trabajador sobre la gratificación y la CTS (RN-PE-AGR-02) y el tramo de la razón
 *   social para el aporte a EsSalud (RN-PE-AGR-06).
 */
final class SpecialRegimeContext
{
    public const CONSTRUCTION = 'construccion_civil';

    public const AGRARIAN = 'agraria';

    /** Parámetro ancla de la tabla salarial de construcción civil (tablas_salariales.php). */
    public const CC_TABLE_ANCHOR = 'cc_jornal_basico';

    public function __construct(private readonly LegalParameters $legal) {}

    /** Código del régimen del país que usa una estrategia (el núcleo no escribe códigos de régimen: NOM-9). */
    public static function regimeFor(string $country, string $strategy): ?string
    {
        foreach ((new DataPayrollCountryPack($country))->regimes() as $r) {
            if ($r['strategy'] === $strategy) {
                return $r['code'];
            }
        }

        return null;
    }

    /**
     * Asignación a obra vigente a la fecha con la obra (null si no está asignado).
     *
     * @return array{id: string, work_id: string, work_code: string, category: string, specialty: string, special_regime_applies: bool, valid_from: string, valid_to: string|null}|null
     */
    public function constructionAssignment(string $employmentId, string $date): ?array
    {
        $q = DB::table('pe_construction_assignments AS a')->join('pe_construction_works AS w', 'w.id', '=', 'a.construction_work_id')
            ->where('a.employment_id', $employmentId)->whereNull('w.deleted_at');
        $q->where('a.valid_from', '<=', $date)->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date));
        $row = $q->first(['a.id', 'a.construction_work_id', 'w.code', 'a.category', 'a.specialty_code', 'w.special_regime_applies', 'a.valid_from', 'a.valid_to']);

        return $row === null ? null : [
            'id' => (string) $row->id, 'work_id' => (string) $row->construction_work_id, 'work_code' => (string) $row->code,
            'category' => (string) $row->category, 'specialty' => (string) ($row->specialty_code ?? ''),
            'special_regime_applies' => (bool) $row->special_regime_applies,
            'valid_from' => substr((string) $row->valid_from, 0, 10), 'valid_to' => $row->valid_to === null ? null : substr((string) $row->valid_to, 0, 10),
        ];
    }

    /** Fin de vigencia de la tabla salarial vigente a la fecha (null si no tiene fin o no hay tabla). */
    public function tableValidTo(string $country, string $regime, string $legalEntityId, string $date): ?string
    {
        $p = (new PayrollParameters($this->legal, $country, $regime, $legalEntityId, $date))->resolve(self::CC_TABLE_ANCHOR);

        return $p['valid_to'] ?? null;
    }

    /**
     * RN-PE-CC-07 · Hijos con sustento de estudios vigente a la fecha y edad dentro del máximo del convenio. Sin la
     * edad máxima (por validar) solo cuentan los menores de edad.
     *
     * @return array{count: int, children: list<string>, pending: list<string>}
     */
    public function schoolAllowanceChildren(string $employmentId, string $country, string $regime, string $legalEntityId, string $asOf): array
    {
        $params = new PayrollParameters($this->legal, $country, $regime, $legalEntityId, $asOf);
        $max = $params->resolve('cc_asignacion_escolar_edad_max');
        $majority = $params->resolve('mayoria_edad_anios');
        $maxAge = $max === null || $max['value'] === null ? null : (int) $max['value'];
        $majorityAge = $majority === null || $majority['value'] === null ? null : (int) $majority['value'];
        $pending = $maxAge === null ? ['cc_asignacion_escolar_edad_max'] : [];
        $person = DB::table('employments')->where('id', $employmentId)->value('person_id');
        $rows = DB::table('dependents AS d')->join('peruvian_dependent_profiles AS p', 'p.dependent_id', '=', 'd.id')
            ->where('d.person_id', $person)->whereNull('d.deleted_at')->whereIn('d.relationship', ['child', 'disabled_adult_child'])
            ->whereNotNull('p.school_proof_file_id')->where('p.school_allowance_until', '>=', $asOf)
            ->where(fn ($q) => $q->whereNull('d.deregistered_on')->orWhere('d.deregistered_on', '>', $asOf))
            ->get(['d.id', 'd.birth_date']);
        $children = [];
        foreach ($rows as $d) {
            if ($d->birth_date === null) {
                continue;
            }
            $age = CarbonImmutable::parse(substr((string) $d->birth_date, 0, 10))->diffInYears(CarbonImmutable::parse($asOf));
            $limit = $maxAge ?? $majorityAge;
            if ($limit !== null && $age <= $limit) {
                $children[] = (string) $d->id;
            }
        }

        return ['count' => count($children), 'children' => $children, 'pending' => $pending];
    }

    /**
     * RN-PE-CC-08 · Meses calendario completos laborados del periodo de la gratificación (enero-julio en sétimos,
     * agosto-diciembre en quintos) hasta el fin del proceso o el cese, y el mes de pago que da la fracción.
     *
     * @return array{months: int, payment_month: int, from: string, to: string}
     */
    public function gratificationMonths(string $to, string $hire, ?string $termination): array
    {
        $end = CarbonImmutable::parse($to);
        [$from, $until, $payment] = $end->month <= 7
            ? [$end->setDate($end->year, 1, 1), $end->setDate($end->year, 7, 31), 7]
            : [$end->setDate($end->year, 8, 1), $end->setDate($end->year, 12, 31), 12];
        $start = max($from->toDateString(), $hire);
        $stop = min($until->toDateString(), $to, $termination ?? $to);
        $months = $start > $stop ? 0 : BenefitBases::fullCalendarMonths($start, $stop);

        return ['months' => $months, 'payment_month' => $payment, 'from' => $start, 'to' => $stop];
    }

    /**
     * RN-PE-AGR-01/02 · true si el trabajador recibe la gratificación y la CTS prorrateadas en la remuneración diaria
     * (opción por defecto) a la fecha.
     */
    public function proratedBenefits(string $employmentId, string $asOf): bool
    {
        // La opción registrada con su documento (NOM-12) manda; si no hay, la del perfil del T-Registro.
        $q = DB::table('pe_agrarian_benefit_options')->where('employment_id', $employmentId);
        EffectiveDated::applyAsOf($q, $asOf);
        $option = $q->value('benefit_payment');
        if ($option === null) {
            $p = DB::table('peruvian_employee_profiles')->where('employment_id', $employmentId);
            EffectiveDated::applyAsOf($p, $asOf);
            $option = $p->value('agrarian_benefit_payment');
        }

        return $option === null || $option === 'prorated_daily';
    }

    /**
     * RN-PE-AGR-06 · Tramo de la razón social para el aporte agrario a EsSalud: A si la dotación promedio del
     * ejercicio anterior llega al parámetro o sus ventas en UIT lo superan; B en otro caso. null sin las cifras del
     * ejercicio anterior (el cálculo queda con error).
     *
     * @return array{tranche: string, fiscal_year: int, headcount: string|null, sales_in_uit: string}|null
     */
    public function agrarianTranche(string $country, string $regime, string $legalEntityId, string $asOf): ?array
    {
        $year = (int) substr($asOf, 0, 4) - 1;
        $row = DB::table('legal_entity_annual_figures')->where('legal_entity_id', $legalEntityId)->where('fiscal_year', $year)
            ->first(['average_headcount', 'sales_in_uit']);
        if ($row === null) {
            return null;
        }
        $params = new PayrollParameters($this->legal, $country, $regime, $legalEntityId, $asOf);
        $workers = $params->resolve('agr_essalud_tramo_a_trabajadores');
        $sales = $params->resolve('agr_essalud_tramo_a_ventas_uit');
        if ($workers === null || $workers['value'] === null || $sales === null || $sales['value'] === null) {
            return null;
        }
        $isA = ($row->average_headcount !== null && BigDecimal::of((string) $row->average_headcount)->isGreaterThanOrEqualTo(BigDecimal::of($workers['value'])))
            || BigDecimal::of((string) $row->sales_in_uit)->isGreaterThan(BigDecimal::of($sales['value']));

        return ['tranche' => $isA ? 'A' : 'B', 'fiscal_year' => $year,
            'headcount' => $row->average_headcount === null ? null : (string) $row->average_headcount, 'sales_in_uit' => (string) $row->sales_in_uit];
    }
}
