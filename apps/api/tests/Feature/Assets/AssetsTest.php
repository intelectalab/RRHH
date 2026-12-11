<?php

/**
 * ACT-1 a ACT-6 · Inventario con ME-34, asignación y devolución con acta firmada, historial y activos por devolver en la
 * salida, kit de EPP por puesto, entrega firmada con vencimiento y reposición, tallas y pedido de uniformes.
 *
 * «Hoy» es el viernes 11 de diciembre de 2026. Juan (Operario de la sede Lima) reporta a Marta. RRHH administra el
 * inventario; SST entrega EPP.
 */

use App\Modules\Assets\Application\Ppe;
use App\Modules\Offboarding\Application\OffboardingProcesses;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingProcess;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const ACT_TENANT = 'aaaaaaaa-ac71-4000-8000-00000000000a';
const ACT_OTHER = 'bbbbbbbb-ac71-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
    $this->freezeSecond();
    TenancyScope::clear();
    F::tenant(ACT_TENANT, 'act-org');
    F::tenant(ACT_OTHER, 'act-otra');
    $this->org = F::organization(ACT_TENANT);
    $this->hr = F::user(ACT_TENANT, 'rrhh');
    $this->sst = F::user(ACT_TENANT, 'sst');
    $this->admin = F::user(ACT_TENANT, 'admin_empresa');
    $this->boss = F::user(ACT_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(ACT_TENANT, 'empleado', $this->org['person']);
    $this->outsider = F::user(ACT_OTHER, 'rrhh');
    $this->emp = $this->org['employment'];
    $this->profile = TenancyScope::runAs(ACT_TENANT, fn (): string => (string) DB::table('job_profiles')->where('code', 'OPE')->value('id'));
});

afterEach(function (): void {
    TenancyScope::clear();
});

/**
 * @param  array<string, mixed>  $body
 */
