<?php

/**
 * PRV-1 a PRV-5 · Provisiones mensuales, asiento contable de planilla, exportación configurable, costo laboral y
 * simulador público. Caso feliz, permiso de sueldos, módulo apagado, 422, aislamiento entre organizaciones,
 * transiciones inválidas y contrato de cada respuesta.
 */

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Payroll\Application\Accounting\JournalEntries;
use App\Modules\Payroll\Application\Accounting\LaborCostSimulator;
use App\Modules\Payroll\Application\PayrollEngine;
use App\Modules\Payroll\Application\PayrollRuns;
use App\Modules\Payroll\Infrastructure\Setup\PayrollConceptsPackComponent;
use App\Modules\Payroll\Infrastructure\Subscribers\AccountForClosedPeriod;
use App\Modules\Payroll\Infrastructure\Subscribers\SendAccountingExport;
use App\Shared\Integrations\Fake\FakeAccountingErpAdapter;
use App\Shared\Integrations\Fake\FakeConnectorAdapter;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;
use Tests\Support\PayrollFixtures;

uses(DatabaseTransactions::class);

const ACX_TENANT = 'aaaaaaaa-0e0e-4000-8000-00000000000a';
const ACX_OTHER = 'bbbbbbbb-0e0e-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    Storage::fake('s3');
    config(['files.disk' => 's3']);
    TenancyScope::clear();
    app(LegalParameters::class)->sync('PE');
    foreach ([ACX_TENANT => 'acx-org', ACX_OTHER => 'acx-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->payroll = acxUser(ACX_TENANT, 'payroll');
    $this->admin = acxUser(ACX_TENANT, 'admin_empresa');
    $this->accountant = acxUser(ACX_TENANT, 'contador');
    $this->employee = acxUser(ACX_TENANT, 'empleado');
    $this->other = acxUser(ACX_OTHER, 'admin_empresa');
    // Ve asientos y provisiones, pero no sueldos.
    $this->noSalary = IdentityFixtures::userWithPermissions(ACX_TENANT, ['payroll.accounting_entries.view', 'payroll.provisions.view']);
    [$this->entity, $this->a, $this->ccA, $this->ccB] = TenancyScope::runAs(ACX_TENANT, function (): array {
        foreach (['gratificacion_trunca' => ['earning', 50], 'bonif_extraordinaria_trunca' => ['earning', 60], 'cts_trunca' => ['benefit', 70],
            'vacaciones_truncas' => ['earning', 30], 'vacaciones_no_gozadas' => ['earning', 31]] as $code => [$kind, $order]) {
            acxPackConcept($code, $kind, $order);
        }
        PayrollFixtures::concept(['code' => 'BASICO', 'kind' => 'earning', 'formula' => 'sueldo_tramos', 'sort_order' => 1, 'kinds' => ['regular']]);
        PayrollFixtures::concept(['code' => 'MOVILIDAD', 'kind' => 'earning', 'formula' => '100', 'sort_order' => 2, 'kinds' => ['regular']]);
        PayrollFixtures::concept(['code' => 'ESSALUD', 'kind' => 'employer_contribution', 'formula' => 'concepto.BASICO * 9 / 100', 'sort_order' => 5, 'kinds' => ['regular']]);
        PayrollFixtures::concept(['code' => 'gratificacion', 'kind' => 'earning', 'sort_order' => 80, 'kinds' => ['gratification']]);
        foreach (['prov_gratificacion', 'prov_cts', 'prov_vacaciones'] as $code) {
            PayrollFixtures::concept(['code' => $code, 'kind' => 'provision', 'sort_order' => 90]);
        }
        PayrollFixtures::parameter('dias_base_mes', '30');
        $entity = PayrollFixtures::entity();
        $a = PayrollFixtures::employment($entity, '2025-01-01', [['amount' => '3000.00', 'valid_from' => '2025-01-01']]);
        $ccA = (string) DB::table('cost_centers')->insertGetId(['tenant_id' => ACX_TENANT, 'legal_entity_id' => $entity, 'code' => 'CC-ADM', 'name' => 'Administración']);
        $ccB = (string) DB::table('cost_centers')->insertGetId(['tenant_id' => ACX_TENANT, 'legal_entity_id' => $entity, 'code' => 'CC-VEN', 'name' => 'Ventas']);
        $dist = (string) DB::table('employment_cost_distributions')->insertGetId(['tenant_id' => ACX_TENANT, 'employment_id' => $a, 'valid_from' => '2025-01-01']);
        DB::table('employment_cost_distribution_lines')->insert([
            ['tenant_id' => ACX_TENANT, 'employment_cost_distribution_id' => $dist, 'cost_center_id' => $ccA, 'percentage' => '60'],
            ['tenant_id' => ACX_TENANT, 'employment_cost_distribution_id' => $dist, 'cost_center_id' => $ccB, 'percentage' => '40'],
        ]);
        // Reglas de contabilización (CPT-4); MOVILIDAD queda sin regla a propósito.
        $acc = fn (string $code, string $kind) => (string) DB::table('accounting_accounts')->insertGetId(['tenant_id' => ACX_TENANT, 'code' => $code, 'name' => 'Cuenta '.$code, 'kind' => $kind]);
        $gasto = $acc('6211', 'expense');
        $porPagar = $acc('4111', 'liability');
        $gastoSalud = $acc('6271', 'expense');
        $salud = $acc('4031', 'liability');
        $gastoProv = $acc('6291', 'expense');
        $pasivoProv = $acc('4151', 'liability');
        $map = fn (string $code, string $d, string $c) => DB::table('concept_account_mappings')->insert(['tenant_id' => ACX_TENANT,
            'payroll_concept_id' => DB::table('payroll_concepts')->where('code', $code)->value('id'), 'debit_account_id' => $d, 'credit_account_id' => $c, 'valid_from' => '2020-01-01']);
        $map('BASICO', $gasto, $porPagar);
        $map('ESSALUD', $gastoSalud, $salud);
        foreach (['prov_gratificacion', 'prov_cts', 'prov_vacaciones'] as $code) {
            $map($code, $gastoProv, $pasivoProv);
        }

        return [$entity, $a, $ccA, $ccB];
    });
});

