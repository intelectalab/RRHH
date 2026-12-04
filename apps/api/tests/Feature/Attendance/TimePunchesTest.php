<?php

/**
 * ASI-1 · Registro de marcaciones inalterable · ASI-2 · Marcación web · ASI-6 · Sincronización sin conexión ·
 * ASI-11 · Importación de marcaciones.
 *
 * Hoy (congelado): lunes 2 de marzo de 2026, 08:00 en Lima (13:00 UTC).
 */

use App\Modules\Imports\Application\ImportRunner;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const ASIP_TENANT = 'aaaaaaaa-a5a1-4000-8000-00000000000a';
const ASIP_OTHER = 'bbbbbbbb-a5a1-4000-8000-00000000000b';

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    Carbon::setTestNow('2026-03-02 13:00:00');
    Storage::fake('s3');
    config(['files.disk' => 's3']);
    TenancyScope::clear();
    F::tenant(ASIP_TENANT, 'asi-org');
    F::tenant(ASIP_OTHER, 'asi-otra');
    $this->org = F::organization(ASIP_TENANT);
    $this->admin = F::user(ASIP_TENANT, 'admin_empresa');
    $this->hr = F::user(ASIP_TENANT, 'rrhh');
    $this->boss = F::user(ASIP_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(ASIP_TENANT, 'empleado', $this->org['person']);
    $this->emp = $this->org['employment'];
});

