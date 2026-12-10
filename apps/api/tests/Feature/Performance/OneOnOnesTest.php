<?php

/**
 * FBK-1 · FBK-2 · Reuniones 1:1: serie por pareja jefe-colaborador con su frecuencia, agenda compartida en la que ambos
 * agregan temas, notas (privadas de su autor), compromisos con responsable y fecha que se arrastran a la siguiente
 * reunión, avisos de compromisos vencidos y de 1:1 sin realizar, y cierre de la serie si cambia el jefe.
 */

use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;

uses(DatabaseTransactions::class);

const OOO_TENANT = 'aaaaaaaa-0f1b-4000-8000-00000000000a';
const OOO_OTHER = 'bbbbbbbb-0f1b-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2027-01-04 09:00:00'));
    Storage::fake('s3');
    TenancyScope::clear();
    F::tenant(OOO_TENANT, 'ooo-org');
    F::tenant(OOO_OTHER, 'ooo-otra');
    $this->org = F::organization(OOO_TENANT);
    $this->hr = F::user(OOO_TENANT, 'rrhh');
    $this->boss = F::user(OOO_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(OOO_TENANT, 'empleado', $this->org['person']);
    $this->other = F::user(OOO_OTHER, 'admin_empresa');
});

afterEach(fn () => TenancyScope::clear());

