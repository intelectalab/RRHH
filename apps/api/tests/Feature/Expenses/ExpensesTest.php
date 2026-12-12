<?php

/**
 * GAS-1 a GAS-6 · Gastos con comprobante, políticas con tope, aprobación jefe → finanzas, viáticos con anticipo,
 * rendición con saldo y plazo, reembolso por lote de pagos y asiento contable.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. Juan (Operario) reporta a Marta (jefa). Finanzas es el rol de planilla.
 * La política vigente (en soles) pone tope de 50 por taxi y de 60 diarios de alimentación y 150 diarios de hospedaje.
 */

use App\Modules\Expenses\Application\TravelAdvances;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Security\FieldCipher;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const GAS_TENANT = 'aaaaaaaa-6a50-4000-8000-00000000000a';
const GAS_OTHER = 'bbbbbbbb-6a50-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(GAS_TENANT, 'gas-org');
    F::tenant(GAS_OTHER, 'gas-otra');
    $this->org = F::organization(GAS_TENANT);
    $this->admin = F::user(GAS_TENANT, 'admin_empresa');
    $this->finance = F::user(GAS_TENANT, 'payroll');
    $this->boss = F::user(GAS_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(GAS_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(GAS_OTHER, 'admin_empresa');
    $this->emp = $this->org['employment'];

    TenancyScope::runAs(GAS_TENANT, function (): void {
        $this->account = (string) DB::table('accounting_accounts')->insertGetId(['tenant_id' => GAS_TENANT, 'code' => '6311', 'name' => 'Movilidad', 'kind' => 'expense']);
        DB::table('exchange_rates')->insert(['tenant_id' => GAS_TENANT, 'from_currency' => 'USD', 'to_currency' => 'PEN', 'rate_date' => '2026-12-01', 'rate' => '3.75000000']);
    });
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function gas($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

function gasReceipt($user, string $report, string $item): TestResponse
{
    TenancyScope::clear();
    app('auth')->forgetGuards();
    app(PermissionResolver::class)->forget();
    app(ModuleGate::class)->forget();
    test()->flushHeaders();

    return test()->actingAs($user, 'ayni')->withHeaders(['X-Tenant-Id' => (string) $user->tenant_id, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->post('/api/v1/expense-reports/'.$report.'/items/'.$item.'/receipt', ['file' => UploadedFile::fake()->image('boleta.jpg')]);
}

/** Categorías (taxi con cuenta contable, alimentación y hospedaje como viático) y la política con topes. */
function gasSetup(object $t): array
{
    $taxi = gas($t->admin, 'POST', '/expense-categories', ['code' => 'mov', 'name' => 'Taxi', 'requires_receipt' => true, 'accounting_account_id' => $t->account]);
    $food = gas($t->admin, 'POST', '/expense-categories', ['code' => 'ALI', 'name' => 'Alimentación', 'requires_receipt' => false, 'is_per_diem' => true]);
    $hotel = gas($t->admin, 'POST', '/expense-categories', ['code' => 'HOS', 'name' => 'Hospedaje', 'requires_receipt' => true, 'is_per_diem' => true]);
    $policy = gas($t->admin, 'POST', '/expense-policies', ['name' => 'Política 2026', 'currency' => 'PEN', 'valid_from' => '2026-01-01', 'excess_handling' => 'justify',
        'submission_deadline_days' => 30, 'limits' => [
            ['expense_category_id' => $taxi->json('data.id'), 'limit_period' => 'per_item', 'limit_amount' => ['amount' => '50.00', 'currency' => 'PEN']],
            ['expense_category_id' => $food->json('data.id'), 'limit_period' => 'per_day', 'limit_amount' => ['amount' => '60.00', 'currency' => 'PEN']],
            ['expense_category_id' => $hotel->json('data.id'), 'limit_period' => 'per_day', 'limit_amount' => ['amount' => '150.00', 'currency' => 'PEN']],
        ]]);

    return ['taxi' => (string) $taxi->json('data.id'), 'food' => (string) $food->json('data.id'), 'hotel' => (string) $hotel->json('data.id'), 'policy' => $policy];
}

/** Informe de Juan con un taxi sobre el tope (80) y un almuerzo en dólares (10 USD = 37.50). */
function gasReport(object $t, array $c, string $number = '000123'): array
{
    $r = gas($t->employee, 'POST', '/expense-reports', ['title' => 'Visita a cliente']);
    $id = (string) $r->json('data.id');
    $taxi = gas($t->employee, 'POST', '/expense-reports/'.$id.'/items', ['expense_category_id' => $c['taxi'], 'expense_date' => '2026-12-09',
        'amount' => ['amount' => '80.00', 'currency' => 'PEN'], 'merchant' => 'Taxi Seguro', 'merchant_tax_id' => '20100000001', 'receipt_kind' => 'receipt',
        'receipt_series' => 'b001', 'receipt_number' => $number]);
    gas($t->employee, 'POST', '/expense-reports/'.$id.'/items', ['expense_category_id' => $c['food'], 'expense_date' => '2026-12-09',
        'amount' => ['amount' => '10.00', 'currency' => 'USD'], 'merchant' => 'Café']);

    return ['id' => $id, 'created' => $r, 'item' => (string) $taxi->json('data.items.0.id'), 'withItem' => $taxi];
}

test('GAS-2 · categorías y políticas con tope: permisos, validación, archivo y módulo apagado', function (): void {
    $c = gasSetup($this);
    $this->assertMatchesOpenApi($c['policy'], 'post', '/expense-policies', 201);
    expect($c['policy']->json('data.limits'))->toHaveCount(3)->and($c['policy']->json('data.excess_handling'))->toBe('justify');

    $list = gas($this->employee, 'GET', '/expense-categories');
    $this->assertMatchesOpenApi($list, 'get', '/expense-categories', 200);
    expect(collect($list->json('data'))->pluck('code')->all())->toContain('MOV');

    $dup = gas($this->admin, 'POST', '/expense-categories', ['code' => 'MOV', 'name' => 'Otro taxi']);
    $this->assertMatchesOpenApi($dup, 'post', '/expense-categories', 409);
    $forbidden = gas($this->employee, 'POST', '/expense-categories', ['code' => 'X', 'name' => 'X']);
    $this->assertMatchesOpenApi($forbidden, 'post', '/expense-categories', 403);
    $invalid = gas($this->admin, 'POST', '/expense-policies', ['name' => 'Mala', 'currency' => 'soles', 'valid_from' => '2026-01-01']);
    $this->assertMatchesOpenApi($invalid, 'post', '/expense-policies', 422);

    $archived = gas($this->admin, 'POST', '/expense-categories/'.$c['hotel'].'/archive');
    $this->assertMatchesOpenApi($archived, 'post', '/expense-categories/{id}/archive', 200);
    $again = gas($this->admin, 'POST', '/expense-categories/'.$c['hotel'].'/archive');
    $this->assertMatchesOpenApi($again, 'post', '/expense-categories/{id}/archive', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');
    $restored = gas($this->admin, 'POST', '/expense-categories/'.$c['hotel'].'/restore');
    expect($restored->json('data.status'))->toBe('active');

    $pid = (string) $c['policy']->json('data.id');
    $upd = gas($this->admin, 'PATCH', '/expense-policies/'.$pid, ['excess_handling' => 'cap', 'status' => 'archived']);
    $this->assertMatchesOpenApi($upd, 'patch', '/expense-policies/{id}', 200);
    expect($upd->json('data.excess_handling'))->toBe('cap')->and($upd->json('data.status'))->toBe('active');
    $arch = gas($this->admin, 'POST', '/expense-policies/'.$pid.'/archive', ['reason' => 'Nueva política']);
    $this->assertMatchesOpenApi($arch, 'post', '/expense-policies/{id}/archive', 200);
    $twice = gas($this->admin, 'POST', '/expense-policies/'.$pid.'/archive');
    $this->assertMatchesOpenApi($twice, 'post', '/expense-policies/{id}/archive', 409);

    $foreign = gas($this->outsider, 'GET', '/expense-policies/'.$pid);
    $this->assertMatchesOpenApi($foreign, 'get', '/expense-policies/{id}', 404);
    expect(gas($this->outsider, 'GET', '/expense-categories/'.$c['taxi'])->status())->toBe(404);

    TenancyScope::runAs(GAS_TENANT, fn () => IdentityFixtures::disableModule(GAS_TENANT, 'expenses'));
    $off = gas($this->admin, 'GET', '/expense-policies');
    expect($off->status())->toBe(403)->and($off->json('error.code'))->toBe('module_not_enabled');
});

test('GAS-1 · GAS-2 · GAS-3 · registro con comprobante, tope y conversión; jefe y finanzas aprueban; duplicado y autoaprobación', function (): void {
    $c = gasSetup($this);
    $r = gasReport($this, $c);
    $this->assertMatchesOpenApi($r['created'], 'post', '/expense-reports', 201);
    $this->assertMatchesOpenApi($r['withItem'], 'post', '/expense-reports/{id}/items', 201);
    $show = gas($this->employee, 'GET', '/expense-reports/'.$r['id']);
    $this->assertMatchesOpenApi($show, 'get', '/expense-reports/{id}', 200);
    // RN-GAS-02 · 80 sobre un tope de 50: exceso de 30 por justificar. RN-GAS-08 · 10 USD × 3.75 = 37.50.
    expect($show->json('data.items.0.excess.amount'))->toBe('30.00')->and($show->json('data.items.0.policy_violation'))->toBe('over_limit')
        ->and($show->json('data.items.1.converted.amount'))->toBe('37.50')->and($show->json('data.total.amount'))->toBe('117.50')
        ->and($show->json('data.alerts.missing_receipts'))->toBe(1);

    // RN-GAS-01 · Sin comprobante ni justificación no se envía.
    $blocked = gas($this->employee, 'POST', '/expense-reports/'.$r['id'].'/submit');
    $this->assertMatchesOpenApi($blocked, 'post', '/expense-reports/{id}/submit', 422);
    expect(collect($blocked->json('error.details'))->pluck('rule')->all())->toContain('receipt_required', 'justification_required');

    $receipt = gasReceipt($this->employee, $r['id'], $r['item']);
    expect($receipt->status())->toBe(200)->and($receipt->json('data.items.0.has_receipt'))->toBeTrue();
    $fix = gas($this->employee, 'PATCH', '/expense-reports/'.$r['id'].'/items/'.$r['item'], ['justification' => 'Lluvia, sin otro transporte']);
    $this->assertMatchesOpenApi($fix, 'patch', '/expense-reports/{id}/items/{item_id}', 200);
    $sent = gas($this->employee, 'POST', '/expense-reports/'.$r['id'].'/submit');
    $this->assertMatchesOpenApi($sent, 'post', '/expense-reports/{id}/submit', 200);
    expect($sent->json('data.status'))->toBe('submitted');

    // RN-GAS-10 · Enviado no se modifica; el estado no cambia por PATCH (regla 3).
    $locked = gas($this->employee, 'POST', '/expense-reports/'.$r['id'].'/items', ['expense_category_id' => $c['taxi'], 'expense_date' => '2026-12-10', 'amount' => ['amount' => '5', 'currency' => 'PEN']]);
    $this->assertMatchesOpenApi($locked, 'post', '/expense-reports/{id}/items', 409);
    expect(gas($this->employee, 'PATCH', '/expense-reports/'.$r['id'], ['status' => 'paid'])->status())->toBe(409);

    // GAS-3 · El colaborador no aprueba; el jefe sí, y solo una vez.
    expect(gas($this->employee, 'POST', '/expense-reports/'.$r['id'].'/approve')->status())->toBe(403);
    $queue = gas($this->boss, 'GET', '/expense-reports?queue=manager');
    expect(collect($queue->json('data'))->pluck('id')->all())->toBe([$r['id']]);
    $approved = gas($this->boss, 'POST', '/expense-reports/'.$r['id'].'/approve', ['comment' => 'Ok']);
    $this->assertMatchesOpenApi($approved, 'post', '/expense-reports/{id}/approve', 200);
    $again = gas($this->boss, 'POST', '/expense-reports/'.$r['id'].'/approve');
    $this->assertMatchesOpenApi($again, 'post', '/expense-reports/{id}/approve', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');
    expect(gas($this->boss, 'POST', '/expense-reports/'.$r['id'].'/finance-approve')->status())->toBe(403);

    // Finanzas ve lo aprobado por el jefe con sus alertas y lo aprueba por tesorería.
    $fq = gas($this->finance, 'GET', '/expense-reports?queue=finance');
    expect($fq->json('data.0.alerts.over_limit'))->toBe(1);
    $fin = gas($this->finance, 'POST', '/expense-reports/'.$r['id'].'/finance-approve', ['payment_channel' => 'treasury']);
    $this->assertMatchesOpenApi($fin, 'post', '/expense-reports/{id}/finance-approve', 200);
    expect($fin->json('data.status'))->toBe('finance_approved')->and($fin->json('data.reimbursable.amount'))->toBe('117.50');
    TenancyScope::runAs(GAS_TENANT, function () use ($r): void {
        expect(OutboxEvent::query()->where('event_type', DomainEventTypes::EXPENSE_APPROVED)->where('aggregate_id', $r['id'])->exists())->toBeTrue()
            ->and(DB::table('audit_events')->where('entity_type', 'expense_report')->where('entity_id', $r['id'])->where('action', 'expense_report.finance_approved')->exists())->toBeTrue();
    });

    // RN-GAS-03 · Mismo emisor, serie y número: posible duplicado que finanzas resuelve.
    $dup = gasReport($this, $c, '000123');
    expect(gas($this->employee, 'GET', '/expense-reports/'.$dup['id'])->json('data.items.0.possible_duplicate'))->toBeTrue();
    gasReceipt($this->employee, $dup['id'], $dup['item']);
    gas($this->employee, 'PATCH', '/expense-reports/'.$dup['id'].'/items/'.$dup['item'], ['justification' => 'Ida y vuelta']);
    gas($this->employee, 'POST', '/expense-reports/'.$dup['id'].'/submit');
    $obs = gas($this->boss, 'POST', '/expense-reports/'.$dup['id'].'/observe', ['reason' => 'Revisa el comprobante']);
    $this->assertMatchesOpenApi($obs, 'post', '/expense-reports/{id}/observe', 200);
    expect($obs->json('data.status'))->toBe('observed');
    gas($this->employee, 'POST', '/expense-reports/'.$dup['id'].'/submit');
    gas($this->boss, 'POST', '/expense-reports/'.$dup['id'].'/approve');
    $held = gas($this->finance, 'POST', '/expense-reports/'.$dup['id'].'/finance-approve');
    expect($held->status())->toBe(409)->and($held->json('error.code'))->toBe('duplicates_unresolved');
    $rej = gas($this->finance, 'POST', '/expense-reports/'.$dup['id'].'/reject', ['reason' => 'Comprobante ya rendido']);
    $this->assertMatchesOpenApi($rej, 'post', '/expense-reports/{id}/reject', 200);

    // RN-GAS-07 · La jefa no aprueba su propio informe.
    $own = gas($this->boss, 'POST', '/expense-reports', ['title' => 'Almuerzo de equipo']);
    gas($this->boss, 'POST', '/expense-reports/'.$own->json('data.id').'/items', ['expense_category_id' => $c['food'], 'expense_date' => '2026-12-10', 'amount' => ['amount' => '40', 'currency' => 'PEN']]);
    gas($this->boss, 'POST', '/expense-reports/'.$own->json('data.id').'/submit');
    $self = gas($this->boss, 'POST', '/expense-reports/'.$own->json('data.id').'/approve');
    expect($self->status())->toBe(409)->and($self->json('error.code'))->toBe('self_approval');

    // Aislamiento: otra organización no ve el informe ni su comprobante.
    $foreign = gas($this->outsider, 'GET', '/expense-reports/'.$r['id']);
    $this->assertMatchesOpenApi($foreign, 'get', '/expense-reports/{id}', 404);
    expect(gas($this->outsider, 'GET', '/expense-reports/'.$r['id'].'/items/'.$r['item'].'/receipt')->status())->toBe(404);
});

test('GAS-6 · lote de reembolso por banco, pago al confirmar y asiento por centro de costo', function (): void {
    $c = gasSetup($this);
    $r = gasReport($this, $c);
    gasReceipt($this->employee, $r['id'], $r['item']);
    gas($this->employee, 'PATCH', '/expense-reports/'.$r['id'].'/items/'.$r['item'], ['justification' => 'Lluvia']);
    gas($this->employee, 'POST', '/expense-reports/'.$r['id'].'/submit');
    gas($this->boss, 'POST', '/expense-reports/'.$r['id'].'/approve');
    gas($this->finance, 'POST', '/expense-reports/'.$r['id'].'/finance-approve', ['payment_channel' => 'treasury']);
    TenancyScope::runAs(GAS_TENANT, function (): void {
        DB::table('person_bank_accounts')->insert(['tenant_id' => GAS_TENANT, 'person_id' => $this->org['person'], 'employment_id' => $this->emp, 'purpose' => 'salary',
            'bank_code' => 'BCP', 'account_type' => 'savings', 'account_number_enc' => FieldCipher::encrypt('19100000000001'), 'currency' => 'PEN', 'status' => 'active', 'valid_from' => '2024-01-01']);
    });
    TenancyScope::runAs(GAS_TENANT, fn () => app(ParameterResolver::class)->set('gastos.cuenta_por_pagar_personal', '4699', 'organization', null, '2026-01-01', 'Plan contable'));

    expect(gas($this->employee, 'POST', '/expense-payment-batches', ['legal_entity_id' => $this->org['entity']])->status())->toBe(403);
    $batches = gas($this->finance, 'POST', '/expense-payment-batches', ['legal_entity_id' => $this->org['entity'], 'payment_date' => '2026-12-15']);
    $this->assertMatchesOpenApi($batches, 'post', '/expense-payment-batches', 201);
    $batch = (string) $batches->json('data.batches.0.id');
    expect($batches->json('data.batches'))->toHaveCount(1)->and($batches->json('data.batches.0.total.amount'))->toBe('117.50');
    $none = gas($this->finance, 'POST', '/expense-payment-batches', ['legal_entity_id' => $this->org['entity']]);
    $this->assertMatchesOpenApi($none, 'post', '/expense-payment-batches', 409);

    $gen = gas($this->finance, 'POST', '/expense-payment-batches/'.$batch.'/generate');
    $this->assertMatchesOpenApi($gen, 'post', '/expense-payment-batches/{id}/generate', 200);
    $conf = gas($this->finance, 'POST', '/expense-payment-batches/'.$batch.'/confirm', ['external_reference' => 'OP-778']);
    $this->assertMatchesOpenApi($conf, 'post', '/expense-payment-batches/{id}/confirm', 200);
    $paid = gas($this->employee, 'GET', '/expense-reports/'.$r['id']);
    expect($paid->json('data.status'))->toBe('paid')->and($paid->json('data.paid_on'))->toBe('2026-12-15');
    expect(gas($this->outsider, 'GET', '/expense-payment-batches/'.$batch)->status())->toBe(404);

    // Asiento: el taxi a su cuenta (6311) contra la cuenta por pagar al personal; la alimentación no tiene cuenta (regla faltante).
    $entry = gas($this->admin, 'POST', '/expense-accounting-entries', ['legal_entity_id' => $this->org['entity'], 'period_code' => '2026-12']);
    $this->assertMatchesOpenApi($entry, 'post', '/expense-accounting-entries', 201);
    expect($entry->json('data.balanced'))->toBeTrue()->and($entry->json('data.complete'))->toBeFalse();
    $lines = TenancyScope::runAs(GAS_TENANT, fn () => DB::table('journal_entry_lines')->where('journal_entry_id', $entry->json('data.id'))->orderBy('account_code')->get(['account_code', 'debit', 'credit']));
    expect($lines->pluck('account_code')->all())->toBe(['4699', '6311'])->and((string) $lines[1]->debit)->toBe('80.00');
    $again = gas($this->admin, 'POST', '/expense-accounting-entries', ['legal_entity_id' => $this->org['entity'], 'period_code' => '2026-12']);
    expect($again->status())->toBe(409)->and($again->json('error.code'))->toBe('nothing_to_account');
    $bad = gas($this->admin, 'POST', '/expense-accounting-entries', ['legal_entity_id' => $this->org['entity'], 'period_code' => 'diciembre']);
    $this->assertMatchesOpenApi($bad, 'post', '/expense-accounting-entries', 422);
});

test('GAS-4 · GAS-5 · viáticos con monto sugerido, entrega, plazo vencido, rendición con saldo y descuento autorizado', function (): void {
    $c = gasSetup($this);
    $trip = ['purpose' => 'Auditoría de sede', 'destination' => 'Arequipa', 'destination_zone' => 'sur', 'starts_on' => '2026-12-14', 'ends_on' => '2026-12-16'];
    $sim = gas($this->employee, 'POST', '/travel-advances/simulate', $trip);
    $this->assertMatchesOpenApi($sim, 'post', '/travel-advances/simulate', 200);
    // 3 días × (60 alimentación + 150 hospedaje) = 630.
    expect($sim->json('data.days'))->toBe(3)->and($sim->json('data.suggested.amount'))->toBe('630.00')->and($sim->json('data.lines'))->toHaveCount(2);

    $bad = gas($this->employee, 'POST', '/travel-advances', ['purpose' => 'x', 'destination' => 'y', 'starts_on' => '2026-12-16', 'ends_on' => '2026-12-14']);
    $this->assertMatchesOpenApi($bad, 'post', '/travel-advances', 422);
    $adv = gas($this->employee, 'POST', '/travel-advances', $trip);
    $this->assertMatchesOpenApi($adv, 'post', '/travel-advances', 201);
    $id = (string) $adv->json('data.id');
    expect($adv->json('data.amount.amount'))->toBe('630.00')->and($adv->json('data.status'))->toBe('requested');

    expect(gas($this->employee, 'POST', '/travel-advances/'.$id.'/approve')->status())->toBe(403);
    $ok = gas($this->boss, 'POST', '/travel-advances/'.$id.'/approve');
    $this->assertMatchesOpenApi($ok, 'post', '/travel-advances/{id}/approve', 200);
    $twice = gas($this->boss, 'POST', '/travel-advances/'.$id.'/approve');
    $this->assertMatchesOpenApi($twice, 'post', '/travel-advances/{id}/approve', 409);
    $paid = gas($this->finance, 'POST', '/travel-advances/'.$id.'/deliver', ['paid_on' => '2026-12-11']);
    $this->assertMatchesOpenApi($paid, 'post', '/travel-advances/{id}/deliver', 200);
    // Saldo por rendir con plazo: fin del viaje + 10 días (gastos.dias_para_rendir).
    expect($paid->json('data.status'))->toBe('paid')->and($paid->json('data.due_on'))->toBe('2026-12-26');

    // RN-GAS-05 · Terminado el viaje pasa a «por rendir»; vencido el plazo, avisa al colaborador y a su jefe y bloquea otro anticipo.
    $this->travelTo(CarbonImmutable::parse('2026-12-17 07:00:00'));
    TenancyScope::runAs(GAS_TENANT, fn () => app(TravelAdvances::class)->sweep());
    expect(gas($this->employee, 'GET', '/travel-advances/'.$id)->json('data.status'))->toBe('pending_settlement');
    $this->travelTo(CarbonImmutable::parse('2026-12-27 07:00:00'));
    TenancyScope::runAs(GAS_TENANT, fn () => app(TravelAdvances::class)->sweep());
    expect(gas($this->employee, 'GET', '/travel-advances/'.$id)->json('data.status'))->toBe('overdue');
    TenancyScope::runAs(GAS_TENANT, function (): void {
        expect(DB::table('notifications')->where('category', 'advance.overdue')->whereIn('recipient_user_id', [$this->employee->id, $this->boss->id])->count())->toBe(2);
    });
    $blocked = gas($this->employee, 'POST', '/travel-advances', ['purpose' => 'Otra', 'destination' => 'Cusco', 'starts_on' => '2027-01-10', 'ends_on' => '2027-01-11', 'amount' => ['amount' => '100', 'currency' => 'PEN']]);
    expect($blocked->status())->toBe(409)->and($blocked->json('error.code'))->toBe('overdue_advances');

    // GAS-5 · Rendición: 500 gastados de 630 → saldo por devolver de 130.
    $rep = gas($this->employee, 'POST', '/expense-reports', ['title' => 'Rendición Arequipa', 'travel_advance_id' => $id]);
    $rid = (string) $rep->json('data.id');
    foreach ([['2026-12-14', '50'], ['2026-12-15', '50']] as [$d, $a]) {
        gas($this->employee, 'POST', '/expense-reports/'.$rid.'/items', ['expense_category_id' => $c['food'], 'expense_date' => $d, 'amount' => ['amount' => $a, 'currency' => 'PEN']]);
    }
    $h = gas($this->employee, 'POST', '/expense-reports/'.$rid.'/items', ['expense_category_id' => $c['hotel'], 'expense_date' => '2026-12-14', 'amount' => ['amount' => '400', 'currency' => 'PEN'],
        'late_exception' => null]);
    $hotelItem = (string) collect($h->json('data.items'))->firstWhere('category_name', 'Hospedaje')['id'];
    gasReceipt($this->employee, $rid, $hotelItem);
    gas($this->employee, 'PATCH', '/expense-reports/'.$rid.'/items/'.$hotelItem, ['justification' => 'Dos noches en un solo comprobante']);
    expect(gas($this->employee, 'GET', '/expense-reports/'.$rid)->json('data.reimbursable.amount'))->toBe('0.00');
    gas($this->employee, 'POST', '/expense-reports/'.$rid.'/submit');
    gas($this->boss, 'POST', '/expense-reports/'.$rid.'/approve');
    gas($this->finance, 'POST', '/expense-reports/'.$rid.'/finance-approve');
    $settled = gas($this->employee, 'GET', '/travel-advances/'.$id);
    expect($settled->json('data.status'))->toBe('settled')->and($settled->json('data.balance.amount'))->toBe('130.00')
        ->and($settled->json('data.settlement_outcome'))->toBe('return_to_company')->and($settled->json('data.allowed_actions'))->toContain('authorize-deduction');

    // RN-GAS-06 · Sin autorización no se descuenta; el trabajador autoriza y finanzas cierra.
    $noAuth = gas($this->finance, 'POST', '/travel-advances/'.$id.'/close', ['resolution' => 'deducted']);
    expect($noAuth->status())->toBe(409)->and($noAuth->json('error.code'))->toBe('deduction_not_authorized');
    $auth = gas($this->employee, 'POST', '/travel-advances/'.$id.'/authorize-deduction');
    $this->assertMatchesOpenApi($auth, 'post', '/travel-advances/{id}/authorize-deduction', 200);
    $closed = gas($this->finance, 'POST', '/travel-advances/'.$id.'/close');
    $this->assertMatchesOpenApi($closed, 'post', '/travel-advances/{id}/close', 200);
    expect($closed->json('data.status'))->toBe('closed');
    $reclose = gas($this->finance, 'POST', '/travel-advances/'.$id.'/close');
    $this->assertMatchesOpenApi($reclose, 'post', '/travel-advances/{id}/close', 409);

    $list = gas($this->employee, 'GET', '/travel-advances');
    $this->assertMatchesOpenApi($list, 'get', '/travel-advances', 200);
    $foreign = gas($this->outsider, 'GET', '/travel-advances/'.$id);
    $this->assertMatchesOpenApi($foreign, 'get', '/travel-advances/{id}', 404);
    TenancyScope::runAs(GAS_TENANT, fn () => IdentityFixtures::disableModule(GAS_TENANT, 'expenses'));
    $off = gas($this->employee, 'POST', '/travel-advances/simulate', $trip);
    expect($off->status())->toBe(403)->and($off->json('error.code'))->toBe('module_not_enabled');
});
