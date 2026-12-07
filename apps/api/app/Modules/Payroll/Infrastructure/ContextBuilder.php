<?php

namespace App\Modules\Payroll\Infrastructure;

use App\Modules\Payroll\Domain\Engine\CalculationContext;
use App\Modules\Payroll\Domain\Engine\ContextVariables;
use App\Modules\Payroll\Infrastructure\Country\DataPayrollCountryPack;
use App\Modules\Payroll\Infrastructure\Country\SpecialRegimeContext;
use App\Shared\Exceptions\AyniException;
use App\Shared\Labor\MasterData;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Time\AbsenceIncidents;
use App\Shared\Time\VacationPayrollIncidents;
use App\Shared\Vigencia\EffectiveDated;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * NOM-5 · Contexto de cálculo de una relación laboral en un periodo, leído solo de las fuentes oficiales y
 * por sus puertos: sueldo y asignación de MasterData (HIS-6), régimen (NOM-2), días y ausencias del resumen
 * de ausencias (AUS-6, que sin módulo de asistencia sale del calendario, las ausencias aprobadas y las
 * incidencias importadas) e incidencias del periodo (payroll_incidents).
 *
 * Un cambio de sueldo o de régimen dentro del periodo parte el periodo en tramos (RN-NOM-05): el sueldo
 * proporcional suma cada tramo por sus días sobre la base del régimen (parámetro del paquete de país).
 */
final class ContextBuilder
{
    /** Escala interna de los prorrateos; el redondeo final lo pone cada concepto. */
    private const SCALE = 10;

    public function __construct(
        private readonly MasterData $master,
        private readonly AbsenceIncidents $absences,
        private readonly RegimeResolver $regimes,
        private readonly LegalParameters $legal,
        private readonly VacationPayrollIncidents $vacations,
        private readonly BenefitBases $benefits,
        private readonly SpecialRegimeContext $special,
    ) {}

    /** Paquete del país de la relación que se está armando (estrategia de cada régimen). */
    private ?DataPayrollCountryPack $pack = null;

    /** @var array{country: string, legal_entity_id: string, period_kind: string} */
    private array $current = ['country' => '', 'legal_entity_id' => '', 'period_kind' => 'regular'];

    /** Datos del contexto que dependen de la estrategia del régimen (NOM-11 · NOM-12); vacío en los demás. */
    private function strategyOf(string $regime): ?string
    {
        return $this->pack?->regime($regime)['strategy'] ?? null;
    }

