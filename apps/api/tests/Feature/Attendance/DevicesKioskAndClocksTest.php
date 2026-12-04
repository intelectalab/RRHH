<?php

/**
 * ASI-4 · Kiosko con QR y PIN · ASI-7 · Conectores abiertos a relojes biométricos.
 *
 * Hoy (congelado): lunes 2 de marzo de 2026, 08:00 en Lima (13:00 UTC).
 */

use App\Shared\Tenancy\TenancyScope;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const ASID_TENANT = 'aaaaaaaa-a5a4-4000-8000-00000000000a';
const ASID_OTHER = 'bbbbbbbb-a5a4-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    Carbon::setTestNow('2026-03-02 13:00:00');
    Storage::fake('s3');
    config(['files.disk' => 's3']);
    TenancyScope::clear();
    F::tenant(ASID_TENANT, 'asid-org');
    F::tenant(ASID_OTHER, 'asid-otra');
    $this->org = F::organization(ASID_TENANT);
    $this->admin = F::user(ASID_TENANT, 'admin_empresa');
    $this->hr = F::user(ASID_TENANT, 'rrhh');
    $this->employee = F::user(ASID_TENANT, 'empleado', $this->org['person']);
    $this->emp = $this->org['employment'];
});

afterEach(function (): void {
    TenancyScope::clear();
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $body
 */
function asid($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array{id: string, token: string}
 */
function asidDevice(array $extra = []): array
{
    $r = asid(test()->admin, 'POST', '/punch-devices', $extra + ['code' => 'K-LIM-1', 'name' => 'Kiosko Lima', 'kind' => 'kiosk', 'site_id' => test()->org['site']]);
    $r->assertCreated();

    return ['id' => (string) $r->json('data.id'), 'token' => (string) $r->json('data.device_token')];
}

test('ASI-4 · el kiosko se registra como dispositivo de una sede; la credencial viaja una vez y solo se guarda su hash', function (): void {
    $created = asid($this->admin, 'POST', '/punch-devices', ['code' => 'K-LIM-1', 'name' => 'Kiosko Lima', 'kind' => 'kiosk', 'site_id' => $this->org['site']]);
    $this->assertMatchesOpenApi($created, 'post', '/punch-devices', 201);
    $id = (string) $created->json('data.id');
    $token = (string) $created->json('data.device_token');
    expect($token)->toStartWith('gdt_')->and($created->json('data.site_name'))->toBe('Sede Lima');
    TenancyScope::runAs(ASID_TENANT, fn () => expect(DB::table('attendance_devices')->where('id', $id)->value('device_token_hash'))->toBe(hash('sha256', $token)));

    $shown = asid($this->hr, 'GET', "/punch-devices/{$id}");
    $this->assertMatchesOpenApi($shown, 'get', '/punch-devices/{id}', 200);
    expect($shown->json('data'))->not->toHaveKey('device_token');
    $this->assertMatchesOpenApi(asid($this->hr, 'GET', '/punch-devices'), 'get', '/punch-devices', 200);
    $this->assertMatchesOpenApi(asid($this->admin, 'PATCH', "/punch-devices/{$id}", ['name' => 'Kiosko recepción']), 'patch', '/punch-devices/{id}', 200);
    $this->assertMatchesOpenApi(asid($this->admin, 'POST', '/punch-devices', ['code' => 'K-LIM-1', 'name' => 'Otro', 'kind' => 'kiosk']), 'post', '/punch-devices', 409);
    $this->assertMatchesOpenApi(asid($this->admin, 'POST', '/punch-devices', ['code' => 'X', 'name' => 'Otro', 'kind' => 'reloj']), 'post', '/punch-devices', 422);

    // El kiosko solo muestra su configuración y la hora del servidor.
    $kiosk = F::device(ASID_TENANT, $token, 'GET', "/kiosk/{$id}");
    $this->assertMatchesOpenApi($kiosk, 'get', '/kiosk/{device_id}', 200);
    expect($kiosk->json('data.name'))->toBe('Kiosko recepción');
    $this->assertMatchesOpenApi(F::device(ASID_TENANT, 'gdt_falso', 'GET', "/kiosk/{$id}"), 'get', '/kiosk/{device_id}', 401);

    // Rotar la credencial invalida la anterior.
    $rot = asid($this->admin, 'POST', "/punch-devices/{$id}/rotate-token");
    $this->assertMatchesOpenApi($rot, 'post', '/punch-devices/{id}/rotate-token', 200);
    F::device(ASID_TENANT, $token, 'GET', "/kiosk/{$id}")->assertStatus(401);
    F::device(ASID_TENANT, (string) $rot->json('data.device_token'), 'GET', "/kiosk/{$id}")->assertOk();

    // Deshabilitar es una acción; repetirla → 409; deshabilitado, el kiosko no marca (403).
    $off = asid($this->admin, 'POST', "/punch-devices/{$id}/disable", ['reason' => 'Mantenimiento']);
    $this->assertMatchesOpenApi($off, 'post', '/punch-devices/{id}/disable', 200);
    expect($off->json('data.status'))->toBe('inactive');
    $this->assertMatchesOpenApi(asid($this->admin, 'POST', "/punch-devices/{$id}/disable"), 'post', '/punch-devices/{id}/disable', 409);
    $blocked = F::device(ASID_TENANT, (string) $rot->json('data.device_token'), 'POST', "/kiosk/{$id}/punches", ['qr_token' => 'x']);
    $this->assertMatchesOpenApi($blocked, 'post', '/kiosk/{device_id}/punches', 403);
    $this->assertMatchesOpenApi(asid($this->admin, 'POST', "/punch-devices/{$id}/enable"), 'post', '/punch-devices/{id}/enable', 200);

    // El colaborador no administra dispositivos; otra organización no los ve.
    $this->assertMatchesOpenApi(asid($this->employee, 'GET', '/punch-devices'), 'get', '/punch-devices', 403);
    asid(F::user(ASID_OTHER, 'admin_empresa'), 'GET', "/punch-devices/{$id}")->assertNotFound();
    F::device(ASID_OTHER, (string) $rot->json('data.device_token'), 'GET', "/kiosk/{$id}")->assertNotFound();
});

test('ASI-4 · con QR personal: caduca y no se puede reutilizar como captura de pantalla', function (): void {
    $device = asidDevice();
    $qr = asid($this->employee, 'GET', '/me/attendance/qr');
    $this->assertMatchesOpenApi($qr, 'get', '/me/attendance/qr', 200);
    expect($qr->json('data.ttl_seconds'))->toBe(30);

    $punch = F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['qr_token' => $qr->json('data.token')]);
    $this->assertMatchesOpenApi($punch, 'post', '/kiosk/{device_id}/punches', 201);
    // Confirmación mínima: nombre de pila, tipo (se alterna) y hora local; nada más.
    expect(array_keys($punch->json('data')))->toBe(['first_name', 'kind', 'local_time', 'observed'])
        ->and($punch->json('data.first_name'))->toBe('Juan')
        ->and($punch->json('data.kind'))->toBe('in')
        ->and($punch->json('data.local_time'))->toBe('08:00');

    // Reusar el mismo QR (captura de pantalla): rechazado.
    $reuse = F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['qr_token' => $qr->json('data.token')]);
    $this->assertMatchesOpenApi($reuse, 'post', '/kiosk/{device_id}/punches', 422);
    expect($reuse->json('error.code'))->toBe('credential_used');

    // Un QR vencido tampoco sirve.
    $old = asid($this->employee, 'GET', '/me/attendance/qr')->json('data.token');
    Carbon::setTestNow('2026-03-02 13:01:00');
    expect(F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['qr_token' => $old])->json('error.code'))->toBe('credential_expired');
    // Ni uno alterado.
    expect(F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['qr_token' => $old.'x'])->json('error.code'))->toBe('invalid_credential');

    // La siguiente marca con un QR nuevo es la salida.
    Carbon::setTestNow('2026-03-02 22:00:00');
    $out = F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['qr_token' => asid($this->employee, 'GET', '/me/attendance/qr')->json('data.token')]);
    expect($out->json('data.kind'))->toBe('out');
    $list = asid($this->hr, 'GET', '/time-punches?filter[method]=qr')->json('data');
    expect($list)->toHaveCount(2)->and($list[0]['device_id'])->toBe($device['id'])->and($list[0]['site_id'])->toBe($this->org['site']);
});

