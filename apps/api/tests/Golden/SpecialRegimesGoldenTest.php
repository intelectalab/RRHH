<?php

/**
 * NOM-11 · NOM-12 · Casos dorados de construcción civil y agrario con los conceptos y parámetros del paquete Perú
 * (kit/docs/18 §4.3 a §4.5). Los montos esperados salen de los valores de la tabla del documento 18 (estado V) y
 * de la comprobación publicada en §4.4 (remuneración diaria agraria 47,60). Comparación exacta al céntimo.
 *
 * Por validar con el especialista en planilla (ADR 0021): afectaciones de la BUC y de las bonificaciones por
 * condición, base del CONAFOVICER y consolidación mensual del aporte a EsSalud de la planilla semanal. El
 * desarrollador nunca cambia un resultado esperado para hacer pasar la prueba.
 */

use App\Modules\Payroll\Application\PayrollEngine;
use App\Modules\Payroll\Infrastructure\Setup\PayrollConceptsPackComponent;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IdentityFixtures;
use Tests\Support\PayrollFixtures;

uses(DatabaseTransactions::class)->group('golden');

const SRG_TENANT = 'aaaaaaaa-5e9e-4000-8000-00000000000a';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00'));
    TenancyScope::clear();
    app(LegalParameters::class)->sync('PE');
    DB::table('tenants')->insertOrIgnore(['id' => SRG_TENANT, 'slug' => 'srg-org', 'name' => 'Regímenes especiales', 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
    DB::select('SELECT seed_tenant_defaults(?)', [SRG_TENANT]);
    TenancyScope::runAs(SRG_TENANT, function (): void {
        IdentityFixtures::enableAllModules();
        app(PayrollConceptsPackComponent::class)->apply('PE', null);
    });
});

afterEach(fn () => TenancyScope::clear());

/** Razón social de construcción civil con obra (sobre el umbral o no) y descanso semanal solo el domingo. */
function srgConstruction(bool $special = true): array
{
    $entity = PayrollFixtures::entity('pe_construccion');
    DB::table('tenant_settings')->insert(['tenant_id' => SRG_TENANT, 'parameter_code' => 'ausencias.dias_descanso_semanal', 'scope_kind' => 'legal_entity',
        'legal_entity_id' => $entity, 'value' => json_encode(['sunday']), 'valid_from' => '2020-01-01']);
    $work = (string) DB::table('pe_construction_works')->insertGetId(['tenant_id' => SRG_TENANT, 'legal_entity_id' => $entity, 'code' => 'OB-'.Str::random(4),
        'name' => 'Edificio multifamiliar', 'budget_amount' => $special ? '2750000.00' : '110000.00', 'currency' => 'PEN',
        'budget_in_uit' => $special ? '500.0000' : '20.0000', 'special_regime_applies' => $special, 'starts_on' => '2026-01-01', 'status' => 'in_progress']);

    return [$entity, $work];
}

function srgWorker(string $entity, string $hire, string $salary, string $salaryBasis = 'monthly', string $pension = 'onp'): string
{
    $emp = PayrollFixtures::employment($entity, $hire, [['amount' => $salary, 'valid_from' => $hire]]);
    DB::table('employment_compensations')->where('employment_id', $emp)->update(['salary_basis' => $salaryBasis]);
    DB::table('employment_pension_affiliations')->insert(['tenant_id' => SRG_TENANT, 'employment_id' => $emp, 'pension_system' => $pension, 'valid_from' => $hire]);

    return $emp;
}

function srgAssign(string $emp, string $work, string $category, string $from, ?string $to = null, ?string $specialty = null): void
{
    DB::table('pe_construction_assignments')->insert(['tenant_id' => SRG_TENANT, 'employment_id' => $emp, 'construction_work_id' => $work,
        'category' => $category, 'specialty_code' => $specialty, 'valid_from' => $from, 'valid_to' => $to]);
}

/** @return array{status: string, lines: array<string, string>, totals: array<string, string>, errors: list<array<string, mixed>>, regime: string|null, tramos: int} */
function srgCalc(string $emp, string $from, string $to, string $kind = 'regular', array $incidents = []): array
{
    $calc = app(PayrollEngine::class)->calculate($emp, $from, $to, $kind, null, [], $incidents);
    $lines = [];
    foreach ($calc['result']['lines'] as $l) {
        $lines[$l['concept_code']] = $l['amount']['amount'];
    }
    ksort($lines);

    return ['status' => $calc['result']['status'], 'lines' => $lines, 'totals' => $calc['result']['totals'], 'errors' => $calc['result']['errors'],
        'regime' => $calc['context']['regime'], 'tramos' => count($calc['context']['tramos'])];
}