    /**
     * @param  array<string, string|bool>  $overrides  datos hipotéticos del banco de pruebas (solo nombres conocidos)
     * @param  array<string, array{amount?: string, quantity?: string}>  $extraIncidents  incidencias hipotéticas por código
     * @return array{context: CalculationContext, tramos: list<CalculationContext>, country: string, legal_entity_id: string, decimals: int, pack_version: string}
     */
    public function build(string $employmentId, string $from, string $to, string $periodKind = 'regular', ?string $periodId = null, array $overrides = [], array $extraIncidents = []): array
    {
        $emp = DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at')->first(['id', 'legal_entity_id', 'hire_date', 'termination_date']);
        if ($emp === null) {
            throw new AyniException('not_found', 404);
        }
        $entity = DB::table('legal_entities')->where('id', $emp->legal_entity_id)->first(['country_code', 'currency']);
        $country = (string) ($entity->country_code ?? '');
        $currency = (string) ($entity->currency ?? '');
        $hire = substr((string) $emp->hire_date, 0, 10);
        $termination = $emp->termination_date === null ? null : substr((string) $emp->termination_date, 0, 10);
        $start = max($from, $hire);
        $end = $termination === null ? $to : min($to, $termination);
        $errors = [];
        $segments = [];
        $pack = new DataPayrollCountryPack($country);
        $this->pack = $pack;
        $this->current = ['country' => $country, 'legal_entity_id' => (string) $emp->legal_entity_id, 'period_kind' => $periodKind];
        $base = null;
        $regimeAtEnd = null;
        $sources = ['pack_version' => $pack->version(), 'salary_rows' => [], 'regime_rows' => []];

        if (! DataPayrollCountryPack::exists($country)) {
            $errors[] = self::error('country_not_supported', ['country' => $country]);
        } elseif ($start > $end) {
            $errors[] = self::error('outside_employment');
        } else {
            for ($d = $start; $d <= $end;) {
                $salary = $this->master->salaryAt($employmentId, $d);
                $regime = $this->regimes->at($employmentId, $d);
                if ($salary === null) {
                    $errors[] = self::error('missing_salary', ['date' => $d]);
                    break;
                }
                if ($regime === null) {
                    $errors[] = self::error('missing_regime', ['date' => $d]);
                    break;
                }
                if ($pack->regime($regime['code']) === null) {
                    $errors[] = self::error('regime_not_supported', ['regime' => $regime['code']]);
                    break;
                }
                if ($salary['salary_basis'] === 'hourly') {
                    $errors[] = self::error('salary_basis_not_supported', ['basis' => $salary['salary_basis']]);
                    break;
                }
                $segEnd = min($end, $salary['valid_to'] ?? $end, $regime['valid_to'] ?? $end);
                $regimeCode = $regime['code'];
                $construction = null;
                if ($this->strategyOf($regimeCode) === SpecialRegimeContext::CONSTRUCTION) {
                    // NOM-11 · RN-PE-CC-01/02/03 · Categoría de la obra vigente cada día; en obra bajo el umbral, régimen por defecto.
                    $construction = $this->special->constructionAssignment($employmentId, $d);
                    if ($construction === null) {
                        $errors[] = self::error('construction_assignment_missing', ['date' => $d]);
                        break;
                    }
                    $segEnd = min($segEnd, $construction['valid_to'] ?? $segEnd);
                    if (! $construction['special_regime_applies']) {
                        $regimeCode = (string) ($pack->defaultRegime() ?? $regimeCode);
                        $sources['construction_below_threshold'][$construction['work_code']] = $regimeCode;
                        $construction = null;
                    } else {
                        $segEnd = min($segEnd, $this->special->tableValidTo($country, $regimeCode, (string) $emp->legal_entity_id, $d) ?? $segEnd);
                        $sources['construction_assignments'][$construction['id']] = ['work' => $construction['work_code'],
                            'category' => $construction['category'], 'specialty' => $construction['specialty'], 'valid_from' => $construction['valid_from']];
                    }
                }
                $segments[] = ['from' => $d, 'to' => $segEnd, 'calendar_days' => self::days($d, $segEnd), 'days' => self::days($d, $segEnd),
                    'salary' => ['amount' => $salary['amount'], 'currency' => $salary['currency'], 'basis' => $salary['salary_basis']],
                    'regime' => $regimeCode, 'regime_source' => $regime['source'],
                    'construction' => $construction === null ? null : ['category' => $construction['category'], 'specialty' => $construction['specialty'], 'work' => $construction['work_code']]];
                $sources['salary_rows'][$salary['id']] = $salary['valid_from'];
                $sources['regime_rows'][$regime['code'].'@'.$regime['valid_from']] = $regime['source'];
                $regimeAtEnd = $regimeCode;
                $d = CarbonImmutable::parse($segEnd)->addDay()->toDateString();
            }
            $strategy = $regimeAtEnd === null ? null : $pack->regime($regimeAtEnd);
            if ($errors === [] && $strategy !== null) {
                $param = (new PayrollParameters($this->legal, $country, $regimeAtEnd, (string) $emp->legal_entity_id, $end))->resolve($strategy['proration_parameter']);
                if ($param === null || $param['value'] === null || ! is_numeric($param['value']) || BigDecimal::of($param['value'])->isZero()) {
                    $errors[] = self::error('missing_parameter', ['parameter' => $strategy['proration_parameter']]);
                } elseif (($missing = $this->missingRequired($country, $regimeAtEnd, (string) $emp->legal_entity_id, $end, $strategy['required_parameters'])) !== []) {
                    // PAR-5 · RN-PAR-04 · Sin un parámetro requerido del régimen no se calcula; se informa cuál falta.
                    $errors[] = self::error('missing_parameter', ['parameter' => implode(', ', $missing)]);
                } else {
                    $base = BigDecimal::of($param['value']);
                    $sources['proration_parameter'] = $param;
                    $segments = self::fitToBase($segments, $base, $strategy['full_month_equals_base'], $from, $to);
                }
            }
        }

        $variables = [];
        $incidents = [];
        $tramos = [];
        if ($errors === []) {
            /** @var BigDecimal $base */
            $variables = $this->variables($employmentId, $segments, $base, $from, $to, $start, $end, $hire, $termination, (string) $regimeAtEnd, array_diff_key($overrides, array_flip(BenefitBases::SETTLEMENT_INPUTS)), $sources);
            // BSO-1 a BSO-3 · Meses y días computables del semestre, última gratificación y utilidades asignadas.
            // LIQ-1 · Los pedidos de la liquidación (indemnización, remuneración pendiente) los interpreta BenefitBases.
            $inputs = array_intersect_key($overrides, array_flip(BenefitBases::SETTLEMENT_INPUTS));
            $overrides = array_diff_key($overrides, $inputs);
            $benefit = $this->benefits->variables($employmentId, (string) $emp->legal_entity_id, $periodKind, $to, $hire, $termination, $errors, $sources, $inputs);
            foreach ($benefit as $name => $value) {
                $benefit[$name] = isset($overrides[$name]) ? BigDecimal::of((string) $overrides[$name]) : $value;
            }
            $variables += $benefit;
            $incidents = $this->incidents($employmentId, $periodId, $extraIncidents);
            // NOM-9 · Un cambio de régimen dentro del periodo: un contexto por tramo de régimen, cada uno con sus
            // días, su sueldo proporcional y sus ausencias; las incidencias del periodo van al último tramo.
            // NOM-11 · RN-PE-CC-02/03 · En construcción civil también parte el cambio de categoría o de tabla salarial.
            $groups = [];
            foreach ($segments as $seg) {
                $last = count($groups) - 1;
                // Cada tramo de construcción ya termina donde cambia la categoría, la tabla, el sueldo o el régimen: no se unen.
                $key = $seg['regime'].($seg['construction'] === null ? '' : '|'.$seg['from']);
                if ($last >= 0 && $groups[$last]['key'] === $key) {
                    $groups[$last]['segments'][] = $seg;
                } else {
                    $groups[] = ['regime' => (string) $seg['regime'], 'key' => $key, 'segments' => [$seg]];
                }
            }
            if (count($groups) > 1) {
                foreach ($groups as $i => $g) {
                    $gFrom = (string) $g['segments'][0]['from'];
                    $gTo = (string) $g['segments'][count($g['segments']) - 1]['to'];
                    $gSources = $sources;
                    $gVars = $this->variables($employmentId, $g['segments'], $base, $from, $to, $gFrom, $gTo, $hire, $termination, $g['regime'], $overrides, $gSources) + $benefit;
                    $isLast = $i === count($groups) - 1;
                    $tramos[] = new CalculationContext($employmentId, $from, $to, $periodKind, $currency, $g['regime'], $gVars,
                        $isLast ? $incidents : [], $g['segments'], [], $gSources + ['tramo' => ['index' => $i + 1, 'from' => $gFrom, 'to' => $gTo, 'regime' => $g['regime']]]);
                }
            }
        }

        $special = (array) ($sources['special_errors'] ?? []);
        if ($special !== []) {
            // NOM-12 · Un dato faltante del régimen especial (p. ej. cifras anuales para el tramo de EsSalud) deja la relación con error.
            /** @var list<array{code: string, message: string}> $specialList */
            $specialList = array_values($special);
            $errors = array_merge($errors, $specialList);
            $tramos = [];
        }

        return [
            'context' => new CalculationContext($employmentId, $from, $to, $periodKind, $currency, $regimeAtEnd, $variables, $incidents, $segments, $errors, $sources),
            'tramos' => $tramos,
            'country' => $country, 'legal_entity_id' => (string) $emp->legal_entity_id, 'decimals' => $pack->decimals(), 'pack_version' => $pack->version(),
        ];
    }

