<?php

/**
 * LOC-1 a LOC-4 · Locadores: registro del prestador separado de la planilla, contrato de servicios con vigencia y
 * renovación, recibos por honorarios únicos por serie y número con conformidad del responsable, retención de cuarta
 * categoría por parámetros con vigencia y suspensión, pago por los lotes bancarios de la planilla, reporte de cuarta
 * categoría que cuadra con lo pagado e indicios de laboralidad con explicación. Caso feliz, permisos (incluido el
 * honorario sensible), módulo apagado, 422, aislamiento, transiciones inválidas, auditoría y contrato de cada respuesta.
 */

use App\Modules\Identity\Infrastructure\Models\Role;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Payroll\Application\Declarations\DeclarationGenerators;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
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

const LOCX_TENANT = 'aaaaaaaa-0c1c-4000-8000-00000000000a';
const LOCX_OTHER = 'bbbbbbbb-0c1c-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00'));
    Storage::fake('s3');
    config(['files.disk' => 's3']);
    TenancyScope::clear();
    app(LegalParameters::class)->sync('PE');
    foreach ([LOCX_TENANT => 'locx-org', LOCX_OTHER => 'locx-otra'] as $id => $slug) {
        DB::table('tenants')->insertOrIgnore(['id' => $id, 'slug' => $slug, 'name' => 'Grupo '.$slug, 'status' => 'active', 'country_code' => 'PE', 'default_currency' => 'PEN']);
        DB::select('SELECT seed_tenant_defaults(?)', [$id]);
        TenancyScope::runAs($id, fn () => IdentityFixtures::enableAllModules());
    }
    $this->admin = locxUser(LOCX_TENANT, 'admin_empresa');
    $this->payroll = locxUser(LOCX_TENANT, 'payroll');
    $this->rrhh = locxUser(LOCX_TENANT, 'rrhh');
    $this->boss = locxUser(LOCX_TENANT, 'manager');
    $this->otherBoss = locxUser(LOCX_TENANT, 'manager');
    $this->employee = locxUser(LOCX_TENANT, 'empleado');
    $this->stranger = locxUser(LOCX_OTHER, 'admin_empresa');
    $this->entity = TenancyScope::runAs(LOCX_TENANT, function (): string {
        // Los parámetros de cuarta categoría vienen «por validar» y sin valor en el paquete: la organización los carga.
        PayrollFixtures::parameter('cuarta_retencion_tasa_pct', '8.00', '2026-01-01');
        PayrollFixtures::parameter('cuarta_monto_minimo_retencion', '1500.00', '2026-01-01');

        return PayrollFixtures::entity();
    });
});

afterEach(fn () => TenancyScope::clear());

function locxUser(string $tenant, string $role): User
{
    return TenancyScope::runAs($tenant, function () use ($role): User {
        $u = User::factory()->create();
        $u->roleAssignments()->create(['role_id' => Role::query()->where('system_role_code', $role)->value('id')]);

        return $u;
    });
}

/** @param array<string, mixed> $body */
function locxCall(User $user, string $method, string $path, array $body = []): TestResponse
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

/**
 * Prestador con contrato activo (honorario 3000, responsable el jefe).
 *
 * @param  array<string, mixed>  $engagement
 * @return array{0: string, 1: string}
 */
function locxContractor(object $t, string $ruc, array $engagement = []): array
{
    $c = locxCall($t->admin, 'POST', '/contractors', ['legal_entity_id' => $t->entity, 'tax_id' => $ruc, 'business_name' => 'Prestador '.$ruc,
        'person' => ['first_names' => 'Rosa', 'paternal_surname' => 'Quispe', 'maternal_surname' => 'Mamani'], 'bank_code' => 'BCP', 'bank_account_type' => 'savings',
        'bank_account_number' => '191-12345678-0-55'])->assertCreated()->json('data.id');
    $e = locxCall($t->admin, 'POST', "/contractors/{$c}/engagements", array_merge(['title' => 'Asesoría contable', 'starts_on' => '2026-01-01',
        'ends_on' => '2026-12-31', 'fee' => '3000.00', 'responsible_user_id' => (string) $t->boss->id], $engagement))->assertCreated()->json('data.id');
    locxCall($t->admin, 'POST', "/contractor-engagements/{$e}/activate")->assertOk();

    return [(string) $c, (string) $e];
}