function act($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/** Laptop de la categoría Equipos de cómputo con valor de compra. */
function actLaptop(object $t): array
{
    $cat = act($t->hr, 'POST', '/asset-categories', ['code' => 'TI', 'name' => 'Equipos de cómputo', 'kind' => 'equipment', 'requires_return' => true]);
    $asset = act($t->hr, 'POST', '/assets', ['name' => 'Laptop 14"', 'asset_category_id' => $cat->json('data.id'), 'serial_number' => 'SN-001',
        'brand' => 'Marca', 'model' => 'M1', 'site_id' => $t->org['site'], 'purchased_on' => '2026-01-15', 'purchase_value' => ['amount' => '3500.00', 'currency' => 'PEN']]);

    return ['category' => $cat, 'asset' => $asset, 'id' => (string) $asset->json('data.id')];
}

test('ACT-1 · inventario con categoría, código y etiqueta; valor de compra solo con permiso; ME-34 y aislamiento', function (): void {
    $l = actLaptop($this);
    $this->assertMatchesOpenApi($l['category'], 'post', '/asset-categories', 201);
    $this->assertMatchesOpenApi($l['asset'], 'post', '/assets', 201);
    expect($l['asset']->json('data.code'))->toBe('ACT-000001')->and($l['asset']->json('data.label'))->toBe('GESTIA-ACT:ACT-000001')
        ->and($l['asset']->json('data.status'))->toBe('available');
    // Regla 6 y 7: RRHH no tiene assets.assets.value.view; la administración sí, y la lectura queda registrada.
    expect($l['asset']->json('data'))->not->toHaveKey('purchase_value');
    $adm = act($this->admin, 'GET', '/assets/'.$l['id']);
    $this->assertMatchesOpenApi($adm, 'get', '/assets/{id}', 200);
    expect($adm->json('data.purchase_value.amount'))->toBe('3500.00');

    $list = act($this->hr, 'GET', '/assets?filter[status]=available');
    $this->assertMatchesOpenApi($list, 'get', '/assets', 200);
    expect($list->json('data'))->toHaveCount(1);
    $invalid = act($this->hr, 'POST', '/assets', ['name' => 'Sin categoría']);
    $this->assertMatchesOpenApi($invalid, 'post', '/assets', 422);
    expect(act($this->employee, 'POST', '/assets', ['name' => 'X'])->status())->toBe(403);

    $maint = act($this->hr, 'POST', '/assets/'.$l['id'].'/send-to-maintenance', ['reason' => 'Pantalla rota']);
    $this->assertMatchesOpenApi($maint, 'post', '/assets/{id}/send-to-maintenance', 200);
    $assignBad = act($this->hr, 'POST', '/assets/'.$l['id'].'/assign', ['employment_id' => $this->emp]);
    $this->assertMatchesOpenApi($assignBad, 'post', '/assets/{id}/assign', 409);
    expect($assignBad->json('error.code'))->toBe('invalid_transition');
    $released = act($this->hr, 'POST', '/assets/'.$l['id'].'/release');
    expect($released->json('data.status'))->toBe('available');
    $upd = act($this->hr, 'PATCH', '/assets/'.$l['id'], ['brand' => 'Otra', 'status' => 'retired']);
    $this->assertMatchesOpenApi($upd, 'patch', '/assets/{id}', 200);
    expect($upd->json('data.status'))->toBe('available')->and($upd->json('data.brand'))->toBe('Otra');

    $foreign = act($this->outsider, 'GET', '/assets/'.$l['id']);
    $this->assertMatchesOpenApi($foreign, 'get', '/assets/{id}', 404);
    expect(act($this->outsider, 'POST', '/assets/'.$l['id'].'/assign', ['employment_id' => $this->emp])->status())->toBe(404);

    TenancyScope::runAs(ACT_TENANT, fn () => IdentityFixtures::disableModule(ACT_TENANT, 'assets'));
    $off = act($this->hr, 'GET', '/assets');
    expect($off->status())->toBe(403)->and($off->json('error.code'))->toBe('module_not_enabled');
});

test('ACT-2 · ACT-3 · asignación con acta firmada por el colaborador, devolución, historial y activos por devolver en la salida', function (): void {
    $l = actLaptop($this);
    $assigned = act($this->hr, 'POST', '/assets/'.$l['id'].'/assign', ['employment_id' => $this->emp, 'condition_out' => 'Nueva, con cargador', 'expected_return_on' => '2027-12-31']);
    $this->assertMatchesOpenApi($assigned, 'post', '/assets/{id}/assign', 200);
    expect($assigned->json('data.status'))->toBe('assigned')->and($assigned->json('data.current_assignment.pending_signature'))->toBe('delivery');
    $assignment = (string) $assigned->json('data.current_assignment.id');
    TenancyScope::runAs(ACT_TENANT, function () use ($l): void {
        expect(OutboxEvent::query()->where('event_type', DomainEventTypes::ASSET_ASSIGNED)->where('aggregate_id', $l['id'])->exists())->toBeTrue()
            ->and(DB::table('notifications')->where('category', 'asset.assigned')->where('recipient_user_id', $this->employee->id)->exists())->toBeTrue();
    });

    $mine = act($this->employee, 'GET', '/me/assets');
    $this->assertMatchesOpenApi($mine, 'get', '/me/assets', 200);
    expect($mine->json('data.0.pending_signature'))->toBe('delivery');
    expect(act($this->boss, 'POST', '/me/asset-assignments/'.$assignment.'/sign', ['kind' => 'delivery', 'full_name' => 'Marta'])->status())->toBe(404);
    $noName = act($this->employee, 'POST', '/me/asset-assignments/'.$assignment.'/sign', ['kind' => 'delivery']);
    $this->assertMatchesOpenApi($noName, 'post', '/me/asset-assignments/{id}/sign', 422);
    $signed = act($this->employee, 'POST', '/me/asset-assignments/'.$assignment.'/sign', ['kind' => 'delivery', 'full_name' => 'Juan Prueba']);
    $this->assertMatchesOpenApi($signed, 'post', '/me/asset-assignments/{id}/sign', 200);
    $twice = act($this->employee, 'POST', '/me/asset-assignments/'.$assignment.'/sign', ['kind' => 'delivery', 'full_name' => 'Juan Prueba']);
    $this->assertMatchesOpenApi($twice, 'post', '/me/asset-assignments/{id}/sign', 409);

    // ACT-3 · La salida lista los activos por devolver.
    $tab = act($this->boss, 'GET', '/employments/'.$this->emp.'/assets');
    $this->assertMatchesOpenApi($tab, 'get', '/employments/{employment_id}/assets', 200);
    expect($tab->json('data'))->toHaveCount(1);
    TenancyScope::runAs(ACT_TENANT, function (): void {
        $process = OffboardingProcess::factory()->make(['employment_id' => $this->emp]);
        $list = app(OffboardingProcesses::class)->assetsToReturn($process);
        expect($list)->toHaveCount(1)->and($list[0]['code'])->toBe('ACT-000001');
    });

    $noCondition = act($this->hr, 'POST', '/assets/'.$l['id'].'/return', ['outcome' => 'available']);
    $this->assertMatchesOpenApi($noCondition, 'post', '/assets/{id}/return', 422);
    $returned = act($this->hr, 'POST', '/assets/'.$l['id'].'/return', ['condition_in' => 'Teclado gastado', 'outcome' => 'maintenance', 'reason' => 'Cambiar teclado']);
    $this->assertMatchesOpenApi($returned, 'post', '/assets/{id}/return', 200);
    expect($returned->json('data.status'))->toBe('maintenance');
    $ret = act($this->employee, 'POST', '/me/asset-assignments/'.$assignment.'/sign', ['kind' => 'return', 'full_name' => 'Juan Prueba']);
    expect($ret->status())->toBe(200);

    $history = act($this->hr, 'GET', '/assets/'.$l['id'].'/history');
    $this->assertMatchesOpenApi($history, 'get', '/assets/{id}/history', 200);
    expect($history->json('data.assignments.0.return_signed_at'))->not->toBeNull();
    expect(act($this->outsider, 'GET', '/assets/'.$l['id'].'/history')->status())->toBe(404)
        ->and(act($this->outsider, 'POST', '/me/asset-assignments/'.$assignment.'/sign', ['kind' => 'return', 'full_name' => 'X'])->status())->toBe(404);
});

test('ACT-4 · ACT-5 · kit de EPP por puesto, entrega con talla y vencimiento, firma en kiosko con documento y reposición', function (): void {
    $helmet = act($this->sst, 'POST', '/ppe-items', ['code' => 'CASCO', 'name' => 'Casco', 'kind' => 'ppe', 'useful_life_days' => 365, 'standard_reference' => 'ANSI Z89.1']);
    $this->assertMatchesOpenApi($helmet, 'post', '/ppe-items', 201);
    $boots = act($this->sst, 'POST', '/ppe-items', ['code' => 'BOTAS', 'name' => 'Botas', 'kind' => 'ppe', 'size_scale' => 'calzado', 'useful_life_days' => 180]);
    $req = act($this->sst, 'POST', '/ppe-requirements', ['ppe_item_id' => $helmet->json('data.id'), 'job_profile_id' => $this->profile, 'quantity' => 1]);
    $this->assertMatchesOpenApi($req, 'post', '/ppe-requirements', 201);
    act($this->sst, 'POST', '/ppe-requirements', ['ppe_item_id' => $boots->json('data.id'), 'job_profile_id' => $this->profile, 'quantity' => 1]);
    $noTarget = act($this->sst, 'POST', '/ppe-requirements', ['ppe_item_id' => $helmet->json('data.id')]);
    $this->assertMatchesOpenApi($noTarget, 'post', '/ppe-requirements', 422);
    expect(act($this->employee, 'POST', '/ppe-items', ['code' => 'X', 'name' => 'X', 'kind' => 'ppe'])->status())->toBe(403);

    // RN-ACT-07 · Ingreso al puesto con kit: tarea de entrega (una sola vez).
    TenancyScope::runAs(ACT_TENANT, function (): void {
        app(Ppe::class)->kitTaskFor($this->emp, '2026-12-11');
        app(Ppe::class)->kitTaskFor($this->emp, '2026-12-11');
        expect(DB::table('hr_tasks')->where('subject_type', 'ppe_kit')->where('related_employment_id', $this->emp)->count())->toBe(1);
    });

    // ACT-6 · Talla registrada por el colaborador.
    $sizes = act($this->employee, 'PUT', '/me/sizes', ['sizes' => [['size_scale' => 'calzado', 'size_value' => '42']]]);
    $this->assertMatchesOpenApi($sizes, 'put', '/me/sizes', 200);
    $badSize = act($this->employee, 'PUT', '/me/sizes', ['sizes' => [['size_scale' => 'sombrero', 'size_value' => 'M']]]);
    $this->assertMatchesOpenApi($badSize, 'put', '/me/sizes', 422);

    $delivery = act($this->sst, 'POST', '/ppe-deliveries', ['employment_id' => $this->emp, 'delivered_on' => '2026-12-11', 'items' => [
        ['ppe_item_id' => $helmet->json('data.id'), 'quantity' => 1], ['ppe_item_id' => $boots->json('data.id'), 'quantity' => 1]]]);
    $this->assertMatchesOpenApi($delivery, 'post', '/ppe-deliveries', 201);
    $did = (string) $delivery->json('data.id');
    $items = collect($delivery->json('data.items'))->keyBy('item_name');
    expect($items['Botas']['size_value'])->toBe('42')->and($items['Botas']['expires_on'])->toBe('2027-06-09')->and($items['Casco']['expires_on'])->toBe('2027-12-11');
    TenancyScope::runAs(ACT_TENANT, fn () => expect(DB::table('hr_tasks')->where('subject_type', 'ppe_kit')->where('related_employment_id', $this->emp)->value('status'))->toBe('done'));

    // Firma en kiosko: el documento debe ser el del colaborador.
    $wrongDoc = act($this->sst, 'POST', '/ppe-deliveries/'.$did.'/sign', ['channel' => 'kiosk', 'full_name' => 'Juan Prueba', 'document_number' => '99999999']);
    $this->assertMatchesOpenApi($wrongDoc, 'post', '/ppe-deliveries/{id}/sign', 422);
    $kiosk = act($this->sst, 'POST', '/ppe-deliveries/'.$did.'/sign', ['channel' => 'kiosk', 'full_name' => 'Juan Prueba', 'document_number' => '45678912']);
    $this->assertMatchesOpenApi($kiosk, 'post', '/ppe-deliveries/{id}/sign', 200);
    expect($kiosk->json('data.status'))->toBe('signed')->and($kiosk->json('data.signature_channel'))->toBe('kiosk');
    $again = act($this->employee, 'POST', '/ppe-deliveries/'.$did.'/sign', ['channel' => 'web', 'full_name' => 'Juan Prueba']);
    $this->assertMatchesOpenApi($again, 'post', '/ppe-deliveries/{id}/sign', 409);

    // RN-ACT-06 · Reposición: 15 días antes del vencimiento de las botas se crea la tarea (una sola).
    $this->travelTo(CarbonImmutable::parse('2027-05-26 07:00:00'));
    $expiring = act($this->sst, 'GET', '/ppe-expiring');
    $this->assertMatchesOpenApi($expiring, 'get', '/ppe-expiring', 200);
    expect(collect($expiring->json('data'))->pluck('item_name')->all())->toBe(['Botas']);
    TenancyScope::runAs(ACT_TENANT, function (): void {
        expect(app(Ppe::class)->sweepExpiring())->toBe(1)->and(app(Ppe::class)->sweepExpiring())->toBe(0);
    });

    $own = act($this->employee, 'GET', '/me/ppe-deliveries');
    $this->assertMatchesOpenApi($own, 'get', '/me/ppe-deliveries', 200);
    expect(act($this->outsider, 'GET', '/ppe-deliveries/'.$did)->status())->toBe(404)
        ->and(act($this->outsider, 'GET', '/employments/'.$this->emp.'/sizes')->status())->toBe(404);
});

test('ACT-6 · pedido consolidado de uniformes por prenda y talla', function (): void {
    $shirt = act($this->sst, 'POST', '/ppe-items', ['code' => 'POLO', 'name' => 'Polo', 'kind' => 'uniform', 'size_scale' => 'prenda', 'useful_life_days' => 180]);
    act($this->sst, 'POST', '/ppe-requirements', ['ppe_item_id' => $shirt->json('data.id'), 'job_profile_id' => $this->profile, 'quantity' => 3]);
    act($this->employee, 'PUT', '/me/sizes', ['sizes' => [['size_scale' => 'prenda', 'size_value' => 'M']]]);
    $order = act($this->sst, 'GET', '/uniform-orders');
    $this->assertMatchesOpenApi($order, 'get', '/uniform-orders', 200);
    // Juan y Marta comparten el puesto; solo Juan registró su talla.
    expect($order->json('data.summary'))->toHaveCount(2)->and(collect($order->json('data.lines'))->where('missing_size', true)->count())->toBe(1)
        ->and(collect($order->json('data.summary'))->firstWhere('size_value', 'M')['quantity'])->toBe(3);
    expect(act($this->employee, 'GET', '/uniform-orders')->status())->toBe(403);
});
