<?php

/**
 * PRE-1 a PRE-3 · Préstamos con cronograma, adelantos con saldo consultable y descuento automático en planilla
 * dentro del tope (reprogramación informada). Caso feliz, permiso, módulo apagado, 422, aislamiento,
 * transiciones inválidas, auditoría y contrato de cada respuesta.
 */

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Payroll\Application\PayrollRuns;
use App\Modules\Payroll\Infrastructure\Subscribers\PayAdvanceByWallet;
use App\Modules\Payroll\Infrastructure\Subscribers\SettleLoanDeductions;
use App\Shared\Integrations\Fake\FakeWalletPayoutAdapter;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;
use Tests\Support\PayrollFixtures;

uses(DatabaseTransactions::class);

const LNX_TENANT = 'aaaaaaaa-0f1f-4000-8000-00000000000a';
const LNX_OTHER = 'bbbbbbbb-0f1f-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    Storage::fake('s3');
    config(['files.disk' => 's3']);
    TenancyScope::clear();
    app(LegalParameters::class)->sync('PE');
    foreach ([LNX_TENANT => 'lnx-org', LNX_OTHER => 'lnx-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->payroll = lnxUser(LNX_TENANT, 'payroll');
    $this->admin = lnxUser(LNX_TENANT, 'admin_empresa');
    $this->employee = lnxUser(LNX_TENANT, 'empleado');
    $this->other = lnxUser(LNX_OTHER, 'admin_empresa');
    [$this->entity, $this->a] = TenancyScope::runAs(LNX_TENANT, function (): array {
        PayrollFixtures::concept(['code' => 'BASICO', 'kind' => 'earning', 'formula' => 'sueldo_tramos', 'sort_order' => 1, 'kinds' => ['regular']]);
        PayrollFixtures::concept(['code' => 'dscto_prestamo', 'kind' => 'deduction', 'sort_order' => 300]);
        PayrollFixtures::concept(['code' => 'dscto_adelanto', 'kind' => 'deduction', 'sort_order' => 301]);
        PayrollFixtures::parameter('dias_base_mes', '30');
        $entity = PayrollFixtures::entity();

        return [$entity, PayrollFixtures::employment($entity, '2025-01-01', [['amount' => '2000.00', 'valid_from' => '2025-01-01']])];
    });
});

afterEach(fn () => TenancyScope::clear());