/** @param array<string, mixed> $extra */
function locxInvoice(object $t, string $engagement, string $number, string $gross, array $extra = []): TestResponse
{
    return locxCall($t->payroll, 'POST', '/contractor-invoices', array_merge(['contractor_engagement_id' => $engagement, 'invoice_series' => 'E001',
        'invoice_number' => $number, 'issued_on' => '2026-11-02', 'service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'gross' => $gross], $extra));
}

test('LOC-1 · el prestador se registra como persona con vínculo de locación, sin mezclarse con la planilla ni ver honorarios sin permiso', function (): void {
    $created = locxCall($this->admin, 'POST', '/contractors', ['legal_entity_id' => $this->entity, 'tax_id' => '10456789012', 'business_name' => 'Rosa Quispe',
        'person' => ['first_names' => 'Rosa', 'paternal_surname' => 'Quispe'], 'service_description' => 'Contabilidad', 'status' => 'inactive'])->assertCreated();
    $this->assertMatchesOpenApi($created, 'post', '/contractors', 201);
    $id = $created->json('data.id');
    expect($created->json('data.status'))->toBe('active')->and($created->json('data.tax_id_masked'))->toEndWith('012')
        ->and($created->json('data'))->not->toHaveKey('tax_id');
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', '/contractors', ['legal_entity_id' => $this->entity, 'tax_id' => '10456789012', 'business_name' => 'Otra',
        'person' => ['first_names' => 'X', 'paternal_surname' => 'Y']]), 'post', '/contractors', 409);

    $eng = locxCall($this->admin, 'POST', "/contractors/{$id}/engagements", ['title' => 'Contabilidad mensual', 'starts_on' => '2026-01-01', 'fee' => '2500.00',
        'responsible_user_id' => (string) $this->boss->id, 'is_exclusive' => true]);
    $this->assertMatchesOpenApi($eng, 'post', '/contractors/{id}/engagements', 201);
    $engId = $eng->json('data.id');
    expect($eng->json('data.status'))->toBe('draft');
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', "/contractor-engagements/{$engId}/activate"), 'post', '/contractor-engagements/{id}/activate', 200);
    // Lo pactado de un contrato activo no se sobrescribe (regla 2): se renueva.
    $this->assertMatchesOpenApi(locxCall($this->admin, 'PATCH', "/contractor-engagements/{$engId}", ['fee' => '9000.00']), 'patch', '/contractor-engagements/{id}', 409);
    $this->assertMatchesOpenApi(locxCall($this->admin, 'PATCH', "/contractor-engagements/{$engId}", ['has_fixed_schedule' => true]), 'patch', '/contractor-engagements/{id}', 200);
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', "/contractor-engagements/{$engId}/activate"), 'post', '/contractor-engagements/{id}/activate', 409);

    // El honorario es sensible: Payroll lo ve (y queda en el registro de accesos); RRHH no.
    $seen = locxCall($this->payroll, 'GET', "/contractors/{$id}")->assertOk();
    $this->assertMatchesOpenApi($seen, 'get', '/contractors/{id}', 200);
    expect($seen->json('data.fee.amount'))->toBe('2500.00')->and($seen->json('data.engagements.0.fee.amount'))->toBe('2500.00');
    expect(DB::table('data_access_logs')->where('tenant_id', LOCX_TENANT)->where('entity_type', 'Contractor')->where('user_id', $this->payroll->id)->exists())->toBeTrue();
    $hidden = locxCall($this->rrhh, 'GET', "/contractors/{$id}")->assertOk();
    expect($hidden->json('data'))->not->toHaveKey('fee')->and($hidden->json('data.engagements.0'))->not->toHaveKey('fee')
        ->and($hidden->json('data.active_engagement'))->not->toHaveKey('fee');
    $list = locxCall($this->rrhh, 'GET', '/contractors')->assertOk();
    $this->assertMatchesOpenApi($list, 'get', '/contractors', 200);
    expect($list->json('data.0'))->not->toHaveKey('fee');

    $patched = locxCall($this->admin, 'PATCH', "/contractors/{$id}", ['bank_code' => 'BBVA', 'bank_account_number' => '0011-0123-456789', 'tax_id' => '20111111111', 'status' => 'inactive']);
    $this->assertMatchesOpenApi($patched, 'patch', '/contractors/{id}', 200);
    expect($patched->json('data.bank_account_masked'))->toBe('•••6789')->and($patched->json('data.status'))->toBe('active')->and($patched->json('data.tax_id_masked'))->toEndWith('012');
    $audit = DB::table('audit_events')->where('tenant_id', LOCX_TENANT)->where('action', 'contractor.updated')->first();
    expect($audit)->not->toBeNull()->and((string) $audit->after_data)->not->toContain('0011-0123-456789');

    // Un locador no aparece en planilla ni en conteos de trabajadores (RN-LOC-01).
    $person = DB::table('contractors')->where('id', $id)->value('person_id');
    expect(DB::table('employments')->where('person_id', $person)->exists())->toBeFalse();
    $employments = locxCall($this->admin, 'GET', '/employments')->assertOk();
    expect(collect($employments->json('data'))->pluck('person_id')->all())->not->toContain($person);
    expect(OutboxEvent::query()->where('event_type', DomainEventTypes::CONTRACTOR_CREATED)->where('aggregate_id', $id)->exists())->toBeTrue();

    $ended = locxCall($this->admin, 'POST', "/contractors/{$id}/end", ['ended_on' => '2026-11-30', 'reason' => 'Fin del servicio']);
    $this->assertMatchesOpenApi($ended, 'post', '/contractors/{id}/end', 200);
    expect($ended->json('data.status'))->toBe('inactive')->and(DB::table('contractor_engagements')->where('id', $engId)->value('status'))->toBe('ended');
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', "/contractors/{$id}/end", ['reason' => 'otra vez']), 'post', '/contractors/{id}/end', 409);
});