/** @param array<string, mixed> $body */
function ooo($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

test('FBK-1 · serie 1:1 con agenda de ambos, notas privadas solo para su autor y compromisos que pasan a la siguiente reunión', function (): void {
    // Solo el jefe vigente crea la serie; el colaborador no puede crearla para su jefe.
    $body = ['report_employment_id' => $this->org['employment'], 'cadence' => 'biweekly', 'first_meeting_at' => '2027-01-06T15:00:00Z'];
    $this->assertMatchesOpenApi(ooo($this->employee, 'POST', '/one-on-one-series', ['report_employment_id' => $this->org['bossEmployment']] + $body), 'post', '/one-on-one-series', 403);
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', '/one-on-one-series', ['cadence' => 'yearly'] + $body), 'post', '/one-on-one-series', 422);
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', '/one-on-one-series', ['cadence' => 'custom'] + $body), 'post', '/one-on-one-series', 422);
    $created = ooo($this->boss, 'POST', '/one-on-one-series', $body);
    $this->assertMatchesOpenApi($created, 'post', '/one-on-one-series', 201);
    $series = (string) $created->json('data.id');
    $meeting = (string) $created->json('data.next_meeting_id');
    expect($created->json('data'))->toMatchArray(['my_role' => 'manager', 'cadence' => 'biweekly', 'is_active' => true]);
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', '/one-on-one-series', $body), 'post', '/one-on-one-series', 409);

    // El colaborador ve la misma serie (como colaborador); RRHH no ve el contenido de 1:1 ajenos.
    $list = ooo($this->employee, 'GET', '/one-on-one-series');
    $this->assertMatchesOpenApi($list, 'get', '/one-on-one-series', 200);
    expect($list->json('data.0'))->toMatchArray(['id' => $series, 'my_role' => 'report']);
    expect(ooo($this->hr, 'GET', '/one-on-one-series')->assertOk()->json('data'))->toBe([]);
    $this->assertMatchesOpenApi(ooo($this->hr, 'GET', "/one-on-ones/{$meeting}"), 'get', '/one-on-ones/{id}', 404);

    // Ambos agregan temas antes de la reunión; la nota privada del jefe solo la ve él.
    $items = "/one-on-ones/{$meeting}/items";
    $topic = ooo($this->employee, 'POST', $items, ['kind' => 'topic', 'content' => 'Quiero hablar de mi plan de capacitación']);
    $this->assertMatchesOpenApi($topic, 'post', '/one-on-ones/{id}/items', 201);
    ooo($this->boss, 'POST', $items, ['kind' => 'topic', 'content' => 'Revisar avance del proyecto'])->assertCreated();
    ooo($this->boss, 'POST', $items, ['kind' => 'note', 'content' => 'Lo noto cansado; preguntar por la carga', 'is_private' => true])->assertCreated();
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', $items, ['kind' => 'commitment', 'content' => 'Sin fecha']), 'post', '/one-on-ones/{id}/items', 422);
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', $items, ['kind' => 'commitment', 'content' => 'De otro', 'due_on' => '2027-01-10', 'owner_employment_id' => $this->org['bossEmployment'].'x']), 'post', '/one-on-ones/{id}/items', 422);
    $commitment = ooo($this->boss, 'POST', $items, ['kind' => 'commitment', 'content' => 'Inscribirse en el curso de Excel', 'due_on' => '2027-01-15']);
    $this->assertMatchesOpenApi($commitment, 'post', '/one-on-ones/{id}/items', 201);
    expect($commitment->json('data'))->toMatchArray(['owner_employment_id' => $this->org['employment'], 'status' => 'open']);
    $commitmentId = (string) $commitment->json('data.id');

    $asEmployee = ooo($this->employee, 'GET', "/one-on-ones/{$meeting}");
    $this->assertMatchesOpenApi($asEmployee, 'get', '/one-on-ones/{id}', 200);
    expect(array_column($asEmployee->json('data.items'), 'content'))->not->toContain('Lo noto cansado; preguntar por la carga')
        ->and($asEmployee->json('data.items'))->toHaveCount(3);
    expect(array_column(ooo($this->boss, 'GET', "/one-on-ones/{$meeting}")->json('data.items'), 'content'))->toContain('Lo noto cansado; preguntar por la carga');

    // Se realiza: notas compartidas, se programa la siguiente a 14 días y el compromiso abierto aparece en su agenda.
    $this->travelTo(CarbonImmutable::parse('2027-01-06 16:00:00'));
    $done = ooo($this->boss, 'POST', "/one-on-ones/{$meeting}/complete", ['shared_notes' => 'Acordamos priorizar el proyecto.']);
    $this->assertMatchesOpenApi($done, 'post', '/one-on-ones/{id}/complete', 200);
    expect($done->json('data.status'))->toBe('held');
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', "/one-on-ones/{$meeting}/complete"), 'post', '/one-on-ones/{id}/complete', 409);
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', $items, ['kind' => 'topic', 'content' => 'Tarde']), 'post', '/one-on-ones/{id}/items', 409);
    $detail = ooo($this->employee, 'GET', "/one-on-one-series/{$series}");
    $this->assertMatchesOpenApi($detail, 'get', '/one-on-one-series/{id}', 200);
    $next = (string) $detail->json('data.next_meeting_id');
    expect($detail->json('data.next_meeting_at'))->toStartWith('2027-01-20')->and($detail->json('data.open_commitments'))->toBe(1);
    $nextView = ooo($this->employee, 'GET', "/one-on-ones/{$next}")->assertOk();
    expect(array_column($nextView->json('data.carried_commitments'), 'id'))->toBe([$commitmentId]);
    TenancyScope::runAs(OOO_TENANT, fn () => expect(DB::table('outbox_events')->where('event_type', DomainEventTypes::ONE_ON_ONE_HELD)->where('aggregate_id', $meeting)->count())->toBe(1));

    // Cancelar con motivo programa la siguiente; aislamiento y módulo apagado.
    $this->assertMatchesOpenApi(ooo($this->employee, 'POST', "/one-on-ones/{$next}/cancel", []), 'post', '/one-on-ones/{id}/cancel', 422);
    $cancel = ooo($this->employee, 'POST', "/one-on-ones/{$next}/cancel", ['reason' => 'Vacaciones']);
    $this->assertMatchesOpenApi($cancel, 'post', '/one-on-ones/{id}/cancel', 200);
    expect(ooo($this->boss, 'GET', "/one-on-one-series/{$series}")->json('data.next_meeting_at'))->toStartWith('2027-02-03');
    $this->assertMatchesOpenApi(ooo($this->other, 'GET', "/one-on-one-series/{$series}"), 'get', '/one-on-one-series/{id}', 404);
    TenancyScope::runAs(OOO_TENANT, fn () => DB::table('tenant_modules')->where('module_code', 'performance')->update(['status' => 'inactive']));
    $off = ooo($this->boss, 'GET', '/one-on-one-series');
    $this->assertMatchesOpenApi($off, 'get', '/one-on-one-series', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

test('FBK-2 · seguimiento de compromisos: cumplir o descartar, vencidos avisados una vez, 1:1 sin realizar y cierre si cambia el jefe', function (): void {
    $created = ooo($this->boss, 'POST', '/one-on-one-series', ['report_employment_id' => $this->org['employment'], 'cadence' => 'weekly', 'first_meeting_at' => '2027-01-05T15:00:00Z'])->assertCreated();
    $series = (string) $created->json('data.id');
    $meeting = (string) $created->json('data.next_meeting_id');
    $items = "/one-on-ones/{$meeting}/items";
    $a = (string) ooo($this->boss, 'POST', $items, ['kind' => 'commitment', 'content' => 'Enviar el informe de ventas', 'due_on' => '2027-01-08'])->json('data.id');
    $b = (string) ooo($this->employee, 'POST', $items, ['kind' => 'commitment', 'content' => 'Revisar su plan de carrera', 'due_on' => '2027-01-20', 'owner_employment_id' => $this->org['bossEmployment']])->json('data.id');
    $private = (string) ooo($this->boss, 'POST', $items, ['kind' => 'commitment', 'content' => 'Hablar con RRHH sobre su bono', 'due_on' => '2027-01-07', 'is_private' => true])->json('data.id');
    $topic = (string) ooo($this->boss, 'POST', $items, ['kind' => 'topic', 'content' => 'Tema suelto'])->json('data.id');

    // Mis compromisos: el colaborador ve el suyo, no el privado del jefe.
    $mine = ooo($this->employee, 'GET', '/me/one-on-one-commitments');
    $this->assertMatchesOpenApi($mine, 'get', '/me/one-on-one-commitments', 200);
    expect(array_column($mine->json('data'), 'id'))->toEqualCanonicalizing([$a, $b]);
    $this->assertMatchesOpenApi(ooo($this->employee, 'POST', "/one-on-one-items/{$private}/complete"), 'post', '/one-on-one-items/{id}/complete', 404);
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', "/one-on-one-items/{$topic}/complete"), 'post', '/one-on-one-items/{id}/complete', 409);

    // Vencidos: aviso una vez al responsable y al autor; el privado solo a su autor.
    Artisan::call('performance:one-on-ones', ['--date' => '2027-01-10']);
    Artisan::call('performance:one-on-ones', ['--date' => '2027-01-10']);
    TenancyScope::runAs(OOO_TENANT, function () use ($a, $private): void {
        $sent = fn (string $item, string $user): int => DB::table('notifications')->where('category', 'one_on_ones.commitment_overdue')->where('subject_id', $item)->where('recipient_user_id', $user)->count();
        expect($sent($a, $this->employee->id))->toBe(1)->and($sent($a, $this->boss->id))->toBe(1)
            ->and($sent($private, $this->boss->id))->toBe(1)->and($sent($private, $this->employee->id))->toBe(0);
    });
    $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00'));
    expect(collect(ooo($this->employee, 'GET', '/me/one-on-one-commitments')->json('data'))->firstWhere('id', $a)['overdue'])->toBeTrue();

    $done = ooo($this->employee, 'POST', "/one-on-one-items/{$a}/complete");
    $this->assertMatchesOpenApi($done, 'post', '/one-on-one-items/{id}/complete', 200);
    expect($done->json('data.status'))->toBe('done');
    $this->assertMatchesOpenApi(ooo($this->employee, 'POST', "/one-on-one-items/{$a}/drop"), 'post', '/one-on-one-items/{id}/drop', 409);
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', "/one-on-one-items/{$b}/drop"), 'post', '/one-on-one-items/{id}/drop', 200);
    $this->assertMatchesOpenApi(ooo($this->other, 'POST', "/one-on-one-items/{$b}/complete"), 'post', '/one-on-one-items/{id}/complete', 404);

    // RN-FBK-06: semanal + 3 días de tolerancia sin reunión realizada → recordatorio a ambos, una vez.
    Artisan::call('performance:one-on-ones', ['--date' => '2027-01-14']);
    Artisan::call('performance:one-on-ones', ['--date' => '2027-01-15']);
    Artisan::call('performance:one-on-ones', ['--date' => '2027-01-16']);
    TenancyScope::runAs(OOO_TENANT, function () use ($series): void {
        $sent = fn (string $user): int => DB::table('notifications')->where('category', 'one_on_ones.reminder')->where('subject_id', $series)->where('recipient_user_id', $user)->count();
        expect($sent($this->boss->id))->toBe(1)->and($sent($this->employee->id))->toBe(1);
    });

    // RN-FBK-04: cambia el jefe → la serie se cierra sola y sus reuniones programadas se cancelan.
    TenancyScope::runAs(OOO_TENANT, fn () => DB::table('employment_assignments')->where('employment_id', $this->org['employment'])->update(['manager_employment_id' => null]));
    app('auth')->forgetGuards(); // la tarea diaria corre sin sesión de usuario
    Artisan::call('performance:one-on-ones', ['--date' => '2027-01-17']);
    $closed = ooo($this->employee, 'GET', "/one-on-one-series/{$series}")->assertOk();
    expect($closed->json('data'))->toMatchArray(['is_active' => false, 'next_meeting_id' => null, 'allowed_actions' => []]);
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', "/one-on-one-series/{$series}/close", ['reason' => 'Otra vez']), 'post', '/one-on-one-series/{id}/close', 409);
});

test('FBK-1 · cerrar la serie a mano con motivo', function (): void {
    $series = (string) ooo($this->boss, 'POST', '/one-on-one-series', ['report_employment_id' => $this->org['employment'], 'cadence' => 'monthly', 'first_meeting_at' => '2027-01-05T15:00:00Z'])->json('data.id');
    $this->assertMatchesOpenApi(ooo($this->boss, 'POST', "/one-on-one-series/{$series}/close", []), 'post', '/one-on-one-series/{id}/close', 422);
    $closed = ooo($this->boss, 'POST', "/one-on-one-series/{$series}/close", ['reason' => 'Cambio de área']);
    $this->assertMatchesOpenApi($closed, 'post', '/one-on-one-series/{id}/close', 200);
    expect($closed->json('data'))->toMatchArray(['is_active' => false, 'closed_reason' => 'Cambio de área']);
    // Reabrir es crear la serie de nuevo para la misma pareja.
    ooo($this->boss, 'POST', '/one-on-one-series', ['report_employment_id' => $this->org['employment'], 'cadence' => 'weekly', 'first_meeting_at' => '2027-01-08T15:00:00Z'])->assertCreated();
});