test('ASI-4 · con documento y PIN: el PIN se guarda con hash y se bloquea tras intentos fallidos', function (): void {
    $device = asidDevice();
    $set = asid($this->employee, 'PUT', '/me/attendance/pin', ['pin' => '4821', 'pin_confirmation' => '4821']);
    $this->assertMatchesOpenApi($set, 'put', '/me/attendance/pin', 200);
    $this->assertMatchesOpenApi(asid($this->employee, 'PUT', '/me/attendance/pin', ['pin' => '12', 'pin_confirmation' => '12']), 'put', '/me/attendance/pin', 422);
    TenancyScope::runAs(ASID_TENANT, function (): void {
        $hash = (string) DB::table('attendance_pins')->where('employment_id', $this->emp)->value('pin_hash');
        expect($hash)->not->toContain('4821')->and(password_verify('4821', $hash))->toBeTrue();
    });

    $ok = F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['document_number' => '45678912', 'pin' => '4821', 'kind' => 'in']);
    $ok->assertCreated();
    expect($ok->json('data.first_name'))->toBe('Juan');

    // Cinco intentos fallidos (parámetro asistencia.pin_intentos_maximos) bloquean el PIN; ni el correcto pasa.
    for ($i = 1; $i <= 4; $i++) {
        expect(F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['document_number' => '45678912', 'pin' => '0000'])->json('error.code'))->toBe('invalid_credential');
    }
    $locked = F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['document_number' => '45678912', 'pin' => '0000']);
    $this->assertMatchesOpenApi($locked, 'post', '/kiosk/{device_id}/punches', 409);
    expect($locked->json('error.code'))->toBe('pin_locked');
    expect(F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['document_number' => '45678912', 'pin' => '4821'])->json('error.code'))->toBe('pin_locked');

    // Pasados 15 minutos (asistencia.pin_bloqueo_minutos), vuelve a funcionar.
    Carbon::setTestNow('2026-03-02 13:16:00');
    F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['document_number' => '45678912', 'pin' => '4821', 'kind' => 'out'])->assertCreated();

    // Un documento desconocido responde igual que un PIN errado (no revela si existe).
    expect(F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", ['document_number' => '11111111', 'pin' => '4821'])->json('error.code'))->toBe('invalid_credential');
    $this->assertMatchesOpenApi(F::device(ASID_TENANT, $device['token'], 'POST', "/kiosk/{$device['id']}/punches", []), 'post', '/kiosk/{device_id}/punches', 422);

    IdentityFixtures::disableModule(ASID_TENANT, 'attendance');
    expect(F::device(ASID_TENANT, $device['token'], 'GET', "/kiosk/{$device['id']}")->json('error.code'))->toBe('module_not_enabled');
});