    /**
     * Variables de las fórmulas para unos tramos (todo el periodo o un tramo de régimen).
     *
     * @param  list<array<string, mixed>>  $segments
     * @param  array<string, string|bool>  $overrides
     * @param  array<string, mixed>  $sources
     * @return array<string, BigDecimal|string|bool>
     */
    private function variables(string $employmentId, array $segments, BigDecimal $base, string $from, string $to, string $start, string $end, string $hire, ?string $termination, string $regime, array $overrides, array &$sources): array
    {
        $prorated = BigDecimal::zero();
        $relationDays = 0;
        foreach ($segments as $s) {
            $amount = BigDecimal::of($s['salary']['amount']);
            $part = $s['salary']['basis'] === 'daily' ? $amount->multipliedBy($s['days'])
                : $amount->multipliedBy($s['days'])->dividedBy($base, self::SCALE, RoundingMode::HALF_UP);
            $prorated = $prorated->plus($part);
            $relationDays += (int) $s['days'];
        }
        $last = $segments[count($segments) - 1];
        $summary = $this->absences->summary($employmentId, $start, $end);
        $totals = (array) ($summary['totals'] ?? []);
        $sum = fn (string $key): int => array_sum(array_map(fn ($t) => (int) ($t[$key] ?? 0), (array) ($summary['types'] ?? [])));
        $health = DB::table('employment_labor_regimes')->where('employment_id', $employmentId)->whereNull('deleted_at');
        EffectiveDated::applyAsOf($health, $end);
        $flags = $health->first(['health_scheme', 'has_family_allowance', 'has_risk_insurance']);
        // CPT-5 · Sistema previsional vigente al fin del tramo (afp, onp, none, other): lo usan las condiciones de los aportes.
        $pension = DB::table('employment_pension_affiliations')->where('employment_id', $employmentId);
        EffectiveDated::applyAsOf($pension, $end);
        $affiliation = $pension->first(['pension_system', 'commission_scheme']);
        $pensionSystem = (string) ($affiliation->pension_system ?? '');
        // PER-6 · Tipo de comisión de la AFP (flujo o mixta) vigente al fin del tramo: decide qué tasa de comisión aplica.
        $commissionScheme = (string) ($affiliation->commission_scheme ?? '');
        $sources['absences'] = ['fingerprint' => $summary['fingerprint'] ?? null, 'source' => $summary['source'] ?? null];
        // BSO-5 · Días de descanso vacacional del tramo, del libro de vacaciones y con su periodo vacacional.
        $vacations = $this->vacations->taken($employmentId, $start, $end);
        $vacationDays = BigDecimal::zero();
        foreach ($vacations as $v) {
            $vacationDays = $vacationDays->plus($v['days']);
        }
        if ($vacations !== []) {
            $sources['vacations'] = $vacations;
        }
        // BSO-4 · Asignación familiar: hijos con sustento vigente al fin del tramo (no la marca manual).
        $family = $this->familyAllowance($employmentId, $end);
        $sources['family_allowance'] = $family;

        $variables = [
            'sueldo' => BigDecimal::of($last['salary']['amount']),
            'sueldo_tramos' => $prorated,
            'dias_base' => $base,
            'dias_periodo' => BigDecimal::of(self::days($from, $to)),
            'dias_relacion' => BigDecimal::of($relationDays),
            'dias_laborados' => BigDecimal::of((int) ($totals['worked_days'] ?? 0)),
            'dias_remotos' => BigDecimal::of((int) ($totals['remote_days'] ?? 0)),
            'dias_ausencia' => BigDecimal::of((int) ($totals['absence_days'] ?? 0)),
            'dias_ausencia_pagada' => BigDecimal::of($sum('paid_days')),
            'dias_sin_goce' => BigDecimal::of($sum('unpaid_days')),
            'dias_cargo_empleador' => BigDecimal::of($sum('employer_paid_days')),
            'dias_subsidio' => BigDecimal::of($sum('subsidized_days')),
            'horas_ausencia' => BigDecimal::of((string) ($totals['absence_hours'] ?? '0')),
            'dias_vacaciones' => $vacationDays,
            'hijos_asignacion_familiar' => BigDecimal::of(count($family['children'])),
            'fecha_inicio' => $start,
            'fecha_fin' => $end,
            'fecha_ingreso' => $hire,
            'fecha_cese' => $termination ?? '',
            'regimen' => $regime,
            'sistema_salud' => (string) ($flags->health_scheme ?? ''),
            'sistema_pension' => $pensionSystem,
            'afp_comision_tipo' => $commissionScheme,
            'tiene_asignacion_familiar' => $family['children'] !== [],
            'tiene_seguro_riesgo' => (bool) ($flags->has_risk_insurance ?? false),
        ] + $this->specialVariables($employmentId, $segments, $regime, $end, $hire, $termination, $sources);
        foreach ($overrides as $name => $value) {
            if (ContextVariables::has($name)) {
                $variables[$name] = match (ContextVariables::ALL[$name]) {
                    'number' => BigDecimal::of((string) $value),
                    'boolean' => (bool) $value,
                    default => (string) $value,
                };
            }
        }

        return $variables;
    }