test('LOC-1 · la misma persona tiene historia como trabajador y como locador sin mezclarse; el contrato se renueva enlazado', function (): void {
    [$employment, $person] = TenancyScope::runAs(LOCX_TENANT, function (): array {
        $emp = PayrollFixtures::employment($this->entity, '2024-01-01', [['amount' => '2500.00', 'valid_from' => '2024-01-01']]);

        return [$emp, (string) DB::table('employments')->where('id', $emp)->value('person_id')];
    });
    $c = locxCall($this->admin, 'POST', '/contractors', ['legal_entity_id' => $this->entity, 'tax_id' => '10777777771', 'business_name' => 'Servicio aparte', 'person_id' => $person])->assertCreated();
    expect($c->json('data.employment_ids'))->toBe([$employment])->and($c->json('data.person_id'))->toBe($person);
    expect(DB::table('employments')->where('person_id', $person)->count())->toBe(1);

    $e = locxCall($this->admin, 'POST', '/contractors/'.$c->json('data.id').'/engagements', ['title' => 'Capacitación', 'starts_on' => '2026-01-01', 'ends_on' => '2026-06-30', 'fee' => '1000.00'])->json('data.id');
    locxCall($this->admin, 'POST', "/contractor-engagements/{$e}/activate")->assertOk();
    $renewed = locxCall($this->admin, 'POST', "/contractor-engagements/{$e}/renew", ['ends_on' => '2026-12-31', 'fee' => '1200.00']);
    $this->assertMatchesOpenApi($renewed, 'post', '/contractor-engagements/{id}/renew', 201);
    expect($renewed->json('data.status'))->toBe('active')->and($renewed->json('data.starts_on'))->toBe('2026-07-01')
        ->and($renewed->json('data.renewal_of_engagement_id'))->toBe($e)->and($renewed->json('data.fee.amount'))->toBe('1200.00');
    $old = DB::table('contractor_engagements')->where('id', $e)->first();
    expect($old->status)->toBe('ended')->and(substr((string) $old->ends_on, 0, 10))->toBe('2026-06-30')->and((string) $old->fee_amount)->toBe('1000.00');
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', "/contractor-engagements/{$e}/renew", []), 'post', '/contractor-engagements/{id}/renew', 409);
    $ended = locxCall($this->admin, 'POST', '/contractor-engagements/'.$renewed->json('data.id').'/end', ['ended_on' => '2026-11-30', 'reason' => 'Concluyó']);
    $this->assertMatchesOpenApi($ended, 'post', '/contractor-engagements/{id}/end', 200);
    expect($ended->json('data.ends_on'))->toBe('2026-11-30');
    $draft = locxCall($this->admin, 'POST', '/contractors/'.$c->json('data.id').'/engagements', ['title' => 'Borrador', 'starts_on' => '2027-01-01'])->json('data.id');
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', "/contractor-engagements/{$draft}/activate"), 'post', '/contractor-engagements/{id}/activate', 422);
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', "/contractor-engagements/{$draft}/cancel", ['reason' => 'No va']), 'post', '/contractor-engagements/{id}/cancel', 200);
    expect(DB::table('audit_events')->where('tenant_id', LOCX_TENANT)->where('action', 'contractor_engagement.created_by_renewal')->exists())->toBeTrue();
});