afterEach(function (): void {
    TenancyScope::clear();
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $body
 */
function asip($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

test('ASI-2 · el colaborador marca desde la web con la hora del servidor y ve sus marcas y el tiempo trabajado', function (): void {
    $in = asip($this->employee, 'POST', '/time-punches', ['kind' => 'in', 'punched_at' => '2026-03-02T05:00:00Z']);
    $this->assertMatchesOpenApi($in, 'post', '/time-punches', 201);
    // La hora del navegador no cuenta: toma la del servidor.
    expect($in->json('data.punched_at'))->toBe('2026-03-02T13:00:00+00:00')
        ->and($in->json('data.local_time'))->toBe('08:00:00')
        ->and($in->json('data.local_date'))->toBe('2026-03-02')
        ->and($in->json('data.method'))->toBe('web')
        ->and($in->json('data.status'))->toBe('registered')
        ->and($in->json('data.employment_id'))->toBe($this->emp);

    Carbon::setTestNow('2026-03-02 17:00:00');
    asip($this->employee, 'POST', '/time-punches', ['kind' => 'break_start'])->assertCreated();
    Carbon::setTestNow('2026-03-02 18:00:00');
    asip($this->employee, 'POST', '/time-punches', ['kind' => 'break_end'])->assertCreated();
    Carbon::setTestNow('2026-03-02 19:30:00');

    $today = asip($this->employee, 'GET', '/me/attendance/today');
    $this->assertMatchesOpenApi($today, 'get', '/me/attendance/today', 200);
    // 08:00–12:00 (4 h) + 13:00–14:30 en curso (1,5 h) = 330 minutos.
    expect($today->json('data.worked_minutes'))->toBe(330)
        ->and($today->json('data.in_progress'))->toBeTrue()
        ->and($today->json('data.next_kind'))->toBe('out')
        ->and($today->json('data.punches'))->toHaveCount(3)
        ->and($today->json('data.date'))->toBe('2026-03-02');

    // Auditoría y evento por el outbox en la misma transacción.
    TenancyScope::runAs(ASIP_TENANT, function () use ($in): void {
        expect(DB::table('audit_events')->where('entity_id', $in->json('data.id'))->where('action', 'attendance.punch.recorded')->exists())->toBeTrue()
            ->and(DB::table('outbox_events')->where('aggregate_id', $in->json('data.id'))->where('event_type', 'attendance.punched.v1')->exists())->toBeTrue();
    });
});

test('ASI-2 · fuera de la red permitida la marca se registra observada, no se descarta', function (): void {
    $net = asip($this->admin, 'POST', '/attendance-networks', ['name' => 'Oficina', 'cidr' => '190.12.0.0/16', 'site_id' => $this->org['site']]);
    $this->assertMatchesOpenApi($net, 'post', '/attendance-networks', 201);
    $bad = asip($this->admin, 'POST', '/attendance-networks', ['name' => 'Mala', 'cidr' => '999.1.1.1/40']);
    $this->assertMatchesOpenApi($bad, 'post', '/attendance-networks', 422);

    // Las pruebas llegan desde 127.0.0.1: fuera de la red de la sede.
    $out = asip($this->employee, 'POST', '/time-punches', ['kind' => 'in'])->assertCreated();
    expect($out->json('data.observations'))->toBe(['outside_network'])
        ->and($out->json('data.status'))->toBe('with_incident');
    expect(asip($this->employee, 'GET', '/me/attendance/today')->json('data.inside_network'))->toBeFalse();

    // Con la red local permitida, la siguiente marca entra limpia.
    $upd = asip($this->admin, 'PATCH', '/attendance-networks/'.$net->json('data.id'), ['cidr' => '127.0.0.0/8']);
    $this->assertMatchesOpenApi($upd, 'patch', '/attendance-networks/{id}', 200);
    Carbon::setTestNow('2026-03-02 22:00:00');
    expect(asip($this->employee, 'POST', '/time-punches', ['kind' => 'out'])->json('data.observations'))->toBe([]);

    // Método no habilitado por la política: también queda observada.
    TenancyScope::runAs(ASIP_TENANT, fn () => app(ParameterResolver::class)->set('asistencia.metodos_permitidos', ['app'], 'organization', null, '2026-01-01', 'prueba'));
    Carbon::setTestNow('2026-03-02 23:00:00');
    expect(asip($this->employee, 'POST', '/time-punches', ['kind' => 'in'])->json('data.observations'))->toBe(['method_not_allowed']);
});

test('ASI-1 · RN-ASI-14 · una segunda marca del mismo tipo dentro de la ventana queda duplicada y no cuenta', function (): void {
    asip($this->employee, 'POST', '/time-punches', ['kind' => 'in'])->assertCreated();
    Carbon::setTestNow('2026-03-02 13:00:30');
    $dup = asip($this->employee, 'POST', '/time-punches', ['kind' => 'in'])->assertCreated();
    expect($dup->json('data.is_duplicate'))->toBeTrue()->and($dup->json('data.status'))->toBe('duplicate');
    Carbon::setTestNow('2026-03-02 14:00:00');
    expect(asip($this->employee, 'GET', '/me/attendance/today')->json('data.worked_minutes'))->toBe(60);

    // Repetir con el mismo client_id devuelve la misma marca (idempotente).
    $a = asip($this->employee, 'POST', '/time-punches', ['kind' => 'out', 'client_id' => 'web-1'])->assertCreated();
    $b = asip($this->employee, 'POST', '/time-punches', ['kind' => 'out', 'client_id' => 'web-1'])->assertCreated();
    expect($b->json('data.id'))->toBe($a->json('data.id'));
});

test('ASI-1 · la marca es inalterable: no hay ruta de edición y la base rechaza UPDATE y DELETE', function (): void {
    $id = (string) asip($this->employee, 'POST', '/time-punches', ['kind' => 'in'])->json('data.id');
    asip($this->admin, 'PATCH', "/time-punches/{$id}", ['kind' => 'out'])->assertStatus(405);
    asip($this->admin, 'DELETE', "/time-punches/{$id}")->assertStatus(405);

    TenancyScope::runAs(ASIP_TENANT, function () use ($id): void {
        foreach (["UPDATE attendance_punches SET kind = 'out' WHERE id = ?", 'DELETE FROM attendance_punches WHERE id = ?'] as $sql) {
            $failed = false;
            try {
                DB::transaction(fn () => DB::statement($sql, [$id]));
            } catch (QueryException) {
                $failed = true;
            }
            expect($failed)->toBeTrue();
        }
        expect(DB::table('attendance_punches')->where('id', $id)->value('kind'))->toBe('in');
    });
});

test('ASI-1 · RRHH corrige y anula con otra marca enlazada; la original se conserva con autor y motivo', function (): void {
    $id = (string) asip($this->employee, 'POST', '/time-punches', ['kind' => 'in'])->json('data.id');

    $fix = asip($this->hr, 'POST', "/time-punches/{$id}/correct", ['punched_at' => '2026-03-02T12:55:00Z', 'reason' => 'Marcó tarde por caída del sistema']);
    $this->assertMatchesOpenApi($fix, 'post', '/time-punches/{id}/correct', 201);
    expect($fix->json('data.entry_type'))->toBe('correction')
        ->and($fix->json('data.corrects_punch_id'))->toBe($id)
        ->and($fix->json('data.correction_reason'))->toBe('Marcó tarde por caída del sistema')
        ->and($fix->json('data.registered_by_user_id'))->toBe((string) $this->hr->id)
        ->and($fix->json('data.history'))->toHaveCount(2)
        ->and($fix->json('data.employer_tax_id'))->toBe($this->org['ruc']);

    $original = asip($this->hr, 'GET', "/time-punches/{$id}");
    $this->assertMatchesOpenApi($original, 'get', '/time-punches/{id}', 200);
    expect($original->json('data.status'))->toBe('replaced')
        ->and($original->json('data.punched_at'))->toBe('2026-03-02T13:00:00+00:00')
        ->and($original->json('data.employee_name'))->toBe('Juan Prueba');

    // Corregir otra vez la original (ya reemplazada) → 409; la corrección sí se anula.
    $again = asip($this->hr, 'POST', "/time-punches/{$id}/correct", ['kind' => 'out', 'reason' => 'otra vez']);
    $this->assertMatchesOpenApi($again, 'post', '/time-punches/{id}/correct', 409);
    expect($again->json('error.code'))->toBe('invalid_transition');
    $annul = asip($this->hr, 'POST', '/time-punches/'.$fix->json('data.id').'/correct', ['annul' => true, 'reason' => 'No vino']);
    $annul->assertCreated();
    expect($annul->json('data.entry_type'))->toBe('annulment');
    asip($this->hr, 'POST', '/time-punches/'.$annul->json('data.id').'/correct', ['annul' => true, 'reason' => 'Duplicado'])->assertStatus(409);

    // Ya no cuenta ninguna versión.
    Carbon::setTestNow('2026-03-02 15:00:00');
    expect(asip($this->employee, 'GET', '/me/attendance/today')->json('data.worked_minutes'))->toBe(0);

    TenancyScope::runAs(ASIP_TENANT, function () use ($fix): void {
        $audit = DB::table('audit_events')->where('entity_id', $fix->json('data.id'))->where('action', 'attendance.punch.corrected')->first();
        expect($audit)->not->toBeNull()->and($audit->reason)->toBe('Marcó tarde por caída del sistema');
    });

    // Sin motivo: 422.
    $id2 = (string) asip($this->employee, 'POST', '/time-punches', ['kind' => 'out'])->json('data.id');
    $this->assertMatchesOpenApi(asip($this->hr, 'POST', "/time-punches/{$id2}/correct", ['kind' => 'in']), 'post', '/time-punches/{id}/correct', 422);
});

test('ASI-1 · alcance, permisos, módulo y aislamiento', function (): void {
    $id = (string) asip($this->employee, 'POST', '/time-punches', ['kind' => 'in'])->json('data.id');
    $mine = asip($this->employee, 'GET', '/time-punches');
    $this->assertMatchesOpenApi($mine, 'get', '/time-punches', 200);
    expect($mine->json('meta.total'))->toBe(1);
    // El jefe ve la marca de su equipo; RRHH, la de toda la organización.
    expect(asip($this->boss, 'GET', '/time-punches')->json('meta.total'))->toBe(1)
        ->and(asip($this->hr, 'GET', '/time-punches?filter[from]=2026-03-02&filter[to]=2026-03-02')->json('meta.total'))->toBe(1)
        ->and(asip($this->hr, 'GET', '/time-punches?q=juan')->json('meta.total'))->toBe(1);
    asip($this->hr, 'GET', '/time-punches?filter[method]=paloma')->assertStatus(400);

    // El colaborador no corrige: 403. Un colega fuera del alcance: 404.
    $forbidden = asip($this->employee, 'POST', "/time-punches/{$id}/correct", ['kind' => 'out', 'reason' => 'yo']);
    $this->assertMatchesOpenApi($forbidden, 'post', '/time-punches/{id}/correct', 403);
    $boss = asip($this->boss, 'GET', '/time-punches/'.$id);
    $boss->assertOk();
    $bossOwn = (string) asip($this->boss, 'POST', '/time-punches', ['kind' => 'in'])->json('data.id');
    asip($this->employee, 'GET', "/time-punches/{$bossOwn}")->assertNotFound();

    // Otra organización: 404.
    $foreign = F::user(ASIP_OTHER, 'admin_empresa');
    $missing = asip($foreign, 'GET', "/time-punches/{$id}");
    $this->assertMatchesOpenApi($missing, 'get', '/time-punches/{id}', 404);
    asip($foreign, 'POST', "/time-punches/{$id}/correct", ['kind' => 'out', 'reason' => 'x'])->assertNotFound();

    // Sin relación laboral (administrador sin persona): 422. Datos inválidos: 422.
    $this->assertMatchesOpenApi(asip($this->admin, 'POST', '/time-punches', ['kind' => 'in']), 'post', '/time-punches', 422);
    $this->assertMatchesOpenApi(asip($this->employee, 'POST', '/time-punches', ['kind' => 'llegada']), 'post', '/time-punches', 422);

    IdentityFixtures::disableModule(ASIP_TENANT, 'attendance');
    $off = asip($this->employee, 'POST', '/time-punches', ['kind' => 'out']);
    $this->assertMatchesOpenApi($off, 'post', '/time-punches', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});

test('ASI-6 · la sincronización sin conexión conserva la hora del dispositivo, no duplica y observa el desfase de reloj', function (): void {
    $body = ['device_now' => '2026-03-02T13:00:20Z', 'punches' => [
        ['client_id' => 'dev-1', 'kind' => 'in', 'recorded_at' => '2026-03-02T12:58:00Z'],
        ['client_id' => 'dev-2', 'kind' => 'break_start', 'recorded_at' => '2026-03-02T12:59:00Z'],
    ]];
    $sync = asip($this->employee, 'POST', '/time-punches/batch', $body);
    $this->assertMatchesOpenApi($sync, 'post', '/time-punches/batch', 200);
    expect(array_column($sync->json('data.results'), 'status'))->toBe(['recorded', 'recorded'])
        ->and($sync->json('data.results.0.punch.punched_at'))->toBe('2026-03-02T12:58:00+00:00')
        ->and($sync->json('data.results.0.punch.is_offline'))->toBeTrue()
        ->and($sync->json('data.results.0.punch.observations'))->toBe([]);

    // Repetir la sincronización no duplica.
    $again = asip($this->employee, 'POST', '/time-punches/batch', $body);
    expect(array_column($again->json('data.results'), 'status'))->toBe(['already_synced', 'already_synced']);
    TenancyScope::runAs(ASIP_TENANT, fn () => expect(DB::table('attendance_punches')->where('employment_id', $this->emp)->count())->toBe(2));

    // Reloj del dispositivo adelantado 20 minutos (tolerancia 5): la marca entra observada.
    $skew = asip($this->employee, 'POST', '/time-punches/batch', ['device_now' => '2026-03-02T13:20:00Z', 'punches' => [
        ['client_id' => 'dev-3', 'kind' => 'break_end', 'recorded_at' => '2026-03-02T13:10:00Z'],
    ]]);
    expect($skew->json('data.clock_skew'))->toBeTrue()
        ->and($skew->json('data.results.0.punch.observations'))->toBe(['clock_skew']);

    $this->assertMatchesOpenApi(asip($this->employee, 'POST', '/time-punches/batch', ['device_now' => 'x', 'punches' => []]), 'post', '/time-punches/batch', 422);
});

test('ASI-11 · importa marcas validando trabajador, fecha y solapes, con su origen; deshacer anula sin borrar', function (): void {
    asip($this->employee, 'POST', '/time-punches', ['kind' => 'in'])->assertCreated();
    $csv = implode("\n", [
        'empresa;tipo_documento;documento;fecha;hora;tipo;origen',
        $this->org['ruc'].';dni;45678912;27/02/2026;08:02;entrada;Reloj anterior',
        $this->org['ruc'].';dni;45678912;27/02/2026;17:31;salida;Reloj anterior',
        $this->org['ruc'].';dni;99999999;27/02/2026;08:00;entrada;Reloj anterior',
        $this->org['ruc'].';dni;45678912;31/02/2026;08:00;entrada;Reloj anterior',
        $this->org['ruc'].';dni;45678912;02/03/2026;08:00;entrada;Reloj anterior',
        $this->org['ruc'].';dni;45678912;10/03/2026;08:00;entrada;Reloj anterior',
    ])."\n";
    $up = asip($this->admin, 'POST', '/imports', ['entity' => 'attendance', 'file_name' => 'marcas.csv', 'content_base64' => base64_encode($csv)])->assertCreated();
    $job = (string) $up->json('data.id');
    asip($this->admin, 'POST', "/imports/{$job}/map", ['mapping' => $up->json('data.suggested_mapping')])->assertOk();
    $validated = asip($this->admin, 'POST', "/imports/{$job}/validate")->assertOk();
    expect($validated->json('data.valid_rows'))->toBe(2)->and($validated->json('data.error_rows'))->toBe(4);
    $rows = collect(asip($this->admin, 'GET', "/imports/{$job}/rows?filter[status]=invalid")->json('data'))->sortBy('row_number');
    expect($rows->map(fn ($r) => $r['errors'][0]['code'])->values()->all())->toBe(['not_found', 'invalid', 'overlap', 'future']);

    asip($this->admin, 'POST', "/imports/{$job}/execute", ['confirm' => true])->assertOk();
    TenancyScope::runAs(ASIP_TENANT, fn () => app(ImportRunner::class)->run($job));
    $list = asip($this->hr, 'GET', '/time-punches?filter[method]=import')->json('data');
    expect($list)->toHaveCount(2)
        ->and($list[0]['source_ref'])->toBe("import:{$job}:Reloj anterior")
        ->and($list[1]['local_time'])->toBe('08:02:00');

    // Deshacer: las marcas importadas quedan anuladas por otra fila, no se borran.
    asip($this->admin, 'POST', "/imports/{$job}/revert")->assertOk();
    TenancyScope::runAs(ASIP_TENANT, fn () => app(ImportRunner::class)->run($job));
    TenancyScope::runAs(ASIP_TENANT, function () use ($job): void {
        $imported = DB::table('attendance_punches')->where('source_ref', "import:{$job}:Reloj anterior")->where('entry_type', 'original')->pluck('id');
        expect($imported)->toHaveCount(2)
            ->and(DB::table('attendance_punches')->whereIn('corrects_punch_id', $imported)->where('entry_type', 'annulment')->count())->toBe(2);
    });
    expect(asip($this->hr, 'GET', '/time-punches?filter[method]=import&filter[status]=replaced')->json('meta.total'))->toBe(2);
});