function lnxUser(string $tenant, string $role): User
{
    return TenancyScope::runAs($tenant, function () use ($role): User {
        $u = User::factory()->create();
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/** @param array<string, mixed> $body */
function lnxCall(User $user, string $method, string $path, array $body = []): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    test()->flushHeaders();

    return test()->actingAs($user, 'ayni')
        ->withHeaders(['X-Tenant-Id' => $user->tenant_id, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->json($method, '/api/v1'.$path, $body);
}

/** Préstamo aprobado y desembolsado. */
function lnxLoan(object $t, string $principal, int $installments, string $firstDue): string
{
    $id = (string) lnxCall($t->payroll, 'POST', '/loans', ['employment_id' => $t->a, 'principal' => $principal, 'installments' => $installments, 'first_due_on' => $firstDue])->assertCreated()->json('data.id');
    lnxCall($t->admin, 'POST', "/loans/{$id}/approve")->assertOk();
    lnxCall($t->payroll, 'POST', "/loans/{$id}/disburse")->assertOk();

    return $id;
}

function lnxPeriod(object $t, int $month): string
{
    $group = DB::table('payroll_groups')->where('tenant_id', LNX_TENANT)->value('id')
        ?? lnxCall($t->admin, 'POST', '/payroll-groups', ['code' => 'MENS', 'name' => 'Mensual', 'legal_entity_id' => $t->entity, 'payment_day' => 28, 'cutoff_day' => 25])->assertCreated()->json('data.id');

    return (string) lnxCall($t->admin, 'POST', '/payroll-periods', ['payroll_group_id' => $group, 'period_year' => 2026, 'period_number' => $month])->assertCreated()->json('data.id');
}

function lnxCalculate(object $t, string $period): void
{
    $run = (string) lnxCall($t->payroll, 'POST', "/payroll-periods/{$period}/calculate")->assertOk()->json('data.last_run.id');
    TenancyScope::runAs(LNX_TENANT, fn () => app(PayrollRuns::class)->process($run));
}

test('PRE-1 · el préstamo muestra cuotas, periodos y saldo; se refinancia y se cancela por adelantado con registro', function (): void {
    $created = lnxCall($this->payroll, 'POST', '/loans', ['employment_id' => $this->a, 'principal' => '1000.00', 'installments' => 3, 'first_due_on' => '2026-05-31', 'purpose' => 'Salud'])->assertCreated();
    $this->assertMatchesOpenApi($created, 'post', '/loans', 201);
    $id = $created->json('data.id');
    expect($created->json('data.status'))->toBe('requested')->and($created->json('data.number'))->toStartWith('PR-');
    $patched = lnxCall($this->payroll, 'PATCH', "/loans/{$id}", ['installments' => 4, 'status' => 'paid'])->assertOk();
    $this->assertMatchesOpenApi($patched, 'patch', '/loans/{id}', 200);
    expect($patched->json('data.installments'))->toBe(4)->and($patched->json('data.status'))->toBe('requested');

    $this->assertMatchesOpenApi(lnxCall($this->admin, 'POST', "/loans/{$id}/approve")->assertOk(), 'post', '/loans/{id}/approve', 200);
    $disbursed = lnxCall($this->payroll, 'POST', "/loans/{$id}/disburse", ['disbursed_on' => '2026-05-02'])->assertOk();
    $this->assertMatchesOpenApi($disbursed, 'post', '/loans/{id}/disburse', 200);
    $schedule = $disbursed->json('data.schedule');
    expect($schedule)->toHaveCount(4)
        ->and(array_column($schedule, 'due_on'))->toBe(['2026-05-31', '2026-06-30', '2026-07-31', '2026-08-31'])
        ->and(array_column($schedule, 'period'))->toBe(['2026-05', '2026-06', '2026-07', '2026-08'])
        ->and(array_map(fn ($i) => $i['amount']['amount'], $schedule))->toBe(['250.00', '250.00', '250.00', '250.00'])
        ->and($schedule[3]['balance_after']['amount'])->toBe('0.00')
        ->and($disbursed->json('data.balance.amount'))->toBe('1000.00');

    // Transiciones inválidas y edición fuera de «Solicitado».
    $invalid = lnxCall($this->admin, 'POST', "/loans/{$id}/approve")->assertStatus(409);
    $this->assertMatchesOpenApi($invalid, 'post', '/loans/{id}/approve', 409);
    expect($invalid->json('error.code'))->toBe('invalid_transition');
    lnxCall($this->payroll, 'PATCH', "/loans/{$id}", ['installments' => 2])->assertStatus(409);

    // RN-PRE-08 · Refinanciación: el cronograma anterior se cierra y el nuevo queda enlazado.
    $ref = lnxCall($this->payroll, 'POST', "/loans/{$id}/refinance", ['installments' => 2, 'first_due_on' => '2026-06-30', 'reason' => 'Pide plazo menor'])->assertCreated();
    $this->assertMatchesOpenApi($ref, 'post', '/loans/{id}/refinance', 201);
    expect($ref->json('data.refinanced_from_loan_id'))->toBe($id)->and($ref->json('data.principal.amount'))->toBe('1000.00')
        ->and($ref->json('data.schedule'))->toHaveCount(2);
    $old = lnxCall($this->payroll, 'GET', "/loans/{$id}")->assertOk();
    $this->assertMatchesOpenApi($old, 'get', '/loans/{id}', 200);
    expect($old->json('data.status'))->toBe('refinanced')->and(array_unique(array_column($old->json('data.schedule'), 'status')))->toBe(['cancelled']);
    $this->assertMatchesOpenApi(lnxCall($this->payroll, 'POST', "/loans/{$id}/refinance", ['installments' => 2, 'reason' => 'x'])->assertStatus(409), 'post', '/loans/{id}/refinance', 409);

    // Pago anticipado total con registro.
    $newId = $ref->json('data.id');
    $prepaid = lnxCall($this->payroll, 'POST', "/loans/{$newId}/prepay", ['payment_reference' => 'DEP-123', 'reason' => 'Cancela con su bono'])->assertOk();
    $this->assertMatchesOpenApi($prepaid, 'post', '/loans/{id}/prepay', 200);
    expect($prepaid->json('data.status'))->toBe('paid')->and($prepaid->json('data.balance.amount'))->toBe('0.00')
        ->and(array_unique(array_column($prepaid->json('data.schedule'), 'status')))->toBe(['paid_direct']);
    expect(TenancyScope::runAs(LNX_TENANT, fn () => DB::table('audit_events')->where('entity_type', 'loan')->whereIn('action', ['loan.refinance', 'loan.prepay'])->count()))->toBe(2);

    $list = lnxCall($this->payroll, 'GET', '/loans')->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/loans', 200);
    expect($list->json('data'))->toHaveCount(2);
});

test('PRE-1 · permisos, módulo, validación y aislamiento de préstamos', function (): void {
    $bad = lnxCall($this->payroll, 'POST', '/loans', ['employment_id' => $this->a, 'principal' => '0', 'installments' => 0])->assertStatus(422);
    $this->assertMatchesOpenApi($bad, 'post', '/loans', 422);
    $id = (string) lnxCall($this->payroll, 'POST', '/loans', ['employment_id' => $this->a, 'principal' => '500.00', 'installments' => 2])->assertCreated()->json('data.id');
    $this->assertMatchesOpenApi(lnxCall($this->employee, 'POST', "/loans/{$id}/approve")->assertForbidden(), 'post', '/loans/{id}/approve', 403);
    $this->assertMatchesOpenApi(lnxCall($this->other, 'GET', "/loans/{$id}")->assertNotFound(), 'get', '/loans/{id}', 404);
    lnxCall($this->other, 'POST', "/loans/{$id}/approve")->assertNotFound();
    lnxCall($this->other, 'POST', '/loans', ['employment_id' => $this->a, 'principal' => '500.00', 'installments' => 2])->assertStatus(422);
    // El empleado sin relación propia no ve préstamos ajenos.
    expect(lnxCall($this->employee, 'GET', '/loans')->assertOk()->json('data'))->toBe([]);
    // RN-PRE-03 · Una cuota por encima del neto no se aprueba.
    $big = (string) lnxCall($this->payroll, 'POST', '/loans', ['employment_id' => $this->a, 'principal' => '9000.00', 'installments' => 2])->assertCreated()->json('data.id');
    expect(lnxCall($this->admin, 'POST', "/loans/{$big}/approve")->assertStatus(422)->json('error.code'))->toBe('exceeds_discount_capacity');
    IdentityFixtures::disableModule(LNX_TENANT, 'advances');
    $off = lnxCall($this->payroll, 'GET', '/loans')->assertForbidden();
    $this->assertMatchesOpenApi($off, 'get', '/loans', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

test('PRE-2 · el adelanto se descuenta en el periodo indicado (o el siguiente si está cerrado) y el saldo es consultable', function (): void {
    $may = lnxPeriod($this, 5);
    TenancyScope::runAs(LNX_TENANT, function () use ($may): void {
        DB::table('payroll_group_members')->insert(['tenant_id' => LNX_TENANT, 'employment_id' => $this->a,
            'payroll_group_id' => DB::table('payroll_periods')->where('id', $may)->value('payroll_group_id'), 'valid_from' => '2025-01-01']);
        DB::table('payroll_periods')->where('id', $may)->update(['status' => 'in_review']);
    });
    $adv = lnxCall($this->payroll, 'POST', '/salary-advances', ['employment_id' => $this->a, 'amount' => '300.00', 'period_code' => '2026-05', 'channel' => 'bank'])->assertCreated();
    $this->assertMatchesOpenApi($adv, 'post', '/salary-advances', 201);
    // RN-PRE-07 · Mayo está en aprobación: el adelanto se imputa a junio.
    expect($adv->json('data.period_code'))->toBe('2026-06')->and($adv->json('data.moved_to_next_period'))->toBeTrue();
    $id = $adv->json('data.id');
    $this->assertMatchesOpenApi(lnxCall($this->admin, 'POST', "/salary-advances/{$id}/approve")->assertOk(), 'post', '/salary-advances/{id}/approve', 200);
    $paid = lnxCall($this->payroll, 'POST', "/salary-advances/{$id}/pay", ['payment_reference' => 'TRF-9'])->assertOk();
    $this->assertMatchesOpenApi($paid, 'post', '/salary-advances/{id}/pay', 200);
    expect($paid->json('data.status'))->toBe('paid');
    $invalid = lnxCall($this->admin, 'POST', "/salary-advances/{$id}/approve")->assertStatus(409);
    $this->assertMatchesOpenApi($invalid, 'post', '/salary-advances/{id}/approve', 409);

    $balance = lnxCall($this->payroll, 'GET', "/employments/{$this->a}/advance-balance")->assertOk();
    $this->assertMatchesOpenApi($balance, 'get', '/employments/{employment_id}/advance-balance', 200);
    expect($balance->json('data.advances_pending.amount'))->toBe('300.00')->and($balance->json('data.total.amount'))->toBe('300.00');
    $this->assertMatchesOpenApi(lnxCall($this->payroll, 'GET', "/salary-advances/{$id}")->assertOk(), 'get', '/salary-advances/{id}', 200);
    $this->assertMatchesOpenApi(lnxCall($this->payroll, 'GET', '/salary-advances')->assertOk(), 'get', '/salary-advances', 200);

    $this->assertMatchesOpenApi(lnxCall($this->payroll, 'POST', '/salary-advances', ['employment_id' => $this->a, 'amount' => 'x'])->assertStatus(422), 'post', '/salary-advances', 422);
    lnxCall($this->employee, 'POST', "/salary-advances/{$id}/pay", ['payment_reference' => 'x'])->assertForbidden();
    lnxCall($this->other, 'GET', "/salary-advances/{$id}")->assertNotFound();
    lnxCall($this->other, 'GET', "/employments/{$this->a}/advance-balance")->assertNotFound();
    IdentityFixtures::disableModule(LNX_TENANT, 'advances');
    expect(lnxCall($this->payroll, 'GET', '/salary-advances')->assertForbidden()->json('error.code'))->toBe('module_not_enabled');
});

test('PRE-3 · la cuota y el adelanto se descuentan solos; lo que supera el tope se reprograma y se informa', function (): void {
    $loan = lnxLoan($this, '1200.00', 2, '2026-05-31');
    // Tope fijado por la organización para la prueba (el legal está por validar).
    TenancyScope::runAs(LNX_TENANT, fn () => PayrollFixtures::parameter('planilla_descuento_tope_pct', '20'));
    $adv = (string) lnxCall($this->payroll, 'POST', '/salary-advances', ['employment_id' => $this->a, 'amount' => '200.00', 'period_code' => '2026-05'])->assertCreated()->json('data.id');
    lnxCall($this->admin, 'POST', "/salary-advances/{$adv}/approve")->assertOk();
    lnxCall($this->payroll, 'POST', "/salary-advances/{$adv}/pay", ['payment_reference' => 'TRF-1'])->assertOk();

    $may = lnxPeriod($this, 5);
    lnxCalculate($this, $may);
    // Neto 2000 · tope 20 % = 400: adelanto 200 completo y de la cuota (600) solo 200; 400 pasan a una cuota nueva.
    $ded = lnxCall($this->payroll, 'GET', "/payroll-periods/{$may}/loan-deductions")->assertOk();
    $this->assertMatchesOpenApi($ded, 'get', '/payroll-periods/{id}/loan-deductions', 200);
    expect($ded->json('data.advances.0.amount.amount'))->toBe('200.00')
        ->and($ded->json('data.installments.0.amount.amount'))->toBe('200.00')
        ->and($ded->json('data.rescheduled.0.amount.amount'))->toBe('400.00')
        ->and($ded->json('data.rescheduled.0.due_on'))->toBe('2026-07-31');
    $lines = TenancyScope::runAs(LNX_TENANT, fn () => DB::table('payroll_run_lines AS l')->join('payroll_concepts AS c', 'c.id', '=', 'l.payroll_concept_id')
        ->join('payroll_runs AS r', 'r.id', '=', 'l.payroll_run_id')->where('r.payroll_period_id', $may)->pluck('l.amount', 'c.code')->all());
    expect((string) $lines['dscto_prestamo'])->toBe('200.00')->and((string) $lines['dscto_adelanto'])->toBe('200.00');
    expect(TenancyScope::runAs(LNX_TENANT, fn () => OutboxEvent::query()->where('event_type', DomainEventTypes::LOAN_INSTALLMENT_RESCHEDULED)->count()))->toBe(1);

    // Recalcular no vuelve a programar lo programado.
    lnxCalculate($this, $may);
    expect(TenancyScope::runAs(LNX_TENANT, fn () => DB::table('payroll_incidents')->where('payroll_period_id', $may)->whereIn('source', ['loan', 'advance'])->count()))->toBe(2);

    // Al cerrar: cuota descontada, saldo y estado del préstamo, adelanto descontado.
    lnxCall($this->payroll, 'POST', "/payroll-periods/{$may}/submit", ['confirm_anomalies' => true])->assertOk();
    lnxCall($this->admin, 'POST', "/payroll-periods/{$may}/approve")->assertOk();
    lnxCall($this->payroll, 'POST', "/payroll-periods/{$may}/close")->assertOk();
    TenancyScope::runAs(LNX_TENANT, function (): void {
        foreach (OutboxEvent::query()->where('event_type', DomainEventTypes::PAYROLL_CLOSED)->get() as $e) {
            app(SettleLoanDeductions::class)->handle($e);
            app(SettleLoanDeductions::class)->handle($e);
        }
    });
    $after = lnxCall($this->payroll, 'GET', "/loans/{$loan}")->assertOk();
    expect($after->json('data.status'))->toBe('active')->and($after->json('data.balance.amount'))->toBe('1000.00')
        ->and($after->json('data.schedule.0.status'))->toBe('deducted')->and($after->json('data.schedule'))->toHaveCount(3)
        ->and(lnxCall($this->payroll, 'GET', "/salary-advances/{$adv}")->json('data.status'))->toBe('deducted');
    lnxCall($this->other, 'GET', "/payroll-periods/{$may}/loan-deductions")->assertNotFound();
    // El empleado ve solo lo propio: el periodo de la empresa no está en su alcance.
    lnxCall($this->employee, 'GET', "/payroll-periods/{$may}/loan-deductions")->assertNotFound();
    lnxCall(IdentityFixtures::userWithPermissions(LNX_TENANT, ['payroll.salary_advances.view']), 'GET', "/payroll-periods/{$may}/loan-deductions")->assertForbidden();
});

/** Usuario del portal enlazado a la persona de la relación $employment (rol empleado). */
function lnxOwner(string $employment): User
{
    return TenancyScope::runAs(LNX_TENANT, function () use ($employment): User {
        $u = User::factory()->create(['person_id' => DB::table('employments')->where('id', $employment)->value('person_id')]);
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', 'empleado')->value('id')]);

        return $u;
    });
}

test('PRE-4 · el adelanto de sueldo se calcula con los días devengados y el tope; dentro de la política se aprueba solo y se descuenta en la boleta', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-05-15 10:00:00', 'America/Lima'));
    $me = lnxOwner($this->a);
    // ASI-8 · Tres faltas injustificadas calculadas por la asistencia no se adelantan.
    TenancyScope::runAs(LNX_TENANT, function (): void {
        foreach (['2026-05-04', '2026-05-05', '2026-05-06'] as $d) {
            DB::table('attendance_days')->insert(['tenant_id' => LNX_TENANT, 'employment_id' => $this->a, 'work_date' => $d, 'status' => 'absent']);
        }
    });
    $avail = lnxCall($me, 'GET', '/me/salary-advances/available')->assertOk();
    $this->assertMatchesOpenApi($avail, 'get', '/me/salary-advances/available', 200);
    expect($avail->json('data.employment_id'))->toBe($this->a)
        ->and($avail->json('data.elapsed_days'))->toBe(15)->and($avail->json('data.earned_days'))->toBe(12)
        ->and($avail->json('data.unjustified_absences'))->toBe(3)->and($avail->json('data.requests_limit'))->toBe(2)
        ->and($avail->json('data.auto_approval'))->toBeTrue();
    $cap = BigDecimal::of((string) $avail->json('data.earned_to_date.amount'))->multipliedBy(50)->dividedBy(100, 2, RoundingMode::DOWN);
    expect($cap->isGreaterThan(200))->toBeTrue()->and($avail->json('data.available.amount'))->toBe((string) $cap);

    // Dentro del tope: aprobado por la política, sin revisión manual (ME-22 · Sistema).
    $first = lnxCall($me, 'POST', '/me/salary-advances', ['amount' => '100.00', 'channel' => 'bank'])->assertCreated();
    $this->assertMatchesOpenApi($first, 'post', '/me/salary-advances', 201);
    expect($first->json('data.status'))->toBe('approved')->and($first->json('data.approved_by_policy'))->toBeTrue()
        ->and($first->json('data.kind'))->toBe('earned_wage')->and($first->json('data.period_code'))->toBe('2026-05');
    // Lo ya otorgado baja lo disponible; por encima del tope, 422.
    expect(lnxCall($me, 'GET', '/me/salary-advances/available')->json('data.available.amount'))->toBe((string) $cap->minus('100.00'));
    $over = lnxCall($me, 'POST', '/me/salary-advances', ['amount' => (string) $cap, 'channel' => 'bank'])->assertStatus(422);
    $this->assertMatchesOpenApi($over, 'post', '/me/salary-advances', 422);
    expect($over->json('error.code'))->toBe('exceeds_available');
    lnxCall($me, 'POST', '/me/salary-advances', ['amount' => '50.00', 'channel' => 'bank'])->assertCreated();
    // Frecuencia de la política (2 por periodo): el tercero no se registra.
    expect(lnxCall($me, 'POST', '/me/salary-advances', ['amount' => '10.00', 'channel' => 'bank'])->assertStatus(422)->json('error.code'))->toBe('advance_frequency_exceeded')
        ->and(lnxCall($me, 'GET', '/me/salary-advances/available')->json('data.available.amount'))->toBe('0.00');
    $mine = lnxCall($me, 'GET', '/me/salary-advances')->assertOk();
    $this->assertMatchesOpenApi($mine, 'get', '/me/salary-advances', 200);
    expect($mine->json('data'))->toHaveCount(2);

    // Una política de la empresa que exige aprobación deja la solicitud pendiente.
    TenancyScope::runAs(LNX_TENANT, fn () => DB::table('advance_policies')->insert(['tenant_id' => LNX_TENANT, 'name' => 'Con revisión', 'legal_entity_id' => $this->entity,
        'max_percentage_of_earned' => 80, 'max_requests_per_period' => 5, 'requires_approval' => true, 'valid_from' => '2026-01-01']));
    $manual = lnxCall($me, 'POST', '/me/salary-advances', ['amount' => '20.00', 'channel' => 'bank'])->assertCreated();
    expect($manual->json('data.status'))->toBe('requested')->and($manual->json('data.approved_by_policy'))->toBeFalse();

    // El descuento aparece en la boleta del periodo (RN-PRE-02).
    $adv = $first->json('data.id');
    lnxCall($this->payroll, 'POST', "/salary-advances/{$adv}/pay", ['payment_reference' => 'TRF-55'])->assertOk();
    $may = lnxPeriod($this, 5);
    TenancyScope::runAs(LNX_TENANT, fn () => DB::table('payroll_group_members')->insert(['tenant_id' => LNX_TENANT, 'employment_id' => $this->a,
        'payroll_group_id' => DB::table('payroll_periods')->where('id', $may)->value('payroll_group_id'), 'valid_from' => '2025-01-01']));
    lnxCalculate($this, $may);
    lnxCall($this->payroll, 'POST', "/payroll-periods/{$may}/submit", ['confirm_anomalies' => true])->assertOk();
    lnxCall($this->admin, 'POST', "/payroll-periods/{$may}/approve")->assertOk();
    lnxCall($this->payroll, 'POST', "/payroll-periods/{$may}/close")->assertOk();
    lnxCall($this->payroll, 'POST', "/payroll-periods/{$may}/payslips")->assertOk();
    $slip = TenancyScope::runAs(LNX_TENANT, fn () => (string) DB::table('payslips')->where('payroll_period_id', $may)->where('employment_id', $this->a)->value('id'));
    $slipJson = json_encode(lnxCall($this->payroll, 'GET', "/payslips/{$slip}")->assertOk()->json('data'));
    expect($slipJson)->toContain('dscto_adelanto')->toContain('100.00');

    // Permisos, aislamiento y módulo.
    lnxCall(IdentityFixtures::userWithPermissions(LNX_TENANT, ['payroll.salary_advances.view']), 'POST', '/me/salary-advances', ['amount' => '1.00'])->assertForbidden();
    lnxCall($this->other, 'GET', '/me/salary-advances/available')->assertNotFound();
    lnxCall($me, 'GET', '/me/salary-advances/available?employment_id='.Str::uuid())->assertNotFound();
    lnxCall($me, 'POST', '/me/salary-advances', ['amount' => 'x', 'channel' => 'bank'])->assertStatus(422);
    IdentityFixtures::disableModule(LNX_TENANT, 'advances');
    expect(lnxCall($me, 'GET', '/me/salary-advances/available')->assertForbidden()->json('error.code'))->toBe('module_not_enabled');
});

test('PRE-5 · el adelanto por billetera sale por el adaptador con idempotencia; el rechazo lo revierte y el pendiente se concilia', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-05-15 10:00:00', 'America/Lima'));
    $fake = new FakeWalletPayoutAdapter;
    app(IntegrationManager::class)->setWalletAdapter($fake);
    $approved = function (string $amount): string {
        $id = (string) lnxCall($this->payroll, 'POST', '/salary-advances', ['employment_id' => $this->a, 'amount' => $amount, 'period_code' => '2026-05', 'channel' => 'wallet'])->assertCreated()->json('data.id');
        lnxCall($this->admin, 'POST', "/salary-advances/{$id}/approve")->assertOk();

        return $id;
    };
    $process = function (): void {
        TenancyScope::runAs(LNX_TENANT, function (): void {
            foreach (OutboxEvent::query()->where('event_type', DomainEventTypes::ADVANCE_PAYOUT_REQUESTED)->get() as $e) {
                app(PayAdvanceByWallet::class)->handle($e);
            }
        });
    };

    // Sin billetera registrada no se puede ordenar el pago.
    $a1 = $approved('150.00');
    expect(lnxCall($this->payroll, 'POST', "/salary-advances/{$a1}/pay")->assertStatus(422)->json('error.code'))->toBe('no_wallet_account');
    TenancyScope::runAs(LNX_TENANT, fn () => DB::table('person_bank_accounts')->insert(['tenant_id' => LNX_TENANT, 'person_id' => DB::table('employments')->where('id', $this->a)->value('person_id'),
        'employment_id' => $this->a, 'purpose' => 'other', 'bank_code' => 'YAPE', 'account_type' => 'wallet',
        'account_number_enc' => FieldCipher::encrypt('987654321'), 'currency' => 'PEN', 'status' => 'active', 'valid_from' => '2026-01-01']));

    // Ordenar el pago no lo marca pagado: queda pendiente con su medio y sale por outbox.
    $ordered = lnxCall($this->payroll, 'POST', "/salary-advances/{$a1}/pay")->assertOk();
    $this->assertMatchesOpenApi($ordered, 'post', '/salary-advances/{id}/pay', 200);
    expect($ordered->json('data.status'))->toBe('approved')->and($ordered->json('data.payout.status'))->toBe('pending')
        ->and($ordered->json('data.payout.provider'))->toBe('fake_wallet')->and($ordered->json('data.payout.account'))->toBe('•••••4321');
    expect(lnxCall($this->payroll, 'POST', "/salary-advances/{$a1}/pay")->assertStatus(409)->json('error.code'))->toBe('invalid_transition');
    // Entregar dos veces el mismo evento paga una sola vez (idempotencia).
    $process();
    $process();
    $paid = lnxCall($this->payroll, 'GET', "/salary-advances/{$a1}")->assertOk();
    expect($fake->payments)->toBe(1)->and($paid->json('data.status'))->toBe('paid')->and($paid->json('data.payout.status'))->toBe('confirmed')
        ->and($paid->json('data.payment_reference'))->toStartWith('fake_wallet_')->and($paid->json('data.channel'))->toBe('wallet');

    // Rechazo de la billetera: el adelanto se revierte (cancelado, sin descuento) y se informa.
    $a2 = $approved('80.00');
    lnxCall($this->payroll, 'POST', "/salary-advances/{$a2}/pay")->assertOk();
    $fake->next = 'rejected';
    $process();
    $rejected = lnxCall($this->payroll, 'GET', "/salary-advances/{$a2}")->assertOk();
    expect($rejected->json('data.status'))->toBe('cancelled')->and($rejected->json('data.payout.status'))->toBe('rejected')
        ->and($rejected->json('data.payout.failure_reason'))->toBe('account_not_found')
        ->and(TenancyScope::runAs(LNX_TENANT, fn () => OutboxEvent::query()->where('event_type', DomainEventTypes::ADVANCE_PAYOUT_REJECTED)->count()))->toBe(1)
        ->and(lnxCall($this->payroll, 'GET', "/employments/{$this->a}/advance-balance")->json('data.advances_pending.amount'))->toBe('150.00');

    // Pendiente del proveedor: se concilia después.
    $a3 = $approved('40.00');
    lnxCall($this->payroll, 'POST', "/salary-advances/{$a3}/pay")->assertOk();
    $fake->next = 'pending';
    $process();
    $pending = lnxCall($this->payroll, 'GET', "/salary-advances/{$a3}")->assertOk();
    expect($pending->json('data.status'))->toBe('approved')->and($pending->json('data.payout.status'))->toBe('pending');
    $fake->settle((string) $pending->json('data.payout.external_id'), 'confirmed');
    TenancyScope::clear();
    $this->artisan('advances:reconcile-wallet-payouts')->assertSuccessful();
    expect(lnxCall($this->payroll, 'GET', "/salary-advances/{$a3}")->json('data.status'))->toBe('paid')->and($fake->payments)->toBe(3);

    // Un adelanto por transferencia sigue pidiendo la referencia; permisos y aislamiento.
    $bank = (string) lnxCall($this->payroll, 'POST', '/salary-advances', ['employment_id' => $this->a, 'amount' => '10.00', 'period_code' => '2026-05'])->assertCreated()->json('data.id');
    lnxCall($this->admin, 'POST', "/salary-advances/{$bank}/approve")->assertOk();
    lnxCall($this->payroll, 'POST', "/salary-advances/{$bank}/pay")->assertStatus(422);
    lnxCall($this->employee, 'POST', "/salary-advances/{$a1}/pay")->assertForbidden();
    lnxCall($this->other, 'POST', "/salary-advances/{$a1}/pay")->assertNotFound();
});