    /**
     * NOM-11 · NOM-12 · Variables de los regímenes especiales (vacías o en cero en los demás): categoría y
     * especialidad del tramo, hijos con asignación escolar y meses de la gratificación de construcción civil;
     * opción de beneficios prorrateados y tramo de EsSalud del agrario.
     *
     * @param  list<array<string, mixed>>  $segments
     * @param  array<string, mixed>  $sources
     * @return array<string, BigDecimal|string|bool>
     */
    private function specialVariables(string $employmentId, array $segments, string $regime, string $end, string $hire, ?string $termination, array &$sources): array
    {
        $vars = ['cc_categoria' => '', 'cc_especialidad' => '', 'hijos_asignacion_escolar' => BigDecimal::zero(), 'cc_meses_gratificacion' => BigDecimal::zero(),
            'cc_mes_gratificacion' => BigDecimal::zero(), 'beneficios_prorrateados' => false, 'agr_tramo_essalud' => ''];
        $strategy = $this->strategyOf($regime);
        ['country' => $country, 'legal_entity_id' => $entity, 'period_kind' => $kind] = $this->current;
        if ($strategy === SpecialRegimeContext::CONSTRUCTION) {
            $cc = $segments[count($segments) - 1]['construction'] ?? null;
            $vars['cc_categoria'] = (string) ($cc['category'] ?? '');
            $vars['cc_especialidad'] = (string) ($cc['specialty'] ?? '');
            $school = $this->special->schoolAllowanceChildren($employmentId, $country, $regime, $entity, $end);
            $vars['hijos_asignacion_escolar'] = BigDecimal::of($school['count']);
            $sources['school_allowance'] = $school;
            if (in_array($kind, ['gratification', 'settlement'], true)) {
                $g = $this->special->gratificationMonths($end, $hire, $termination);
                $vars['cc_meses_gratificacion'] = BigDecimal::of($g['months']);
                $vars['cc_mes_gratificacion'] = BigDecimal::of($g['payment_month']);
                $sources['construction_gratification'] = $g;
            }
        } elseif ($strategy === SpecialRegimeContext::AGRARIAN) {
            $vars['beneficios_prorrateados'] = $this->special->proratedBenefits($employmentId, $end);
            $tranche = $this->special->agrarianTranche($country, $regime, $entity, $end);
            $sources['agrarian'] = ['prorated_benefits' => $vars['beneficios_prorrateados'], 'essalud_tranche' => $tranche];
            if ($tranche === null) {
                $sources['special_errors']['agrarian_annual_figures_missing'] = self::error('agrarian_annual_figures_missing', ['year' => (string) ((int) substr($end, 0, 4) - 1)]);
            } else {
                $vars['agr_tramo_essalud'] = $tranche['tranche'];
            }
        }

        return $vars;
    }