test('NOM-11 · semana completa de un operario: jornal, dominical, BUC, movilidad, altura, compensaciones y CONAFOVICER', function (): void {
    $r = TenancyScope::runAs(SRG_TENANT, function (): array {
        [$entity, $work] = srgConstruction();
        $emp = srgWorker($entity, '2026-01-05', '89.30', 'daily');
        srgAssign($emp, $work, 'operario', '2026-01-05');

        // Semana del lunes 2 al domingo 8 de marzo de 2026: seis días laborados; dos días en altura (parte diario).
        return srgCalc($emp, '2026-03-02', '2026-03-08', 'regular', ['cc_altura' => ['quantity' => '2']]);
    });

    expect($r['status'])->toBe('calculated', json_encode($r['errors']) ?: '')
        ->and($r['regime'])->toBe('pe_construccion');
    // Jornal 89,30 × 6 = 535,80 · dominical 535,80 ÷ 6 = 89,30 · BUC 32 % = 171,46 · movilidad 6 × 8,60 = 51,60
    // altura 89,30 × 2 × 8 % = 14,29 · compensación vacacional 10 % = 53,58 · CTS 15 % = 80,37 · CONAFOVICER 2 % = 10,72
    // ONP 13 % sobre jornal + dominical (625,10) = 81,26 · EsSalud 9 % sobre 625,10, sin base mínima semanal = 56,26.
    expect($r['lines'])->toMatchArray([
        'cc_jornal' => '535.80', 'cc_dominical' => '89.30', 'cc_buc' => '171.46', 'cc_movilidad' => '51.60', 'cc_altura' => '14.29',
        'cc_comp_vacacional' => '53.58', 'cc_comp_tiempo_servicios' => '80.37', 'cc_conafovicer' => '10.72', 'onp_aporte' => '81.26', 'essalud' => '56.26',
    ])->and($r['lines'])->not->toHaveKeys(['rem_basica', 'asig_familiar', 'cc_nocturno', 'cc_bae', 'cc_escolar']);
});

test('NOM-11 · un cambio de categoría a mitad de semana la parte en tramos con el jornal de cada categoría', function (): void {
    $r = TenancyScope::runAs(SRG_TENANT, function (): array {
        [$entity, $work] = srgConstruction();
        $emp = srgWorker($entity, '2026-01-05', '69.75', 'daily');
        srgAssign($emp, $work, 'oficial', '2026-01-05', '2026-03-04');
        srgAssign($emp, $work, 'operario', '2026-03-05');

        return srgCalc($emp, '2026-03-02', '2026-03-08');
    });

    expect($r['status'])->toBe('calculated', json_encode($r['errors']) ?: '')->and($r['tramos'])->toBe(2);
    // Oficial lunes a miércoles: 3 × 69,75 = 209,25 · operario jueves a sábado: 3 × 89,30 = 267,90.
    // Dominical por tramo: 34,88 + 44,65 · BUC: 30 % de 209,25 = 62,78 y 32 % de 267,90 = 85,73.
    expect($r['lines']['cc_jornal'])->toBe('477.15')
        ->and($r['lines']['cc_dominical'])->toBe('79.53')
        ->and($r['lines']['cc_buc'])->toBe('148.51')
        ->and($r['lines']['cc_movilidad'])->toBe('51.60');
});

test('NOM-11 · una obra por debajo del umbral en UIT deja la relación en el régimen general', function (): void {
    $r = TenancyScope::runAs(SRG_TENANT, function (): array {
        [$entity, $work] = srgConstruction(false);
        $emp = srgWorker($entity, '2026-01-05', '2800.00');
        srgAssign($emp, $work, 'operario', '2026-01-05');

        return srgCalc($emp, '2026-03-01', '2026-03-31');
    });

    expect($r['status'])->toBe('calculated', json_encode($r['errors']) ?: '')
        ->and($r['regime'])->toBe('pe_general')
        ->and($r['lines']['rem_basica'])->toBe('2800.00')
        ->and(array_filter(array_keys($r['lines']), fn ($c) => str_starts_with($c, 'cc_')))->toBe([]);
});

test('NOM-11 · lo no verificado (nocturno, altitud, alta especialización) bloquea solo a quien lo usa', function (): void {
    $r = TenancyScope::runAs(SRG_TENANT, function (): array {
        [$entity, $work] = srgConstruction();
        $night = srgWorker($entity, '2026-01-05', '89.30', 'daily');
        srgAssign($night, $work, 'operario', '2026-01-05');
        $special = srgWorker($entity, '2026-01-05', '89.30', 'daily');
        srgAssign($special, $work, 'operario', '2026-01-05', null, 'soldador');
        $plain = srgWorker($entity, '2026-01-05', '62.80', 'daily');
        srgAssign($plain, $work, 'peon', '2026-01-05');

        return [
            'night' => srgCalc($night, '2026-03-02', '2026-03-08', 'regular', ['cc_nocturno' => ['quantity' => '1']]),
            'altitude' => srgCalc($night, '2026-03-02', '2026-03-08', 'regular', ['cc_altitud' => ['quantity' => '2']]),
            'special' => srgCalc($special, '2026-03-02', '2026-03-08'),
            'plain' => srgCalc($plain, '2026-03-02', '2026-03-08'),
        ];
    });

    foreach (['night' => 'cc_nocturno', 'altitude' => 'cc_altitud', 'special' => 'cc_bae'] as $case => $concept) {
        expect($r[$case]['status'])->toBe('error')
            ->and(collect($r[$case]['errors'])->pluck('concept')->all())->toContain($concept);
    }
    // El peón sin condiciones especiales se calcula: 6 × 62,80 = 376,80 y BUC 30 % = 113,04.
    expect($r['plain']['status'])->toBe('calculated')
        ->and($r['plain']['lines']['cc_jornal'])->toBe('376.80')
        ->and($r['plain']['lines']['cc_buc'])->toBe('113.04');
});