test('LOC-2 · el recibo se registra con archivo, se rechaza si se duplica o cae fuera del contrato y el responsable da la conformidad', function (): void {
    [$c, $e] = locxContractor($this, '10123456781');
    $created = locxInvoice($this, $e, '00000015', '1200.00', ['file_base64' => base64_encode('%PDF-1.4 recibo'), 'file_name' => 'E001-15.pdf', 'status' => 'paid']);
    $this->assertMatchesOpenApi($created, 'post', '/contractor-invoices', 201);
    $id = $created->json('data.id');
    expect($created->json('data.status'))->toBe('received')->and($created->json('data.number'))->toBe('E001-15')->and($created->json('data.has_file'))->toBeTrue()
        ->and($created->json('data.period_code'))->toBe('2026-10');
    $file = locxCall($this->payroll, 'GET', "/contractor-invoices/{$id}/file")->assertOk();
    expect($file->getContent())->toBe('%PDF-1.4 recibo');

    // RN-LOC-04 · Mismo prestador, misma serie y número (aunque venga con ceros a la izquierda distintos): se rechaza.
    $this->assertMatchesOpenApi(locxInvoice($this, $e, '15', '800.00'), 'post', '/contractor-invoices', 409);
    // RN-LOC-06 · Periodo posterior al fin del contrato sin renovación.
    $this->assertMatchesOpenApi(locxInvoice($this, $e, '16', '800.00', ['issued_on' => '2026-11-10', 'service_from' => '2027-01-01', 'service_to' => '2027-01-31']), 'post', '/contractor-invoices', 422);
    $this->assertMatchesOpenApi(locxInvoice($this, $e, 'ABC', '-5'), 'post', '/contractor-invoices', 422);
    $this->assertMatchesOpenApi(locxInvoice($this, $e, '17', '100.00', ['issued_on' => '2026-12-01']), 'post', '/contractor-invoices', 422);

    $patched = locxCall($this->payroll, 'PATCH', "/contractor-invoices/{$id}", ['description' => 'Octubre', 'status' => 'approved']);
    $this->assertMatchesOpenApi($patched, 'patch', '/contractor-invoices/{id}', 200);
    expect($patched->json('data.status'))->toBe('received');

    // Solo el responsable del servicio da la conformidad (alcance «propio o asignado»); Payroll no aprueba.
    locxCall($this->payroll, 'POST', "/contractor-invoices/{$id}/approve")->assertForbidden();
    $this->assertMatchesOpenApi(locxCall($this->otherBoss, 'GET', "/contractor-invoices/{$id}"), 'get', '/contractor-invoices/{id}', 404);
    locxCall($this->otherBoss, 'POST', "/contractor-invoices/{$id}/approve")->assertNotFound();
    $mine = locxCall($this->boss, 'GET', '/contractor-invoices')->assertOk();
    $this->assertMatchesOpenApi($mine, 'get', '/contractor-invoices', 200);
    expect(collect($mine->json('data'))->pluck('id')->all())->toBe([$id])->and($mine->json('data.0'))->not->toHaveKey('gross');
    $approved = locxCall($this->boss, 'POST', "/contractor-invoices/{$id}/approve");
    $this->assertMatchesOpenApi($approved, 'post', '/contractor-invoices/{id}/approve', 200);
    expect($approved->json('data.status'))->toBe('approved')->and($approved->json('data.approved_by_user_id'))->toBe((string) $this->boss->id);
    $this->assertMatchesOpenApi(locxCall($this->boss, 'POST', "/contractor-invoices/{$id}/approve"), 'post', '/contractor-invoices/{id}/approve', 409);
    $this->assertMatchesOpenApi(locxCall($this->payroll, 'PATCH', "/contractor-invoices/{$id}", ['description' => 'tarde']), 'patch', '/contractor-invoices/{id}', 409);
    expect(OutboxEvent::query()->where('event_type', DomainEventTypes::FEE_RECEIPT_APPROVED)->where('aggregate_id', $id)->exists())->toBeTrue();

    $other = locxInvoice($this, $e, '18', '500.00')->json('data.id');
    $this->assertMatchesOpenApi(locxCall($this->boss, 'POST', "/contractor-invoices/{$other}/reject", []), 'post', '/contractor-invoices/{id}/reject', 422);
    $rejected = locxCall($this->boss, 'POST', "/contractor-invoices/{$other}/reject", ['reason' => 'Servicio no conforme']);
    $this->assertMatchesOpenApi($rejected, 'post', '/contractor-invoices/{id}/reject', 200);
    expect($rejected->json('data.rejection_reason'))->toBe('Servicio no conforme');
    $voidable = locxInvoice($this, $e, '19', '500.00')->json('data.id');
    $this->assertMatchesOpenApi(locxCall($this->payroll, 'POST', "/contractor-invoices/{$voidable}/void", ['reason' => 'Mal registrado']), 'post', '/contractor-invoices/{id}/void', 200);
    expect(DB::table('audit_events')->where('tenant_id', LOCX_TENANT)->where('action', 'contractor_invoice.approve')->where('entity_id', $id)->exists())->toBeTrue();
});