    /**
     * BSO-4 · Derechohabientes que dan asignación familiar a una fecha (Ley 25129): hijos con sustento adjunto, no
     * dados de baja y no excluidos por RRHH, menores de la mayoría de edad del parámetro legal; los mayores, solo
     * si estudian y no pasan la edad del parámetro de estudios (por validar: sin valor, no cuentan), o si tienen
     * incapacidad. La marca manual del régimen ya no decide: sin derechohabiente con sustento vigente no se otorga.
     *
     * @return array{children: list<array{dependent_id: string, reason: string}>, as_of: string, pending: list<string>}
     */
    private function familyAllowance(string $employmentId, string $asOf): array
    {
        $emp = DB::table('employments AS e')->join('legal_entities AS le', 'le.id', '=', 'e.legal_entity_id')
            ->where('e.id', $employmentId)->first(['e.person_id', 'e.legal_entity_id', 'le.country_code']);
        $out = ['children' => [], 'as_of' => $asOf, 'pending' => []];
        if ($emp === null) {
            return $out;
        }
        $params = new PayrollParameters($this->legal, (string) $emp->country_code, null, (string) $emp->legal_entity_id, $asOf);
        $majority = $params->resolve('mayoria_edad_anios');
        $study = $params->resolve('asignacion_familiar_edad_max_estudios');
        $majorityAge = $majority === null || $majority['value'] === null ? null : (int) $majority['value'];
        $studyAge = $study === null || $study['value'] === null ? null : (int) $study['value'];
        if ($majorityAge === null) {
            $out['pending'][] = 'mayoria_edad_anios';
        }
        $rows = DB::table('dependents')->where('person_id', $emp->person_id)->whereNull('deleted_at')
            ->whereIn('relationship', ['child', 'disabled_adult_child'])->whereNotNull('proof_file_id')
            ->where('entitles_family_allowance', true)
            ->where(fn ($q) => $q->whereNull('registered_on')->orWhere('registered_on', '<=', $asOf))
            ->where(fn ($q) => $q->whereNull('deregistered_on')->orWhere('deregistered_on', '>', $asOf))
            ->get(['id', 'relationship', 'birth_date', 'is_student']);
        foreach ($rows as $d) {
            if ($d->relationship === 'disabled_adult_child') {
                $out['children'][] = ['dependent_id' => (string) $d->id, 'reason' => 'disability'];

                continue;
            }
            if ($d->birth_date === null || $majorityAge === null) {
                continue;
            }
            $age = CarbonImmutable::parse(substr((string) $d->birth_date, 0, 10))->diffInYears(CarbonImmutable::parse($asOf));
            if ($age < $majorityAge) {
                $out['children'][] = ['dependent_id' => (string) $d->id, 'reason' => 'minor'];
            } elseif ((bool) $d->is_student) {
                if ($studyAge === null) {
                    $out['pending'][] = 'asignacion_familiar_edad_max_estudios';
                } elseif ($age < $studyAge) {
                    $out['children'][] = ['dependent_id' => (string) $d->id, 'reason' => 'student'];
                }
            }
        }
        $out['pending'] = array_values(array_unique($out['pending']));

        return $out;
    }