test('NOM-11 · gratificación de julio: 40 jornales en sétimos por mes laborado', function (): void {
    $r = TenancyScope::runAs(SRG_TENANT, function (): array {
        [$entity, $work] = srgConstruction();
        $emp = srgWorker($entity, '2026-01-05', '89.30', 'daily');
        srgAssign($emp, $work, 'operario', '2026-01-05');

        return srgCalc($emp, '2026-07-01', '2026-07-31', 'gratification');
    });

    expect($r['status'])->toBe('calculated', json_encode($r['errors']) ?: '')
        // Ingresó el 5 de enero: meses completos de febrero a julio (6). 40 × 89,30 × 6 ÷ 7 = 3 061,71.
        ->and($r['lines']['cc_gratificacion'])->toBe('3061.71')
        ->and($r['lines'])->not->toHaveKey('gratificacion');
});

/** Razón social agraria con sus cifras del ejercicio anterior (tramo B por defecto). */
function srgAgrarian(string $headcount = '60', string $sales = '2000000.00'): string
{
    $entity = PayrollFixtures::entity('pe_agrario');
    DB::table('legal_entity_annual_figures')->insert(['tenant_id' => SRG_TENANT, 'legal_entity_id' => $entity, 'fiscal_year' => 2025,
        'net_sales' => $sales, 'currency' => 'PEN', 'uit_value' => '5350.00', 'average_headcount' => $headcount]);

    return $entity;
}

test('NOM-12 · remuneración diaria agraria en tres componentes, BETA y EsSalud por tramo', function (): void {
    $r = TenancyScope::runAs(SRG_TENANT, function (): array {
        $b = srgWorker(srgAgrarian(), '2025-03-01', '1130.00');
        $a = srgWorker(srgAgrarian('150'), '2025-03-01', '1130.00');

        return ['B' => srgCalc($b, '2026-03-01', '2026-03-31'), 'A' => srgCalc($a, '2026-03-01', '2026-03-31')];
    });

    expect($r['B']['status'])->toBe('calculated', json_encode($r['B']['errors']) ?: '');
    // RB 1 130 · gratificación 16,66 % = 188,26 · CTS 9,72 % = 109,84 → (1 130 + 188,26 + 109,84) ÷ 30 = 47,60 (docs/18 §4.4).
    // BETA 30 % de la RMV = 339,00, fuera de toda base · ONP 13 % sobre la RB = 146,90 · EsSalud tramo B 6 % = 67,80.
    expect($r['B']['lines'])->toMatchArray(['agr_rb' => '1130.00', 'agr_gratif_pror' => '188.26', 'agr_cts_pror' => '109.84', 'agr_beta' => '339.00',
        'onp_aporte' => '146.90', 'agr_essalud' => '67.80'])
        ->and($r['B']['lines'])->not->toHaveKeys(['rem_basica', 'essalud']);
    // Tramo A (150 trabajadores): 9 % = 101,70.
    expect($r['A']['lines']['agr_essalud'])->toBe('101.70');
});

test('NOM-12 · con la opción semestral no hay prorrateo y la gratificación va por el proceso de julio', function (): void {
    $r = TenancyScope::runAs(SRG_TENANT, function (): array {
        $emp = srgWorker(srgAgrarian(), '2025-03-01', '1130.00');
        DB::table('pe_agrarian_benefit_options')->insert(['tenant_id' => SRG_TENANT, 'employment_id' => $emp, 'benefit_payment' => 'semiannual', 'valid_from' => '2026-01-01']);

        return ['month' => srgCalc($emp, '2026-03-01', '2026-03-31'), 'july' => srgCalc($emp, '2026-07-01', '2026-07-31', 'gratification')];
    });

    expect($r['month']['status'])->toBe('calculated', json_encode($r['month']['errors']) ?: '')
        ->and($r['month']['lines'])->not->toHaveKeys(['agr_gratif_pror', 'agr_cts_pror'])
        ->and($r['month']['lines']['agr_rb'])->toBe('1130.00');
    // Semestre enero-junio completo: 1 130 × 1 × 6 ÷ 6.
    expect($r['july']['status'])->toBe('calculated', json_encode($r['july']['errors']) ?: '')
        ->and($r['july']['lines']['gratificacion'])->toBe('1130.00');
});

test('NOM-12 · sin las cifras anuales de la empresa no se calcula el aporte agrario', function (): void {
    $r = TenancyScope::runAs(SRG_TENANT, function (): array {
        $emp = srgWorker(PayrollFixtures::entity('pe_agrario'), '2025-03-01', '1130.00');

        return srgCalc($emp, '2026-03-01', '2026-03-31');
    });

    expect($r['status'])->toBe('error')->and(collect($r['errors'])->pluck('code')->all())->toContain('agrarian_annual_figures_missing');
});
