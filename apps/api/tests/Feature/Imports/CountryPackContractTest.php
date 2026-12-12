<?php

/**
 * PAI-1 · Contrato del paquete de país: catálogo validado, norma por parte y activación por empresa.
 * PAI-3 · Segundo país (Colombia, esqueleto): una empresa colombiana opera Core HR y tiempo; la nómina no está.
 * PAI-4 · Grupo con empresas en varios países: consolidado con moneda y tipo de cambio.
 */

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Organization\Infrastructure\Models\JobProfile;
use App\Modules\Organization\Infrastructure\Models\LegalEntity;
use App\Modules\Organization\Infrastructure\Models\OrgUnit;
use App\Modules\Organization\Infrastructure\Models\Site;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Setup\CountryPackData;
use App\Shared\Setup\CountryPackManifest;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const PAI_TENANT = 'aaaaaaaa-0e58-4000-8000-0000000000f1';
const PAI_OTHER = 'bbbbbbbb-0e58-4000-8000-0000000000f2';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-11-16 15:00:00', 'UTC'));
    $this->freezeSecond();
    TenancyScope::clear();
    foreach ([PAI_TENANT => 'pai-grupo', PAI_OTHER => 'pai-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->admin = paiUser(PAI_TENANT, 'admin_empresa');
    $this->employee = paiUser(PAI_TENANT, 'empleado');
    $this->stranger = paiUser(PAI_OTHER, 'admin_empresa');
    TenancyScope::runAs(PAI_TENANT, function (): void {
        $this->pe = LegalEntity::factory()->create(['legal_name' => 'Andina Perú S.A.C.', 'tax_id' => '20666000111'])->id;
        $this->co = LegalEntity::factory()->create(['legal_name' => 'Andina Colombia S.A.S.', 'tax_id' => '900123456', 'country_code' => 'CO', 'currency' => 'COP', 'timezone' => 'America/Bogota'])->id;
        // Régimen laboral colombiano vigente (por validar en el paquete).
        $regime = DB::table('legal_entity_regimes')->where('legal_entity_id', $this->co);
        $regime->exists()
            ? $regime->update(['labor_regime_code' => 'co_general', 'valid_from' => '2020-01-01'])
            : DB::table('legal_entity_regimes')->insert(['tenant_id' => PAI_TENANT, 'legal_entity_id' => $this->co, 'labor_regime_code' => 'co_general', 'valid_from' => '2020-01-01']);
        DB::table('legal_entity_regimes')->where('legal_entity_id', $this->pe)->update(['valid_from' => '2020-01-01']);
        $this->profile = JobProfile::factory()->create(['name' => 'Analista'])->id;
        $this->unit = OrgUnit::factory()->create(['legal_entity_id' => $this->co])->id;
        $this->site = Site::factory()->create(['legal_entity_id' => $this->co, 'country_code' => 'CO'])->id;
    });
    $this->otherEntity = TenancyScope::runAs(PAI_OTHER, fn () => LegalEntity::factory()->create(['country_code' => 'CO', 'currency' => 'COP'])->id);
});

afterEach(fn () => TenancyScope::clear());