    /**
     * RN-NOM-05 · Días de cada tramo sobre la base del régimen: si la estrategia lo indica, un mes calendario
     * completo cuenta exactamente la base aunque tenga otra cantidad de días; nunca se pasa de la base.
     *
     * @param  list<array<string, mixed>>  $segments
     * @return list<array<string, mixed>>
     */
    private static function fitToBase(array $segments, BigDecimal $base, bool $fullMonthEqualsBase, string $from, string $to): array
    {
        $baseDays = $base->toScale(0, RoundingMode::DOWN)->toInt();
        $f = CarbonImmutable::parse($from);
        $wholeMonth = $f->day === 1 && $to === $f->endOfMonth()->toDateString();
        $covered = array_sum(array_column($segments, 'calendar_days'));
        $target = ($fullMonthEqualsBase && $wholeMonth && $covered === $f->daysInMonth) ? $baseDays : min($covered, $baseDays);
        if ($target === $covered || $segments === []) {
            return $segments;
        }
        // Ajusta desde el último tramo hacia atrás sin dejar días negativos.
        $diff = $target - $covered;
        for ($i = count($segments) - 1; $i >= 0 && $diff !== 0; $i--) {
            $new = max(0, (int) $segments[$i]['days'] + $diff);
            $diff -= $new - (int) $segments[$i]['days'];
            $segments[$i]['days'] = $new;
        }

        return $segments;
    }