test('LOC-3 · la retención sale de parámetros con vigencia, no se aplica con suspensión vigente y el pago usa los lotes de la planilla', function (): void {
    [$c, $e] = locxContractor($this, '10234567892');
    $rate = '8.00';
    $min = '1500.00';
    $over = (string) BigDecimal::of($min)->plus(1000)->toScale(2);

    $a = locxInvoice($this, $e, '21', $over)->assertCreated();
    $expected = (string) BigDecimal::of($over)->multipliedBy($rate)->dividedBy(100, 2, RoundingMode::HALF_UP);
    expect($a->json('data.withholding.amount'))->toBe($expected)->and($a->json('data.withholding_applies'))->toBeTrue()->and($a->json('data.pending_validation'))->toBeFalse()
        ->and($a->json('data.withholding_detail.rate_parameter.code'))->toBe('cuarta_retencion_tasa_pct');
    $b = locxInvoice($this, $e, '22', (string) BigDecimal::of($min)->toScale(2))->assertCreated();
    expect($b->json('data.withholding.amount'))->toBe('0.00')->and($b->json('data.withholding_reason'))->toBe('below_minimum');

    // Constancia de suspensión vigente: no se retiene; solapada: 409; revocada: se vuelve a retener.
    $s = locxCall($this->admin, 'POST', "/contractors/{$c}/withholding-suspensions", ['fiscal_year' => 2026, 'reference' => 'SUNAT 0123456', 'valid_from' => '2026-03-01']);
    $this->assertMatchesOpenApi($s, 'post', '/contractors/{id}/withholding-suspensions', 201);
    expect($s->json('data.valid_to'))->toBe('2026-12-31');
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', "/contractors/{$c}/withholding-suspensions", ['fiscal_year' => 2026, 'reference' => 'otra', 'valid_from' => '2026-06-01']), 'post', '/contractors/{id}/withholding-suspensions', 409);
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', "/contractors/{$c}/withholding-suspensions", ['reference' => '']), 'post', '/contractors/{id}/withholding-suspensions', 422);
    $suspended = locxInvoice($this, $e, '23', $over)->assertCreated();
    expect($suspended->json('data.withholding.amount'))->toBe('0.00')->and($suspended->json('data.withholding_reason'))->toBe('suspension');

    foreach ([$a->json('data.id'), $suspended->json('data.id')] as $inv) {
        locxCall($this->boss, 'POST', "/contractor-invoices/{$inv}/approve")->assertOk();
    }
    // RN-LOC-03 · Un recibo sin conformidad no entra al lote.
    $this->assertMatchesOpenApi(locxCall($this->payroll, 'POST', '/contractor-payment-batches', ['legal_entity_id' => $this->entity, 'payment_date' => '2026-11-25',
        'invoice_ids' => [$b->json('data.id')]]), 'post', '/contractor-payment-batches', 422);
    $prepared = locxCall($this->payroll, 'POST', '/contractor-payment-batches', ['legal_entity_id' => $this->entity, 'payment_date' => '2026-11-25']);
    $this->assertMatchesOpenApi($prepared, 'post', '/contractor-payment-batches', 201);
    $batch = $prepared->json('data.batches.0.id');
    expect($prepared->json('data.batches'))->toHaveCount(1)->and($prepared->json('data.batches.0.kind'))->toBe('contractor')
        ->and($prepared->json('data.batches.0.items_count'))->toBe(2);
    $this->assertMatchesOpenApi(locxCall($this->payroll, 'POST', '/contractor-payment-batches', ['legal_entity_id' => $this->entity, 'payment_date' => '2026-11-25']), 'post', '/contractor-payment-batches', 409);
    // El lote de locadores no se toca por las rutas del periodo de planilla.
    locxCall($this->admin, 'GET', "/payroll-payment-batches/{$batch}")->assertNotFound();
    $this->assertMatchesOpenApi(locxCall($this->payroll, 'POST', "/contractor-invoices/{$a->json('data.id')}/void", ['reason' => 'x']), 'post', '/contractor-invoices/{id}/void', 409);

    $this->assertMatchesOpenApi(locxCall($this->payroll, 'POST', "/contractor-payment-batches/{$batch}/generate"), 'post', '/contractor-payment-batches/{id}/generate', 200);
    $file = locxCall($this->payroll, 'GET', "/contractor-payment-batches/{$batch}/file")->assertOk();
    expect($file->getContent())->toContain('191-12345678-0-55');
    $listed = locxCall($this->payroll, 'GET', '/contractor-payment-batches');
    $this->assertMatchesOpenApi($listed, 'get', '/contractor-payment-batches', 200);
    $this->assertMatchesOpenApi(locxCall($this->payroll, 'GET', "/contractor-payment-batches/{$batch}"), 'get', '/contractor-payment-batches/{id}', 200);
    $confirmed = locxCall($this->payroll, 'POST', "/contractor-payment-batches/{$batch}/confirm", ['external_reference' => 'BCP-778899', 'payment_date' => '2026-11-25',
        'rejected' => [['contractor_invoice_id' => $suspended->json('data.id'), 'reason' => 'Cuenta cerrada']]]);
    $this->assertMatchesOpenApi($confirmed, 'post', '/contractor-payment-batches/{id}/confirm', 200);
    $paid = locxCall($this->payroll, 'GET', '/contractor-invoices/'.$a->json('data.id'))->assertOk();
    // La retención se fija a la fecha de pago: ese día ya rige la suspensión, así que este recibo no retiene.
    expect($paid->json('data.status'))->toBe('paid')->and($paid->json('data.paid_on'))->toBe('2026-11-25')->and($paid->json('data.payment_reference'))->toBe('BCP-778899')
        ->and($paid->json('data.withholding.amount'))->toBe('0.00')->and($paid->json('data.withholding_reason'))->toBe('suspension')
        ->and($paid->json('data.net.amount'))->toBe($over)->and($paid->json('data.payment_batch_id'))->toBe($batch);
    expect(locxCall($this->payroll, 'GET', '/contractor-invoices/'.$suspended->json('data.id'))->json('data.status'))->toBe('approved');
    $this->assertMatchesOpenApi(locxCall($this->payroll, 'POST', "/contractor-payment-batches/{$batch}/cancel", ['reason' => 'x']), 'post', '/contractor-payment-batches/{id}/cancel', 409);

    // Revocada la suspensión y con una tasa nueva desde 2027, el pago directo de 2027 retiene con la tasa nueva;
    // lo pagado antes no cambia (regla 4).
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', '/contractor-withholding-suspensions/'.$s->json('data.id').'/revoke', ['reason' => 'Superó el ingreso anual']),
        'post', '/contractor-withholding-suspensions/{id}/revoke', 200);
    TenancyScope::runAs(LOCX_TENANT, function () use ($rate): void {
        DB::table('legal_parameter_overrides')->where('parameter_code', 'cuarta_retencion_tasa_pct')->whereNull('valid_to')->update(['valid_to' => '2026-12-31']);
        PayrollFixtures::parameter('cuarta_retencion_tasa_pct', (string) BigDecimal::of($rate)->plus(2)->toScale(2), '2027-01-01');
    });
    $direct = locxCall($this->payroll, 'POST', '/contractor-invoices/'.$suspended->json('data.id').'/mark-paid', ['paid_on' => '2027-01-15', 'payment_reference' => 'TRF-1']);
    $this->assertMatchesOpenApi($direct, 'post', '/contractor-invoices/{id}/mark-paid', 200);
    $newRate = BigDecimal::of($rate)->plus(2);
    expect($direct->json('data.withholding.amount'))->toBe((string) BigDecimal::of($over)->multipliedBy($newRate)->dividedBy(100, 2, RoundingMode::HALF_UP));
    expect(locxCall($this->payroll, 'POST', '/contractor-invoices/'.$suspended->json('data.id').'/mark-paid', ['paid_on' => '2027-01-15', 'payment_reference' => 'TRF-1'])->assertOk()->json('data.status'))->toBe('paid');
    expect(DB::table('contractor_invoices')->where('id', $a->json('data.id'))->value('withholding_amount'))->toBe('0.00');
    expect(OutboxEvent::query()->where('event_type', DomainEventTypes::FEE_RECEIPT_PAID)->count())->toBe(2);
});