test('ASI-7 · las marcas de un reloj entran por API o por archivo con el mismo resultado y sin duplicar', function (): void {
    $device = asidDevice(['code' => 'ZK-01', 'name' => 'Reloj planta', 'kind' => 'biometric_clock', 'connector' => 'zk_attlog']);
    $map = asid($this->admin, 'POST', "/punch-devices/{$device['id']}/user-maps", ['device_user_id' => '15', 'employment_id' => $this->emp]);
    $this->assertMatchesOpenApi($map, 'post', '/punch-devices/{id}/user-maps', 200);
    $this->assertMatchesOpenApi(asid($this->hr, 'GET', "/punch-devices/{$device['id']}/user-maps"), 'get', '/punch-devices/{id}/user-maps', 200);

    // Por API: hora local del reloj (Lima) sin zona; sin tipo, se alterna.
    $api = F::device(ASID_TENANT, $device['token'], 'POST', "/integrations/biometric/{$device['id']}/punches", ['punches' => [
        ['device_user_id' => '15', 'punched_at' => '2026-03-02 07:58:10'],
        ['device_user_id' => '15', 'punched_at' => '2026-03-02T12:01:00-05:00', 'kind' => 'break_start'],
        ['device_user_id' => '77', 'punched_at' => '2026-03-02 08:03:00'],
        ['device_user_id' => '15', 'punched_at' => 'ayer'],
    ]]);
    $this->assertMatchesOpenApi($api, 'post', '/integrations/biometric/{device_id}/punches', 200);
    expect($api->json('data'))->toMatchArray(['received' => 4, 'recorded' => 2, 'already_received' => 0, 'unmatched' => 1])
        ->and($api->json('data.rejected'))->toBe([['line' => 4, 'error' => 'invalid_value']]);

    // El archivo del reloj con las mismas marcas (más una nueva) no duplica.
    $file = UploadedFile::fake()->createWithContent('attlog.dat', "15\t2026-03-02 07:58:10\t1\t0\t1\t0\n15\t2026-03-02 12:01:00\t1\t2\t1\t0\n15\t2026-03-02 12:59:30\t1\t3\t1\t0\nbasura\n");
    $up = asid($this->hr, 'POST', "/punch-devices/{$device['id']}/punch-file", ['file' => $file]);
    $this->assertMatchesOpenApi($up, 'post', '/punch-devices/{id}/punch-file', 200);
    expect($up->json('data'))->toMatchArray(['received' => 4, 'recorded' => 1, 'already_received' => 2, 'unmatched' => 0])
        ->and($up->json('data.rejected.0.error'))->toBe('invalid_line');

    $punches = collect(asid($this->hr, 'GET', '/time-punches?filter[method]=biometric')->json('data'))->sortBy('punched_at')->values();
    expect($punches->pluck('kind')->all())->toBe(['in', 'break_start', 'break_end'])
        ->and($punches[0]['punched_at'])->toBe('2026-03-02T12:58:10+00:00')
        ->and($punches[0]['source_ref'])->toBe('api:ZK-01')
        ->and($punches[2]['source_ref'])->toBe('file:ZK-01:attlog.dat');

    // Credencial de otro dispositivo o ninguna: 401. Reloj de otra organización: 404.
    $this->assertMatchesOpenApi(F::device(ASID_TENANT, 'gdt_x', 'POST', "/integrations/biometric/{$device['id']}/punches", ['punches' => []]), 'post', '/integrations/biometric/{device_id}/punches', 401);
    $this->assertMatchesOpenApi(F::device(ASID_OTHER, $device['token'], 'POST', "/integrations/biometric/{$device['id']}/punches", ['punches' => []]), 'post', '/integrations/biometric/{device_id}/punches', 404);
    $this->assertMatchesOpenApi(F::device(ASID_TENANT, $device['token'], 'POST', "/integrations/biometric/{$device['id']}/punches", ['punches' => []]), 'post', '/integrations/biometric/{device_id}/punches', 422);
});