    /**
     * @param  array<string, array{amount?: string, quantity?: string}>  $extra
     * @return array<string, array{amount: string, quantity: string}>
     */
    private function incidents(string $employmentId, ?string $periodId, array $extra): array
    {
        $out = [];
        if ($periodId !== null) {
            $rows = DB::table('payroll_incidents AS i')->join('payroll_concepts AS c', 'c.id', '=', 'i.payroll_concept_id')
                ->where('i.payroll_period_id', $periodId)->where('i.employment_id', $employmentId)->whereNull('i.deleted_at')
                // NOM-7 · Las diferencias retroactivas no alimentan fórmulas: entran como líneas propias con su periodo de origen.
                ->where('i.source', '<>', 'retroactive')
                ->whereIn('i.status', ['pending', 'approved', 'applied'])->orderBy('c.code')
                ->get(['c.code', 'i.amount', 'i.quantity']);
            foreach ($rows as $r) {
                $code = (string) $r->code;
                $cur = $out[$code] ?? ['amount' => '0', 'quantity' => '0'];
                $out[$code] = [
                    'amount' => (string) BigDecimal::of($cur['amount'])->plus(BigDecimal::of((string) ($r->amount ?? '0'))),
                    'quantity' => (string) BigDecimal::of($cur['quantity'])->plus(BigDecimal::of((string) ($r->quantity ?? '0'))),
                ];
            }
        }
        foreach ($extra as $code => $v) {
            $out[$code] = ['amount' => (string) BigDecimal::of((string) ($v['amount'] ?? '0')), 'quantity' => (string) BigDecimal::of((string) ($v['quantity'] ?? '0'))];
        }
        ksort($out);

        return $out;
    }

    private static function days(string $from, string $to): int
    {
        return (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
    }

    /**
     * PAR-5 · Parámetros requeridos del régimen sin valor vigente a la fecha (propio de la organización o del país).
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function missingRequired(string $country, string $regime, string $legalEntityId, string $date, array $codes): array
    {
        // Sin el catálogo del país cargado (base recién creada, pruebas del núcleo) solo rigen los parámetros propios.
        if ($codes === [] || ! DB::table('legal_parameters')->where('country_code', $country)->exists()) {
            return [];
        }
        $params = new PayrollParameters($this->legal, $country, $regime, $legalEntityId, $date);

        return array_values(array_filter($codes, function (string $code) use ($params): bool {
            $p = $params->resolve($code);

            return $p === null || $p['value'] === null || $p['value'] === '';
        }));
    }

    /**
     * @param  array<string, string>  $replace
     * @return array{code: string, message: string}
     */
    private static function error(string $code, array $replace = []): array
    {
        return ['code' => $code, 'message' => (string) trans('payroll.context.'.$code, $replace)];
    }
}