test('LOC-4 · el archivo de cuarta categoría cuadra con los recibos pagados y el reporte alerta indicios de laboralidad con explicación', function (): void {
    [$c, $e] = locxContractor($this, '10345678903', ['is_exclusive' => true, 'has_fixed_schedule' => true]);
    [$c2, $e2] = locxContractor($this, '10345678904');
    $ids = [];
    foreach ([[$e, '31', '2500.00'], [$e, '32', '900.00'], [$e2, '33', '1800.00']] as [$eng, $n, $gross]) {
        $id = locxInvoice($this, $eng, $n, $gross)->assertCreated()->json('data.id');
        locxCall($this->boss, 'POST', "/contractor-invoices/{$id}/approve")->assertOk();
        $ids[] = $id;
    }
    foreach ($ids as $k => $id) {
        locxCall($this->payroll, 'POST', "/contractor-invoices/{$id}/mark-paid", ['paid_on' => $k < 2 ? '2026-11-10' : '2026-10-30', 'payment_reference' => 'P-'.$k])->assertOk();
    }

    $report = locxCall($this->payroll, 'GET', '/contractor-reports/fourth-category?legal_entity_id='.$this->entity.'&period=2026-11');
    $this->assertMatchesOpenApi($report, 'get', '/contractor-reports/fourth-category', 200);
    expect($report->json('data.totals.count'))->toBe(2)->and($report->json('data.totals.gross.amount'))->toBe('3400.00')
        ->and($report->json('data.file.matches_paid'))->toBeTrue()->and($report->json('data.file.draft_only'))->toBeTrue()
        ->and(collect($report->json('data.file.files'))->pluck('file_kind')->sort()->values()->all())->toBe(['4ta', 'ps4'])
        ->and($report->json('data.file.errors'))->toBe([]);
    $this->assertMatchesOpenApi(locxCall($this->payroll, 'GET', '/contractor-reports/fourth-category?legal_entity_id='.$this->entity.'&period=2026-13'), 'get', '/contractor-reports/fourth-category', 422);
    // Quien no tiene el permiso de honorarios no recibe montos.
    $auditor = locxUser(LOCX_TENANT, 'auditor');
    expect(locxCall($auditor, 'GET', '/contractor-reports/fourth-category?legal_entity_id='.$this->entity.'&period=2026-11')->assertOk()->json('data.totals'))->not->toHaveKey('gross');

    // DEC-2 · La PLAME del mes incluye a los prestadores pagados (.ps4 y .4ta), aparte de la planilla.
    $plame = TenancyScope::runAs(LOCX_TENANT, fn () => app(DeclarationGenerators::class)->build(['legal_entity_id' => $this->entity, 'kind' => 'plame', 'period_code' => '202611', 'payroll_period_id' => null]));
    $fourth = collect($plame['files'])->firstWhere('file_kind', '4ta');
    expect($fourth)->not->toBeNull()->and($fourth['record_count'])->toBe(2)->and($fourth['content'])->toContain('10345678903');

    $indicators = locxCall($this->rrhh, 'GET', '/contractor-labor-indicators?legal_entity_id='.$this->entity);
    $this->assertMatchesOpenApi($indicators, 'get', '/contractor-labor-indicators', 200);
    $flagged = collect($indicators->json('data'))->firstWhere('contractor_id', $c);
    $calm = collect($indicators->json('data'))->firstWhere('contractor_id', $c2);
    expect($flagged['alert'])->toBeTrue()->and($flagged['met_count'])->toBeGreaterThanOrEqual(2)->and($flagged['explanation'])->not->toBe('')
        ->and($calm['alert'])->toBeFalse()->and($indicators->json('meta.alerts'))->toBe(1);
    // Las reglas son de la organización: subir el umbral apaga la alerta.
    TenancyScope::runAs(LOCX_TENANT, fn () => DB::table('tenant_settings')->insert(['tenant_id' => LOCX_TENANT, 'parameter_code' => 'locadores.indicios_para_alertar',
        'scope_kind' => 'organization', 'value' => json_encode(4), 'valid_from' => '2026-01-01']));
    expect(collect(locxCall($this->rrhh, 'GET', '/contractor-labor-indicators')->json('data'))->firstWhere('contractor_id', $c)['alert'])->toBeFalse();
    $this->assertMatchesOpenApi(locxCall($this->rrhh, 'GET', '/contractor-labor-indicators?as_of=ayer'), 'get', '/contractor-labor-indicators', 422);
});