test('ASI-7 · las marcas de identificadores sin mapear quedan en una bandeja para resolver o descartar', function (): void {
    $device = asidDevice(['code' => 'CSV-1', 'name' => 'Conector', 'kind' => 'api', 'connector' => 'generic_csv']);
    $csv = UploadedFile::fake()->createWithContent('marcas.csv', "device_user_id;punched_at;kind\n900;2026-03-02 08:00;entrada\n900;2026-03-02 17:00;salida\n901;2026-03-02 08:10;entrada\n");
    $r = F::device(ASID_TENANT, $device['token'], 'POST', "/integrations/biometric/{$device['id']}/punches", [], $csv);
    $r->assertOk();
    expect($r->json('data.unmatched'))->toBe(3);

    $tray = asid($this->hr, 'GET', '/attendance-unmatched-punches');
    $this->assertMatchesOpenApi($tray, 'get', '/attendance-unmatched-punches', 200);
    expect($tray->json('meta.total'))->toBe(3);
    $first = collect($tray->json('data'))->firstWhere('device_user_id', '900');
    $other = collect($tray->json('data'))->firstWhere('device_user_id', '901');

    // Resolver recordando el mapeo resuelve las demás del mismo identificador.
    $res = asid($this->hr, 'POST', "/attendance-unmatched-punches/{$first['id']}/resolve", ['employment_id' => $this->emp, 'remember' => true]);
    $this->assertMatchesOpenApi($res, 'post', '/attendance-unmatched-punches/{id}/resolve', 200);
    expect($res->json('data.resolved'))->toBe(2);
    $again = asid($this->hr, 'POST', "/attendance-unmatched-punches/{$first['id']}/resolve", ['employment_id' => $this->emp]);
    $this->assertMatchesOpenApi($again, 'post', '/attendance-unmatched-punches/{id}/resolve', 409);
    expect(collect(asid($this->hr, 'GET', '/time-punches?filter[method]=api')->json('data'))->pluck('kind')->sort()->values()->all())->toBe(['in', 'out']);
    // Las próximas marcas del 900 ya entran mapeadas.
    $next = F::device(ASID_TENANT, $device['token'], 'POST', "/integrations/biometric/{$device['id']}/punches", ['punches' => [['device_user_id' => '900', 'punched_at' => '2026-03-01 08:00']]]);
    expect($next->json('data.recorded'))->toBe(1);

    $this->assertMatchesOpenApi(asid($this->hr, 'POST', "/attendance-unmatched-punches/{$other['id']}/resolve", []), 'post', '/attendance-unmatched-punches/{id}/resolve', 422);
    $discard = asid($this->hr, 'POST', "/attendance-unmatched-punches/{$other['id']}/discard", ['reason' => 'Usuario de prueba del reloj']);
    $this->assertMatchesOpenApi($discard, 'post', '/attendance-unmatched-punches/{id}/discard', 200);
    expect(asid($this->hr, 'GET', '/attendance-unmatched-punches')->json('meta.total'))->toBe(0);

    // El colaborador no resuelve (403); otra organización no ve la bandeja (404 por id).
    $this->assertMatchesOpenApi(asid($this->employee, 'POST', "/attendance-unmatched-punches/{$other['id']}/discard"), 'post', '/attendance-unmatched-punches/{id}/discard', 403);
    asid(F::user(ASID_OTHER, 'admin_empresa'), 'POST', "/attendance-unmatched-punches/{$other['id']}/discard")->assertNotFound();
});