function paiUser(string $tenant, string $role): User
{
    return TenancyScope::runAs($tenant, function () use ($role): User {
        $u = User::factory()->create();
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/** @param array<string, mixed> $body */
function paiCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    app(DataScope::class)->forget();
    $response = test()->actingAs($user, 'ayni')->withHeaders(['X-Tenant-Id' => $user->tenant_id, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->json(strtoupper($method), '/api/v1'.$path, $body);
    TenancyScope::clear();

    return $response;
}

test('PAI-1 · todo paquete de país cumple el contrato y declara la norma de cada parte', function (): void {
    $countries = CountryPackData::countries();
    expect($countries)->toContain('PE', 'CO');
    foreach ($countries as $country) {
        expect(CountryPackManifest::errors((array) CountryPackManifest::forCountry($country), $country))->toBe([], "paquete {$country}");
    }
    expect(CountryPackManifest::payrollAvailable('PE'))->toBeTrue()
        ->and(CountryPackManifest::payrollAvailable('CO'))->toBeFalse()
        ->and(CountryPackManifest::payrollAvailable('CL'))->toBeFalse()
        ->and(CountryPackManifest::errors(['code' => 'xx-base']))->toContain('missing:country', 'missing:norms')
        ->and(CountryPackManifest::errors(['norms' => []] + (array) CountryPackManifest::forCountry('PE'), 'PE'))->toContain('norms');

    $list = paiCall($this->admin, 'get', '/country-packs');
    $this->assertMatchesOpenApi($list, 'get', '/country-packs', 200);
    $byCode = collect($list->json('data'))->keyBy('code');
    expect($byCode['pe-base']['payroll_available'])->toBeTrue()
        ->and($byCode['pe-base']['norms'])->toHaveKey('holidays')
        ->and($byCode['co-base']['contract_errors'])->toBe([])
        ->and($byCode['co-base']['payroll_available'])->toBeFalse();
    $show = paiCall($this->admin, 'get', '/country-packs/co-base');
    $this->assertMatchesOpenApi($show, 'get', '/country-packs/{code}', 200);
    expect($show->json('data.changelog'))->toHaveKey('0.1.0');
    $this->assertMatchesOpenApi(paiCall($this->admin, 'get', '/country-packs/xx-nada'), 'get', '/country-packs/{code}', 404);
    $this->assertMatchesOpenApi(paiCall($this->employee, 'get', '/country-packs'), 'get', '/country-packs', 403);
});

test('PAI-1 · PAI-3 · el paquete se activa por empresa de su país y la empresa colombiana opera Core HR y tiempo sin nómina', function (): void {
    // RN-PAI-02: el paquete colombiano no se activa en una empresa peruana ni en una de otra organización.
    $wrong = paiCall($this->admin, 'post', '/country-packs/co-base/activate', ['legal_entity_id' => $this->pe]);
    $this->assertMatchesOpenApi($wrong, 'post', '/country-packs/{code}/activate', 422);
    expect($wrong->json('error.code'))->toBe('country_mismatch');
    $this->assertMatchesOpenApi(paiCall($this->admin, 'post', '/country-packs/co-base/activate', ['legal_entity_id' => $this->otherEntity]), 'post', '/country-packs/{code}/activate', 422);
    $this->assertMatchesOpenApi(paiCall($this->employee, 'post', '/country-packs/co-base/activate', ['legal_entity_id' => $this->co]), 'post', '/country-packs/{code}/activate', 403);

    $ok = paiCall($this->admin, 'post', '/country-packs/co-base/activate', ['legal_entity_id' => $this->co]);
    $this->assertMatchesOpenApi($ok, 'post', '/country-packs/{code}/activate', 200);
    expect($ok->json('data.status'))->toBe('active')
        ->and(collect($ok->json('data.active_in'))->pluck('legal_entity_id')->all())->toBe([$this->co]);
    $inside = TenancyScope::runAs(PAI_TENANT, fn (): array => [
        'contracts' => DB::table('contract_types')->where('country_code', 'CO')->pluck('code')->sort()->values()->all(),
        'absences' => DB::table('absence_types')->where('country_code', 'CO')->count(),
        'holidays' => DB::table('holiday_calendars')->where('country_code', 'CO')->exists(),
    ]);
    expect($inside['contracts'])->toBe(['co_aprendizaje', 'co_fijo', 'co_indefinido', 'co_obra_labor'])
        ->and($inside['absences'])->toBe(4)
        ->and($inside['holidays'])->toBeTrue();
    // Activar otra vez no duplica (RN-PAI-04: no pisa lo editado).
    paiCall($this->admin, 'post', '/country-packs/co-base/activate', ['legal_entity_id' => $this->co])->assertOk();
    expect(TenancyScope::runAs(PAI_TENANT, fn () => DB::table('contract_types')->where('country_code', 'CO')->count()))->toBe(4);

    // Core HR: ingreso en la empresa colombiana con cédula (documento del paquete) y contrato colombiano.
    $contract = (string) TenancyScope::runAs(PAI_TENANT, fn () => DB::table('contract_types')->where('code', 'co_indefinido')->value('id'));
    $hire = paiCall($this->admin, 'post', '/employments', [
        'person' => ['first_names' => 'Camila', 'paternal_surname' => 'Restrepo', 'document_type' => 'national_id', 'document_number' => '1020304050',
            'document_country' => 'CO', 'birth_date' => '1992-03-04', 'personal_email' => 'camila@correo.co'],
        'legal_entity_id' => $this->co, 'hire_date' => '2026-02-02', 'job_profile_id' => $this->profile,
        'org_unit_id' => $this->unit, 'site_id' => $this->site, 'contract_type_id' => $contract,
    ]);
    $hire->assertCreated();
    $employment = (string) $hire->json('data.id');
    // El DNI peruano no es un documento del paquete colombiano.
    paiCall($this->admin, 'post', '/employments', [
        'person' => ['first_names' => 'Juan', 'paternal_surname' => 'Gómez', 'document_type' => 'dni', 'document_number' => '12345678', 'document_country' => 'CO', 'birth_date' => '1990-01-01'],
        'legal_entity_id' => $this->co, 'hire_date' => '2026-02-02', 'job_profile_id' => $this->profile, 'org_unit_id' => $this->unit, 'site_id' => $this->site, 'contract_type_id' => $contract,
    ])->assertStatus(422);

    // Tiempo: ausencia con un tipo del paquete colombiano.
    $type = (string) TenancyScope::runAs(PAI_TENANT, fn () => DB::table('absence_types')->where('code', 'co_permiso_no_remunerado')->value('id'));
    paiCall($this->admin, 'post', '/absences', ['employment_id' => $employment, 'absence_type_id' => $type, 'starts_on' => '2026-11-18', 'ends_on' => '2026-11-18'])->assertCreated();

    // RN-PAI-06: la nómina no está disponible para la empresa colombiana, con mensaje claro; la peruana sí.
    $group = paiCall($this->admin, 'post', '/payroll-groups', ['code' => 'CO-MENS', 'name' => 'Mensual Colombia', 'legal_entity_id' => $this->co, 'pay_frequency' => 'monthly']);
    $this->assertMatchesOpenApi($group, 'post', '/payroll-groups', 422);
    expect($group->json('error.code'))->toBe('payroll_unavailable_for_country')
        ->and($group->json('error.message'))->toContain('CO');
    paiCall($this->admin, 'post', '/payroll-groups', ['code' => 'PE-MENS', 'name' => 'Mensual Perú', 'legal_entity_id' => $this->pe, 'pay_frequency' => 'monthly'])->assertCreated();
});

test('PAI-4 · el consolidado del grupo indica moneda, tipo de cambio y costo solo con permiso de planilla', function (): void {
    TenancyScope::runAs(PAI_TENANT, function (): void {
        DB::table('exchange_rates')->insert(['tenant_id' => PAI_TENANT, 'from_currency' => 'COP', 'to_currency' => 'PEN', 'rate_date' => '2026-11-16', 'rate' => '0.00090000', 'source' => 'manual']);
        foreach ([[$this->pe, 'PE-G', 'PEN', '10000.00'], [$this->co, 'CO-G', 'COP', '20000000.00']] as [$entity, $code, $currency, $cost]) {
            $group = (string) DB::table('payroll_groups')->insertGetId(['tenant_id' => PAI_TENANT, 'code' => $code, 'name' => $code, 'legal_entity_id' => $entity, 'pay_frequency' => 'monthly', 'currency' => $currency, 'status' => 'active']);
            $period = (string) DB::table('payroll_periods')->insertGetId(['tenant_id' => PAI_TENANT, 'payroll_group_id' => $group, 'kind' => 'regular', 'period_year' => 2026,
                'period_number' => 10, 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-31', 'status' => 'closed']);
            DB::table('payroll_runs')->insert(['tenant_id' => PAI_TENANT, 'payroll_period_id' => $period, 'run_number' => 1, 'kind' => 'calculation', 'status' => 'closed',
                'totals' => json_encode(['employer_cost' => $cost, 'currency' => $currency])]);
        }
    });

    $report = paiCall($this->admin, 'get', '/reports/group-consolidation?currency=PEN&as_of=2026-11-16');
    $this->assertMatchesOpenApi($report, 'get', '/reports/group-consolidation', 200);
    $entities = collect($report->json('data.entities'))->keyBy('legal_entity_id');
    expect($report->json('data.reporting_currency'))->toBe('PEN')
        ->and($report->json('data.total_cost'))->toBe(['amount' => '28000.00', 'currency' => 'PEN'])
        ->and($report->json('data.exchange_rates.0'))->toMatchArray(['from' => 'COP', 'to' => 'PEN', 'rate' => '0.0009', 'rate_date' => '2026-11-16'])
        ->and($entities[$this->co]['country_code'])->toBe('CO')
        ->and($entities[$this->co]['payroll_available'])->toBeFalse()
        ->and($entities[$this->co]['cost'])->toBe(['amount' => '20000000.00', 'currency' => 'COP'])
        ->and($entities[$this->pe]['cost_converted'])->toBe(['amount' => '10000.00', 'currency' => 'PEN']);

    // Sin permiso de planilla, el costo no viaja.
    $viewer = IdentityFixtures::userWithPermissions(PAI_TENANT, ['org.legal_entities.view_consolidated']);
    $plain = paiCall($viewer, 'get', '/reports/group-consolidation?currency=PEN');
    $this->assertMatchesOpenApi($plain, 'get', '/reports/group-consolidation', 200);
    expect($plain->json('data.total_cost'))->toBeNull()
        ->and($plain->json('data.entities.0'))->not->toHaveKey('cost');
    $this->assertMatchesOpenApi(paiCall($this->employee, 'get', '/reports/group-consolidation'), 'get', '/reports/group-consolidation', 403);
    $this->assertMatchesOpenApi(paiCall($this->admin, 'get', '/reports/group-consolidation?currency=XYZ'), 'get', '/reports/group-consolidation', 422);
    // Aislamiento: la otra organización solo ve sus empresas.
    $other = paiCall($this->stranger, 'get', '/reports/group-consolidation?currency=PEN');
    expect(collect($other->json('data.entities'))->pluck('legal_entity_id')->all())->toBe([$this->otherEntity]);
});