test('LOC · permisos, módulo apagado y aislamiento entre organizaciones', function (): void {
    [$c, $e] = locxContractor($this, '10456789014');
    $inv = locxInvoice($this, $e, '41', '700.00')->json('data.id');

    $this->assertMatchesOpenApi(locxCall($this->employee, 'GET', '/contractors'), 'get', '/contractors', 403);
    $this->assertMatchesOpenApi(locxCall($this->employee, 'POST', '/contractor-invoices', ['contractor_engagement_id' => $e]), 'post', '/contractor-invoices', 403);
    $this->assertMatchesOpenApi(locxCall($this->rrhh, 'POST', '/contractor-payment-batches', ['legal_entity_id' => $this->entity, 'payment_date' => '2026-11-25']), 'post', '/contractor-payment-batches', 403);
    $this->assertMatchesOpenApi(locxCall($this->admin, 'POST', '/contractors', ['legal_entity_id' => $this->entity, 'tax_id' => '123']), 'post', '/contractors', 422);

    // Aislamiento: la otra organización no ve ni toca nada (404).
    $this->assertMatchesOpenApi(locxCall($this->stranger, 'GET', "/contractors/{$c}"), 'get', '/contractors/{id}', 404);
    $this->assertMatchesOpenApi(locxCall($this->stranger, 'GET', "/contractor-invoices/{$inv}"), 'get', '/contractor-invoices/{id}', 404);
    locxCall($this->stranger, 'POST', "/contractor-engagements/{$e}/end", ['reason' => 'x'])->assertNotFound();
    locxCall($this->stranger, 'POST', "/contractor-invoices/{$inv}/approve")->assertNotFound();
    expect(locxCall($this->stranger, 'GET', '/contractors')->json('data'))->toBe([]);
    expect(locxCall($this->stranger, 'GET', '/contractor-invoices')->json('data'))->toBe([]);

    IdentityFixtures::disableModule(LOCX_TENANT, 'contractors');
    $off = locxCall($this->admin, 'GET', '/contractors');
    $this->assertMatchesOpenApi($off, 'get', '/contractors', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
    locxCall($this->admin, 'GET', '/contractor-invoices')->assertForbidden();
});