afterEach(fn () => TenancyScope::clear());

function acxUser(string $tenant, string $role): User
{
    return TenancyScope::runAs($tenant, function () use ($role): User {
        $u = User::factory()->create();
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/** @param array<string, mixed> $body */
function acxCall(?User $user, string $method, string $path, array $body = [], ?string $key = null): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    test()->flushHeaders();
    $headers = ['Idempotency-Key' => $key ?? (string) Str::uuid(), 'Accept' => 'application/json'];
    if ($user === null) {
        return test()->withHeaders($headers)->json($method, '/api/v1'.$path, $body);
    }

    return test()->actingAs($user, 'ayni')->withHeaders(['X-Tenant-Id' => $user->tenant_id] + $headers)->json($method, '/api/v1'.$path, $body);
}

function acxPackConcept(string $code, string $kind, int $order): void
{
    $all = json_decode((string) file_get_contents(base_path('packages/country-pe/data/conceptos_pe.json')), true)['conceptos'];
    $c = collect($all)->firstWhere('codigo', $code);
    PayrollFixtures::concept(['code' => $code, 'kind' => $kind, 'formula' => $c['formula_motor'], 'condition' => $c['condicion_motor'] ?? null,
        'sort_order' => $order, 'kinds' => $c['procesos']]);
}

/** Periodo regular calculado y cerrado (envío, aprobación de otra persona y cierre). */
function acxClosedPeriod(object $t, int $month = 5): string
{
    $group = DB::table('payroll_groups')->where('tenant_id', ACX_TENANT)->value('id')
        ?? acxCall($t->admin, 'POST', '/payroll-groups', ['code' => 'MENS', 'name' => 'Mensual', 'legal_entity_id' => $t->entity, 'payment_day' => 28, 'cutoff_day' => 25])->assertCreated()->json('data.id');
    $p = (string) acxCall($t->admin, 'POST', '/payroll-periods', ['payroll_group_id' => $group, 'period_year' => 2026, 'period_number' => $month])->assertCreated()->json('data.id');
    $run = (string) acxCall($t->payroll, 'POST', "/payroll-periods/{$p}/calculate")->assertOk()->json('data.last_run.id');
    TenancyScope::runAs(ACX_TENANT, fn () => app(PayrollRuns::class)->process($run));
    acxCall($t->payroll, 'POST', "/payroll-periods/{$p}/submit", ['confirm_anomalies' => true])->assertOk();
    acxCall($t->admin, 'POST', "/payroll-periods/{$p}/approve")->assertOk();
    acxCall($t->payroll, 'POST', "/payroll-periods/{$p}/close")->assertOk();

    return $p;
}

/** Entrega al suscriptor los eventos pendientes de un tipo (como el despacho del outbox). */
function acxDeliver(string $type, object $subscriber): void
{
    TenancyScope::runAs(ACX_TENANT, function () use ($type, $subscriber): void {
        foreach (OutboxEvent::query()->where('event_type', $type)->orderBy('occurred_at')->get() as $e) {
            $subscriber->handle($e);
        }
    });
}

test('PRV-1 · la provisión mensual usa los conceptos truncos, concilia con lo pagado y el detalle exige permiso de sueldos', function (): void {
    $may = acxCall($this->payroll, 'POST', '/provision-runs', ['legal_entity_id' => $this->entity, 'period_code' => '2026-05'])->assertCreated();
    $this->assertMatchesOpenApi($may, 'post', '/provision-runs', 201);
    expect($may->json('data.status'))->toBe('calculated')
        ->and(BigDecimal::of($may->json('data.totals.gratification.accumulated.amount'))->isPositive())->toBeTrue()
        ->and(BigDecimal::of($may->json('data.totals.cts.accumulated.amount'))->isPositive())->toBeTrue()
        ->and(BigDecimal::of($may->json('data.totals.vacation.accumulated.amount'))->isPositive())->toBeTrue()
        ->and($may->json('data.journal_entry_id'))->not->toBeNull();

    // RN-PRV-03 · El acumulado es exactamente lo que daría la liquidación al cierre del mes.
    $settlement = TenancyScope::runAs(ACX_TENANT, fn () => app(PayrollEngine::class)->calculate($this->a, '2026-05-01', '2026-05-31', 'settlement', null, ['liq_indemnizacion' => false, 'remuneracion_del_mes' => false]));
    $grat = collect($settlement['result']['lines'])->firstWhere('concept_code', 'gratificacion_trunca')['amount']['amount'];
    expect($may->json('data.totals.gratification.accumulated.amount'))->toBe((string) BigDecimal::of($grat)->toScale(2));

    $june = acxCall($this->payroll, 'POST', '/provision-runs', ['legal_entity_id' => $this->entity, 'period_code' => '2026-06'])->assertCreated();
    $monthAmount = BigDecimal::of($june->json('data.totals.gratification.amount.amount'));
    expect((string) $monthAmount->toScale(2))->toBe((string) BigDecimal::of($june->json('data.totals.gratification.accumulated.amount'))->minus(BigDecimal::of($may->json('data.totals.gratification.accumulated.amount')))->toScale(2));

    // RN-PRV-04 · En julio se paga la gratificación: la provisión acumulada se aplica contra el pago y la diferencia es ajuste.
    TenancyScope::runAs(ACX_TENANT, function (): void {
        $group = (string) DB::table('payroll_groups')->insertGetId(['tenant_id' => ACX_TENANT, 'code' => 'GRAT', 'name' => 'Gratificación', 'legal_entity_id' => $this->entity, 'currency' => 'PEN']);
        $period = (string) DB::table('payroll_periods')->insertGetId(['tenant_id' => ACX_TENANT, 'payroll_group_id' => $group, 'period_year' => 2026, 'period_number' => 7,
            'kind' => 'gratification', 'starts_on' => '2026-07-01', 'ends_on' => '2026-07-31', 'payment_date' => '2026-07-15', 'status' => 'closed']);
        $run = (string) DB::table('payroll_runs')->insertGetId(['tenant_id' => ACX_TENANT, 'payroll_period_id' => $period, 'run_number' => 1, 'status' => 'closed']);
        $row = (string) DB::table('payroll_run_employments')->insertGetId(['tenant_id' => ACX_TENANT, 'payroll_run_id' => $run, 'employment_id' => $this->a, 'status' => 'calculated', 'currency' => 'PEN']);
        DB::table('payroll_run_lines')->insert(['tenant_id' => ACX_TENANT, 'payroll_run_id' => $run, 'payroll_run_employment_id' => $row,
            'payroll_concept_id' => DB::table('payroll_concepts')->where('code', 'gratificacion')->value('id'), 'amount' => '3000.00', 'currency' => 'PEN', 'origin' => 'calculated', 'trace' => '{}']);
    });
    $july = acxCall($this->payroll, 'POST', '/provision-runs', ['legal_entity_id' => $this->entity, 'period_code' => '2026-07'])->assertCreated();
    $rec = acxCall($this->accountant, 'GET', '/provision-runs/'.$july->json('data.id').'/reconciliation')->assertOk();
    $this->assertMatchesOpenApi($rec, 'get', '/provision-runs/{id}/reconciliation', 200);
    $g = collect($rec->json('data.by_kind'))->firstWhere('kind', 'gratification');
    expect($g['paid']['amount'])->toBe('3000.00')
        ->and($g['previous_accumulated']['amount'])->toBe($june->json('data.totals.gratification.accumulated.amount'))
        ->and($g['adjustment']['amount'])->toBe((string) BigDecimal::of('3000.00')->minus(BigDecimal::of($g['previous_accumulated']['amount']))->toScale(2))
        ->and($rec->json('data.by_employment'))->toHaveCount(1);

    // Detalle por trabajador: el contador (con sueldos) ve montos y queda registro; sin sueldos no viajan.
    $withSalary = acxCall($this->accountant, 'GET', '/provisions?period=2026-07')->assertOk();
    $this->assertMatchesOpenApi($withSalary, 'get', '/provisions', 200);
    expect($withSalary->json('data.0'))->toHaveKey('accumulated_amount')
        ->and(TenancyScope::runAs(ACX_TENANT, fn () => DB::table('data_access_logs')->where('user_id', $this->accountant->id)->exists()))->toBeTrue();
    $noSalary = acxCall($this->noSalary, 'GET', '/provisions?period=2026-07')->assertOk();
    expect($noSalary->json('data.0'))->not->toHaveKey('amount')->not->toHaveKey('accumulated_amount');
    expect(acxCall($this->noSalary, 'GET', '/provision-runs/'.$july->json('data.id').'/reconciliation')->assertOk()->json('data.by_employment'))->toBeNull();
    // Los totales por tipo sí los ve.
    expect(acxCall($this->noSalary, 'GET', '/provision-runs/'.$july->json('data.id'))->assertOk()->json('data.totals.gratification.paid.amount'))->toBe('3000.00');

    // Contabilizada (su asiento exportado), no se recalcula.
    TenancyScope::runAs(ACX_TENANT, fn () => DB::table('journal_entries')->where('provision_run_id', $may->json('data.id'))->update(['status' => 'exported']));
    $posted = acxCall($this->payroll, 'POST', '/provision-runs', ['legal_entity_id' => $this->entity, 'period_code' => '2026-05'])->assertStatus(409);
    $this->assertMatchesOpenApi($posted, 'post', '/provision-runs', 409);
    expect($posted->json('error.code'))->toBe('provision_posted');
});

test('PRV-1 · permisos, módulo, validación y aislamiento de provisiones', function (): void {
    $this->assertMatchesOpenApi(acxCall($this->employee, 'GET', '/provision-runs')->assertForbidden(), 'get', '/provision-runs', 403);
    acxCall($this->accountant, 'POST', '/provision-runs', ['legal_entity_id' => $this->entity, 'period_code' => '2026-05'])->assertForbidden();
    $bad = acxCall($this->payroll, 'POST', '/provision-runs', ['legal_entity_id' => $this->entity, 'period_code' => '2026-13'])->assertStatus(422);
    $this->assertMatchesOpenApi($bad, 'post', '/provision-runs', 422);
    $run = acxCall($this->payroll, 'POST', '/provision-runs', ['legal_entity_id' => $this->entity, 'period_code' => '2026-05'])->assertCreated()->json('data.id');
    $this->assertMatchesOpenApi(acxCall($this->other, 'GET', "/provision-runs/{$run}")->assertNotFound(), 'get', '/provision-runs/{id}', 404);
    acxCall($this->other, 'GET', "/provision-runs/{$run}/reconciliation")->assertNotFound();
    expect(acxCall($this->other, 'GET', '/provisions')->assertOk()->json('data'))->toBe([]);
    IdentityFixtures::disableModule(ACX_TENANT, 'payroll');
    $off = acxCall($this->payroll, 'GET', '/provision-runs')->assertForbidden();
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

test('PRV-2 · el asiento del periodo cuadra, se reparte por centro de costo, señala el concepto sin regla y se abre hasta trabajadores', function (): void {
    $p = acxClosedPeriod($this);
    // El cierre genera el asiento (y la provisión del mes) por el outbox.
    acxDeliver(DomainEventTypes::PAYROLL_CLOSED, app(AccountForClosedPeriod::class));
    $list = acxCall($this->accountant, 'GET', "/accounting-entries?payroll_period_id={$p}")->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/accounting-entries', 200);
    $entry = $list->json('data.0');
    expect($entry['source'])->toBe('payroll')->and($entry['complete'])->toBeFalse()
        ->and(collect($entry['missing_rules'])->pluck('concept_code')->all())->toBe(['MOVILIDAD'])
        ->and($entry['allowed_actions'])->not->toContain('export');
    // RN-PRV-01 · Sin cuadre completo no se exporta.
    $blocked = acxCall($this->payroll, 'POST', "/accounting-entries/{$entry['id']}/export")->assertStatus(409);
    $this->assertMatchesOpenApi($blocked, 'post', '/accounting-entries/{id}/export', 409);
    expect($blocked->json('error.code'))->toBe('entry_incomplete');
    // Se agrega la regla y se regenera el borrador.
    TenancyScope::runAs(ACX_TENANT, fn () => DB::table('concept_account_mappings')->insert(['tenant_id' => ACX_TENANT,
        'payroll_concept_id' => DB::table('payroll_concepts')->where('code', 'MOVILIDAD')->value('id'),
        'debit_account_id' => DB::table('accounting_accounts')->where('code', '6211')->value('id'), 'credit_account_id' => DB::table('accounting_accounts')->where('code', '4111')->value('id'), 'valid_from' => '2020-01-01']));
    $new = acxCall($this->payroll, 'POST', '/accounting-entries', ['payroll_period_id' => $p, 'regenerate' => true])->assertCreated();
    $this->assertMatchesOpenApi($new, 'post', '/accounting-entries', 201);
    expect($new->json('data.complete'))->toBeTrue()->and($new->json('data.balanced'))->toBeTrue()
        ->and($new->json('data.total_debit'))->toBe($new->json('data.total_credit'))
        ->and(acxCall($this->payroll, 'GET', "/accounting-entries/{$entry['id']}")->json('data.status'))->toBe('voided');
    // Total del debe: 3000 + 100 + 270 (ESSALUD); repartido 60/40 entre los centros de costo.
    expect($new->json('data.total_debit.amount'))->toBe('3370.00');
    $gasto = collect($new->json('data.lines'))->where('account_code', '6211');
    expect($gasto->firstWhere('cost_center_code', 'CC-ADM')['debit']['amount'])->toBe('1860.00')
        ->and($gasto->firstWhere('cost_center_code', 'CC-VEN')['debit']['amount'])->toBe('1240.00');

    // Detalle: conceptos para todos; trabajadores solo con permiso de sueldos.
    $id = $new->json('data.id');
    $drill = acxCall($this->accountant, 'GET', "/accounting-entries/{$id}/drilldown?account_code=6211")->assertOk();
    $this->assertMatchesOpenApi($drill, 'get', '/accounting-entries/{id}/drilldown', 200);
    expect(collect($drill->json('data.concepts'))->pluck('concept_code')->sort()->values()->all())->toBe(['BASICO', 'MOVILIDAD'])
        ->and($drill->json('data.employments'))->toHaveCount(2);
    expect(acxCall($this->noSalary, 'GET', "/accounting-entries/{$id}/drilldown?account_code=6211")->assertOk()->json('data.employments'))->toBeNull();

    // Contabilizado con la referencia del ERP; repetir la acción no procede.
    $posted = acxCall($this->payroll, 'POST', "/accounting-entries/{$id}/post", ['external_reference' => 'ERP-77'])->assertOk();
    $this->assertMatchesOpenApi($posted, 'post', '/accounting-entries/{id}/post', 200);
    expect($posted->json('data.status'))->toBe('posted');
    $again = acxCall($this->payroll, 'POST', "/accounting-entries/{$id}/post")->assertStatus(409);
    expect($again->json('error.code'))->toBe('invalid_transition');
    expect(TenancyScope::runAs(ACX_TENANT, fn () => DB::table('audit_events')->where('action', 'journal_entry.posted')->where('entity_id', $id)->exists()))->toBeTrue();

    // Aislamiento, permiso y módulo.
    $this->assertMatchesOpenApi(acxCall($this->other, 'GET', "/accounting-entries/{$id}")->assertNotFound(), 'get', '/accounting-entries/{id}', 404);
    acxCall($this->other, 'POST', "/accounting-entries/{$id}/export")->assertNotFound();
    $this->assertMatchesOpenApi(acxCall($this->employee, 'GET', '/accounting-entries')->assertForbidden(), 'get', '/accounting-entries', 403);
    acxCall($this->payroll, 'POST', '/accounting-entries', [])->assertStatus(422);
    IdentityFixtures::disableModule(ACX_TENANT, 'payroll');
    expect(acxCall($this->payroll, 'GET', "/accounting-entries/{$id}")->assertForbidden()->json('error.code'))->toBe('module_not_enabled');
});

test('PRV-3 · el formato se define sin programar, se exporta con idempotencia, se reenvía al reabrir y se envía al ERP por el puerto', function (): void {
    TenancyScope::runAs(ACX_TENANT, fn () => DB::table('concept_account_mappings')->insert(['tenant_id' => ACX_TENANT,
        'payroll_concept_id' => DB::table('payroll_concepts')->where('code', 'MOVILIDAD')->value('id'),
        'debit_account_id' => DB::table('accounting_accounts')->where('code', '6211')->value('id'), 'credit_account_id' => DB::table('accounting_accounts')->where('code', '4111')->value('id'), 'valid_from' => '2020-01-01']));
    $p = acxClosedPeriod($this);
    $id = acxCall($this->payroll, 'POST', '/accounting-entries', ['payroll_period_id' => $p])->assertCreated()->json('data.id');

    $invalid = acxCall($this->payroll, 'POST', '/accounting-export-templates', ['name' => 'Malo', 'delimiter' => ';', 'decimal_separator' => ',', 'date_format' => 'd/m/Y', 'columns' => [['field' => 'sueldo']]])->assertStatus(422);
    $this->assertMatchesOpenApi($invalid, 'post', '/accounting-export-templates', 422);
    acxCall($this->accountant, 'POST', '/accounting-export-templates', ['name' => 'x'])->assertForbidden();
    $tpl = acxCall($this->payroll, 'POST', '/accounting-export-templates', ['name' => 'ERP local', 'format' => 'csv', 'delimiter' => ';', 'decimal_separator' => ',',
        'date_format' => 'd/m/Y', 'include_header' => true, 'layout' => 'summary', 'is_default' => true,
        'columns' => [['field' => 'entry_date', 'header' => 'Fecha'], ['field' => 'account_code', 'header' => 'Cuenta'], ['field' => 'cost_center_code', 'header' => 'CC'], ['field' => 'debit', 'header' => 'Debe'], ['field' => 'credit', 'header' => 'Haber']]])->assertCreated();
    $this->assertMatchesOpenApi($tpl, 'post', '/accounting-export-templates', 201);
    $patched = acxCall($this->payroll, 'PATCH', '/accounting-export-templates/'.$tpl->json('data.id'), ['name' => 'ERP local v2'])->assertOk();
    $this->assertMatchesOpenApi($patched, 'patch', '/accounting-export-templates/{id}', 200);
    $this->assertMatchesOpenApi(acxCall($this->accountant, 'GET', '/accounting-export-templates')->assertOk(), 'get', '/accounting-export-templates', 200);

    $key = (string) Str::uuid();
    $exp = acxCall($this->accountant, 'POST', "/accounting-entries/{$id}/export", ['template_id' => $tpl->json('data.id')], $key)->assertOk();
    $this->assertMatchesOpenApi($exp, 'post', '/accounting-entries/{id}/export', 200);
    expect($exp->json('data.status'))->toBe('exported');
    $again = acxCall($this->accountant, 'POST', "/accounting-entries/{$id}/export", ['template_id' => $tpl->json('data.id')], $key)->assertOk();
    expect($again->json('data.export.id'))->toBe($exp->json('data.export.id'));
    $file = acxCall($this->accountant, 'GET', '/accounting-exports/'.$exp->json('data.export.id').'/download')->assertOk();
    $lines = explode("\r\n", trim((string) $file->getContent()));
    expect($lines[0])->toBe('Fecha;Cuenta;CC;Debe;Haber')
        ->and($lines)->toContain('31/05/2026;6211;CC-ADM;1860,00;0,00');
    $this->assertMatchesOpenApi(acxCall($this->accountant, 'GET', "/accounting-entries/{$id}/exports")->assertOk(), 'get', '/accounting-entries/{id}/exports', 200);

    // RN-PRV-07 · Reabierto el periodo, el asiento exportado queda marcado para reenvío y exige reversa.
    TenancyScope::runAs(ACX_TENANT, fn () => app(JournalEntries::class)->onPeriodReopened($p));
    expect(acxCall($this->accountant, 'GET', "/accounting-entries/{$id}")->json('data.resend_required'))->toBeTrue();
    $rev = acxCall($this->payroll, 'POST', "/accounting-entries/{$id}/reverse", ['reason' => 'Periodo reabierto'])->assertCreated();
    $this->assertMatchesOpenApi($rev, 'post', '/accounting-entries/{id}/reverse', 201);
    expect($rev->json('data.reverses_entry_id'))->toBe($id)->and($rev->json('data.total_debit'))->toBe($exp->json('data.total_credit'));
    $twice = acxCall($this->payroll, 'POST', "/accounting-entries/{$id}/reverse", ['reason' => 'otra vez'])->assertStatus(409);
    $this->assertMatchesOpenApi($twice, 'post', '/accounting-entries/{id}/reverse', 409);
    expect(acxCall($this->accountant, 'GET', "/accounting-entries/{$id}")->json('data.resend_required'))->toBeFalse();

    // RN-PRV-08 · Envío por API: sale por el outbox y el puerto, con idempotencia; registra la referencia del ERP.
    $erp = new FakeAccountingErpAdapter;
    app(IntegrationManager::class)->setAccountingErpAdapter($erp);
    $revId = $rev->json('data.id');
    acxCall($this->accountant, 'POST', "/accounting-entries/{$revId}/export", ['channel' => 'api'])->assertOk();
    acxDeliver(DomainEventTypes::ACCOUNTING_ENTRY_EXPORTED, app(SendAccountingExport::class));
    acxDeliver(DomainEventTypes::ACCOUNTING_ENTRY_EXPORTED, app(SendAccountingExport::class));
    $after = acxCall($this->accountant, 'GET', "/accounting-entries/{$revId}")->assertOk();
    expect($after->json('data.status'))->toBe('posted')->and($after->json('data.external_reference'))->toStartWith('ERP-')
        ->and($erp->sent())->toHaveCount(1);
    acxCall($this->other, 'GET', '/accounting-exports/'.$exp->json('data.export.id').'/download')->assertNotFound();
});

test('PRV-4 · el costo laboral coincide con el asiento y sin permiso de sueldos solo muestra totales por unidad', function (): void {
    TenancyScope::runAs(ACX_TENANT, fn () => DB::table('concept_account_mappings')->insert(['tenant_id' => ACX_TENANT,
        'payroll_concept_id' => DB::table('payroll_concepts')->where('code', 'MOVILIDAD')->value('id'),
        'debit_account_id' => DB::table('accounting_accounts')->where('code', '6211')->value('id'), 'credit_account_id' => DB::table('accounting_accounts')->where('code', '4111')->value('id'), 'valid_from' => '2020-01-01']));
    $p = acxClosedPeriod($this);
    $entry = acxCall($this->payroll, 'POST', '/accounting-entries', ['payroll_period_id' => $p])->assertCreated();
    $report = acxCall($this->accountant, 'GET', "/labor-cost?legal_entity_id={$this->entity}&period=2026-05")->assertOk();
    $this->assertMatchesOpenApi($report, 'get', '/labor-cost', 200);
    // Costo = debe de los conceptos de costo del asiento (todo su debe: sin descuentos en este caso).
    expect($report->json('data.total.amount'))->toBe($entry->json('data.total_debit.amount'))
        ->and($report->json('data.by_cost_center'))->toHaveCount(2)
        ->and($report->json('data.by_employment.0.total.amount'))->toBe('3370.00');
    $limited = acxCall($this->noSalary, 'GET', "/labor-cost?legal_entity_id={$this->entity}&period=2026-05")->assertOk();
    expect($limited->json('data.by_unit.0.total.amount'))->toBe('3370.00')
        ->and($limited->json('data'))->not->toHaveKey('by_employment')->not->toHaveKey('by_cost_center');
    $this->assertMatchesOpenApi(acxCall($this->accountant, 'GET', "/labor-cost?legal_entity_id={$this->entity}&period=2026-5")->assertStatus(422), 'get', '/labor-cost', 422);
    acxCall($this->employee, 'GET', "/labor-cost?legal_entity_id={$this->entity}&period=2026-05")->assertForbidden();
    acxCall($this->other, 'GET', "/labor-cost?legal_entity_id={$this->entity}&period=2026-05")->assertNotFound();
});

test('PRV-5 · el simulador público coincide con la planilla, no guarda datos, pide captcha y limita por dirección de red', function (): void {
    config(['payroll.simulator_per_minute' => 3]);
    $tenants = DB::table('tenants')->count();
    $people = DB::table('people')->count();
    $sim = acxCall(null, 'POST', '/public/labor-cost-simulations', ['monthly_salary' => '2500.00', 'labor_regime' => 'pe_general', 'pension_system' => 'onp', 'family_allowance' => false, 'captcha_token' => 'ok'])->assertOk();
    $this->assertMatchesOpenApi($sim, 'post', '/public/labor-cost-simulations', 200);
    expect(DB::table('tenants')->count())->toBe($tenants)->and(DB::table('people')->count())->toBe($people);
    // Usa la organización fija de simulación (sembrada por migración, sin usuarios) y no deja nada en ella.
    $sim_tenant = LaborCostSimulator::SIMULATION_TENANT;
    expect(DB::table('tenants')->where('id', $sim_tenant)->where('is_demo', true)->where('status', 'suspended')->exists())->toBeTrue()
        ->and(TenancyScope::runAs($sim_tenant, fn () => DB::table('users')->count() + DB::table('employments')->count() + DB::table('legal_entities')->count() + DB::table('payroll_concepts')->count()))->toBe(0);

    // El mismo caso calculado por la planilla de una organización real.
    $expected = TenancyScope::runAs(ACX_OTHER, function (): array {
        app(PayrollConceptsPackComponent::class)->apply('PE', null);
        $entity = PayrollFixtures::entity();
        $emp = PayrollFixtures::employment($entity, '2024-01-01', [['amount' => '2500.00', 'valid_from' => '2024-01-01']]);
        DB::table('employment_pension_affiliations')->insert(['tenant_id' => ACX_OTHER, 'employment_id' => $emp, 'pension_system' => 'onp', 'valid_from' => '2024-01-01']);
        $month = now('America/Lima')->startOfMonth();

        return app(PayrollEngine::class)->calculate($emp, $month->toDateString(), $month->endOfMonth()->toDateString(), 'regular', null,
            ['sistema_pension' => 'onp', 'afp_comision_tipo' => '', 'sistema_salud' => 'essalud', 'tiene_asignacion_familiar' => false, 'hijos_asignacion_familiar' => '0'])['result'];
    });
    expect($sim->json('data.monthly.net.amount'))->toBe((string) BigDecimal::of($expected['totals']['net'])->toScale(2))
        ->and($sim->json('data.monthly.employer_cost.amount'))->toBe((string) BigDecimal::of($expected['totals']['employer_cost'])->toScale(2));
    // Cada monto con su parámetro y norma.
    $withParams = collect($sim->json('data.lines'))->first(fn ($l) => $l['parameters'] !== []);
    expect($withParams)->not->toBeNull()->and($withParams['parameters'][0])->toHaveKeys(['code', 'value', 'valid_from', 'legal_source']);

    $this->assertMatchesOpenApi(acxCall(null, 'POST', '/public/labor-cost-simulations', ['monthly_salary' => '-1', 'labor_regime' => 'pe_general', 'captcha_token' => 'ok'])->assertStatus(422), 'post', '/public/labor-cost-simulations', 422);
    acxCall(null, 'POST', '/public/labor-cost-simulations', ['monthly_salary' => '2500.00', 'labor_regime' => 'pe_general', 'captcha_token' => 'fail'])->assertStatus(422);
    $limited = acxCall(null, 'POST', '/public/labor-cost-simulations', ['monthly_salary' => '2500.00', 'labor_regime' => 'pe_general', 'captcha_token' => 'ok'])->assertStatus(429);
    $this->assertMatchesOpenApi($limited, 'post', '/public/labor-cost-simulations', 429);
});

test('INT-2 · con un ERP conectado el asiento sale por su conector, se marca con su referencia y un rechazo muestra el motivo', function (): void {
    TenancyScope::runAs(ACX_TENANT, fn () => DB::table('concept_account_mappings')->insert(['tenant_id' => ACX_TENANT,
        'payroll_concept_id' => DB::table('payroll_concepts')->where('code', 'MOVILIDAD')->value('id'),
        'debit_account_id' => DB::table('accounting_accounts')->where('code', '6211')->value('id'), 'credit_account_id' => DB::table('accounting_accounts')->where('code', '4111')->value('id'), 'valid_from' => '2020-01-01']));
    $p = acxClosedPeriod($this);
    $id = (string) acxCall($this->payroll, 'POST', '/accounting-entries', ['payroll_period_id' => $p])->assertCreated()->json('data.id');
    $fake = new FakeConnectorAdapter;
    app(IntegrationManager::class)->setConnectorAdapter($fake);
    $erp = (string) acxCall($this->admin, 'POST', '/integrations', ['connector_code' => 'odoo', 'name' => 'Odoo contable', 'legal_entity_id' => $this->entity,
        'config' => ['base_url' => 'https://odoo.example.test'], 'credentials' => ['api_key' => 'odoo-key']])->assertCreated()->json('data.id');
    acxCall($this->admin, 'POST', "/integrations/{$erp}/activate")->assertOk();

    $exp = acxCall($this->accountant, 'POST', "/accounting-entries/{$id}/export", ['channel' => 'api'])->assertOk();
    $exportId = (string) $exp->json('data.export.id');
    $fake->reject($exportId, 'La cuenta 6211 está cerrada en el ERP');
    acxDeliver(DomainEventTypes::ACCOUNTING_ENTRY_EXPORTED, app(SendAccountingExport::class));
    $exports = acxCall($this->accountant, 'GET', "/accounting-entries/{$id}/exports")->assertOk();
    $this->assertMatchesOpenApi($exports, 'get', '/accounting-entries/{id}/exports', 200);
    $row = collect($exports->json('data'))->firstWhere('id', $exportId);
    expect($row['status'])->toBe('failed')->and($row['error'])->toBe('La cuenta 6211 está cerrada en el ERP')->and($row['integration_id'])->toBe($erp);

    // Corregida la cuenta en el ERP, el reintento lo registra con el identificador del sistema destino.
    app(IntegrationManager::class)->setConnectorAdapter(new FakeConnectorAdapter);
    acxDeliver(DomainEventTypes::ACCOUNTING_ENTRY_EXPORTED, app(SendAccountingExport::class));
    $after = acxCall($this->accountant, 'GET', "/accounting-entries/{$id}")->assertOk();
    expect($after->json('data.status'))->toBe('posted')->and($after->json('data.external_reference'))->toStartWith('EXT-');
    expect(collect(acxCall($this->accountant, 'GET', "/accounting-entries/{$id}/exports")->json('data'))->firstWhere('id', $exportId)['external_reference'])->toStartWith('EXT-');
});
