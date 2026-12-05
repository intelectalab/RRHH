<?php

/**
 * ASI-3 · Marcación desde la app (PWA) con selfie y geocerca · ADR 0031 · ADR 0036 (D-16).
 *
 * Hoy (fijado con travelTo): lunes 2 de marzo de 2026, 08:00 en Lima (13:00 UTC). La sede está en la Plaza de
 * Armas de Lima (-12.046374, -77.042793) con un radio de 150 m.
 */

use App\Shared\Integrations\Fake\FakeLivenessAdapter;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AttendanceFixtures as F;
use Tests\Support\IdentityFixtures;

uses(DatabaseTransactions::class);

const APP_TENANT = 'aaaaaaaa-a5a3-4000-8000-00000000000a';
const APP_OTHER = 'bbbbbbbb-a5a3-4000-8000-00000000000b';
const APP_LAT = -12.046374;
const APP_LON = -77.042793;

beforeEach(function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Requiere PostgreSQL.');
    }
    $this->travelTo(CarbonImmutable::parse('2026-03-02 13:00:00'));
    Storage::fake('s3');
    config(['files.disk' => 's3']);
    TenancyScope::clear();
    F::tenant(APP_TENANT, 'asi-app');
    F::tenant(APP_OTHER, 'asi-app-otra');
    $this->org = F::organization(APP_TENANT);
    $this->admin = F::user(APP_TENANT, 'admin_empresa');
    $this->hr = F::user(APP_TENANT, 'rrhh');
    $this->boss = F::user(APP_TENANT, 'manager', $this->org['bossPerson']);
    $this->employee = F::user(APP_TENANT, 'empleado', $this->org['person']);
    $this->liveness = new FakeLivenessAdapter;
    app(IntegrationManager::class)->setLivenessAdapter($this->liveness);
    TenancyScope::runAs(APP_TENANT, function (): void {
        DB::table('sites')->where('id', $this->org['site'])->update(['latitude' => APP_LAT, 'longitude' => APP_LON, 'geofence_radius_m' => 150]);
        app(ParameterResolver::class)->set('asistencia.exigir_geocerca', true, 'organization', null, '2026-01-01', 'prueba');
    });
});

/**
 * @param  array<string, mixed>  $body
 */
function appc($user, string $method, string $path, array $body = []): TestResponse
{
    return F::call($user, (string) $user->tenant_id, $method, $path, $body);
}

function appParam(string $code, mixed $value): void
{
    TenancyScope::runAs(APP_TENANT, fn () => app(ParameterResolver::class)->set($code, $value, 'organization', null, '2026-01-01', 'prueba'));
}

function appSelfie(): string
{
    // PNG de 1×1 píxel.
    return 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
}

test('ASI-3 · dentro de la geocerca la marca entra limpia; fuera queda observada y avisa al jefe; la política puede rechazarla', function (): void {
    $today = appc($this->employee, 'GET', '/me/attendance/today');
    $this->assertMatchesOpenApi($today, 'get', '/me/attendance/today', 200);
    expect($today->json('data.app.geofence_required'))->toBeTrue()
        ->and($today->json('data.app.zones'))->toBe([['name' => 'Sede Lima', 'radius_m' => 150]])
        ->and($today->json('data.app.selfie_required'))->toBeFalse();

    // A unos 40 m del centro: dentro.
    $in = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'in', 'latitude' => -12.046010, 'longitude' => APP_LON, 'accuracy_m' => 12, 'client_id' => 'app-1']);
    $this->assertMatchesOpenApi($in, 'post', '/me/attendance/app-punches', 201);
    expect($in->json('data.method'))->toBe('app')
        ->and($in->json('data.within_geofence'))->toBeTrue()
        ->and($in->json('data.has_location'))->toBeTrue()
        ->and($in->json('data.observations'))->toBe([])
        ->and($in->json('data'))->not->toHaveKey('latitude');
    // Repetir el client_id devuelve la misma marca.
    expect(appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'in', 'client_id' => 'app-1'])->json('data.id'))->toBe($in->json('data.id'));

    // A unos 2 km: fuera, observada, y aviso al jefe.
    $this->travelTo(CarbonImmutable::parse('2026-03-02 17:00:00'));
    $out = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'break_start', 'latitude' => -12.064, 'longitude' => APP_LON]);
    $out->assertCreated();
    expect($out->json('data.within_geofence'))->toBeFalse()
        ->and($out->json('data.observations'))->toBe(['outside_geofence'])
        ->and($out->json('data.status'))->toBe('with_incident');
    TenancyScope::runAs(APP_TENANT, function (): void {
        $n = DB::table('notifications')->where('category', 'attendance.outside_geofence')->where('recipient_user_id', $this->boss->id)->first();
        expect($n)->not->toBeNull();
    });

    // Sin ubicación también cuenta como fuera.
    $this->travelTo(CarbonImmutable::parse('2026-03-02 18:00:00'));
    expect(appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'break_end'])->json('data.observations'))->toBe(['outside_geofence']);

    // La política rechaza: 422 outside_geofence y no se registra nada.
    appParam('asistencia.geocerca_fuera', 'reject');
    $this->travelTo(CarbonImmutable::parse('2026-03-02 22:00:00'));
    $rejected = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'out', 'latitude' => -12.064, 'longitude' => APP_LON]);
    $this->assertMatchesOpenApi($rejected, 'post', '/me/attendance/app-punches', 422);
    expect($rejected->json('error.code'))->toBe('outside_geofence');
    TenancyScope::runAs(APP_TENANT, fn () => expect(DB::table('attendance_punches')->where('employment_id', $this->org['employment'])->count())->toBe(3));

    // Una geocerca adicional de la sede vale igual que el radio de la sede.
    $g = appc($this->admin, 'POST', '/geofences', ['name' => 'Almacén', 'site_id' => $this->org['site'], 'latitude' => -12.064, 'longitude' => APP_LON, 'radius_m' => 200]);
    $this->assertMatchesOpenApi($g, 'post', '/geofences', 201);
    $ok = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'out', 'latitude' => -12.064, 'longitude' => APP_LON]);
    expect($ok->json('data.within_geofence'))->toBeTrue()->and($ok->json('data.geofence_id'))->toBe($g->json('data.id'));
});

test('ASI-3 · RN-ASI-08 · la selfie exige consentimiento; sin él se marca por el método alternativo y la detección de vida no se activa', function (): void {
    appParam('asistencia.exigir_selfie', true);
    appParam('asistencia.verificacion_facial', true);
    $here = ['latitude' => APP_LAT, 'longitude' => APP_LON];

    // Sin consentimiento: no se pide foto (método alternativo) y enviar una da 422.
    expect(appc($this->employee, 'GET', '/me/attendance/today')->json('data.app.selfie_required'))->toBeFalse();
    $noConsent = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'in', 'selfie' => appSelfie(), 'selfie_mime' => 'image/png'] + $here);
    $this->assertMatchesOpenApi($noConsent, 'post', '/me/attendance/app-punches', 422);
    expect($noConsent->json('error.code'))->toBe('selfie_consent_required');
    $alt = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'in'] + $here)->assertCreated();
    expect($alt->json('data.has_selfie'))->toBeFalse();

    // Con consentimiento: la foto es obligatoria.
    $grant = appc($this->employee, 'POST', '/me/attendance/selfie-consent');
    $this->assertMatchesOpenApi($grant, 'post', '/me/attendance/selfie-consent', 200);
    expect(appc($this->employee, 'GET', '/me/attendance/today')->json('data.app'))->toMatchArray(['selfie_required' => true, 'selfie_consent' => true, 'liveness_active' => false]);
    $this->travelTo(CarbonImmutable::parse('2026-03-02 17:00:00'));
    $missing = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'break_start'] + $here);
    expect($missing->status())->toBe(422)->and($missing->json('error.code'))->toBe('selfie_required');

    // Detección de vida activada pero sin evaluación de impacto aprobada: no se consulta al proveedor.
    $with = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'break_start', 'selfie' => appSelfie(), 'selfie_mime' => 'image/png'] + $here)->assertCreated();
    expect($with->json('data.has_selfie'))->toBeTrue()->and($with->json('data.liveness_score'))->toBeNull()->and($this->liveness->calls)->toBe(0);
    TenancyScope::runAs(APP_TENANT, function () use ($with): void {
        $file = DB::table('stored_files')->where('id', DB::table('attendance_punches')->where('id', $with->json('data.id'))->value('selfie_file_id'))->first();
        expect($file->classification)->toBe('restricted')->and($file->retention_until)->toBe('2026-05-31');
        DB::table('impact_assessments')->insert(['tenant_id' => APP_TENANT, 'title' => 'Selfie y detección de vida', 'processing_kind' => 'biometric', 'status' => 'approved']);
    });

    // Con evaluación aprobada y consentimiento: se consulta; bajo el umbral queda observada.
    $this->liveness->score = 0.42;
    $this->travelTo(CarbonImmutable::parse('2026-03-02 18:00:00'));
    $low = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'break_end', 'selfie' => appSelfie(), 'selfie_mime' => 'image/png'] + $here)->assertCreated();
    expect($this->liveness->calls)->toBe(1)
        ->and($low->json('data.liveness_score'))->toBe(0.42)
        ->and($low->json('data.observations'))->toBe(['liveness_failed']);

    // Revocar: se vuelve al método alternativo; revocar de nuevo es 409.
    $revoke = appc($this->employee, 'POST', '/me/attendance/selfie-consent/revoke');
    $this->assertMatchesOpenApi($revoke, 'post', '/me/attendance/selfie-consent/revoke', 200);
    $again = appc($this->employee, 'POST', '/me/attendance/selfie-consent/revoke');
    $this->assertMatchesOpenApi($again, 'post', '/me/attendance/selfie-consent/revoke', 409);
    expect(appc($this->employee, 'GET', '/me/attendance/today')->json('data.app.selfie_required'))->toBeFalse();
    TenancyScope::runAs(APP_TENANT, function (): void {
        expect(DB::table('audit_events')->whereIn('action', ['attendance.selfie_consent.granted', 'attendance.selfie_consent.revoked'])->count())->toBe(2);
    });
});

test('ASI-3 · la evidencia (ubicación y foto) solo la ve quien tiene el permiso biométrico y la lectura queda registrada; la retención la elimina', function (): void {
    appc($this->employee, 'POST', '/me/attendance/selfie-consent')->assertOk();
    $punch = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'in', 'latitude' => APP_LAT, 'longitude' => APP_LON, 'accuracy_m' => 8, 'selfie' => appSelfie(), 'selfie_mime' => 'image/png']);
    $id = (string) $punch->json('data.id');

    $hr = appc($this->hr, 'GET', "/time-punches/{$id}/evidence");
    $this->assertMatchesOpenApi($hr, 'get', '/time-punches/{id}/evidence', 200);
    expect($hr->json('data.latitude'))->toBe(APP_LAT)
        ->and($hr->json('data.within_geofence'))->toBeTrue()
        ->and($hr->json('data.selfie.mime'))->toBe('image/png')
        ->and($hr->json('data.selfie.content_base64'))->toBe(appSelfie());
    TenancyScope::runAs(APP_TENANT, function () use ($id): void {
        $log = DB::table('data_access_logs')->where('entity_type', 'TimePunchEvidence')->where('entity_id', $id)->where('user_id', $this->hr->id)->first();
        expect($log)->not->toBeNull()->and($log->data_category)->toBe('biometric');
    });

    // El jefe ve la marca de su equipo, pero sin coordenadas ni foto (no viajan).
    $boss = appc($this->boss, 'GET', "/time-punches/{$id}/evidence")->assertOk();
    expect($boss->json('data'))->not->toHaveKeys(['latitude', 'longitude', 'selfie'])
        ->and($boss->json('data.within_geofence'))->toBeTrue();
    // Otra organización: 404.
    $this->assertMatchesOpenApi(appc(F::user(APP_OTHER, 'admin_empresa'), 'GET', "/time-punches/{$id}/evidence"), 'get', '/time-punches/{id}/evidence', 404);

    // Vencida la conservación (90 días), la tarea diaria elimina la foto; la marca no cambia.
    Artisan::call('attendance:purge-selfies', ['--date' => '2026-06-01']);
    $after = appc($this->hr, 'GET', "/time-punches/{$id}/evidence")->assertOk();
    expect($after->json('data.selfie'))->toBeNull()->and($after->json('data.selfie_available'))->toBeFalse()
        ->and(appc($this->hr, 'GET', "/time-punches/{$id}")->json('data.has_selfie'))->toBeTrue();
});

test('ASI-6 · la marca de la app hecha sin conexión llega con su ubicación, su foto y su hora; fuera de la geocerca no se rechaza', function (): void {
    appParam('asistencia.geocerca_fuera', 'reject');
    appc($this->employee, 'POST', '/me/attendance/selfie-consent')->assertOk();
    $body = ['device_now' => '2026-03-02T13:00:05Z', 'punches' => [
        ['client_id' => 'off-1', 'kind' => 'in', 'recorded_at' => '2026-03-02T12:10:00Z', 'latitude' => -12.064, 'longitude' => APP_LON, 'selfie' => appSelfie(), 'selfie_mime' => 'image/png'],
    ]];
    $sync = appc($this->employee, 'POST', '/time-punches/batch', $body);
    $this->assertMatchesOpenApi($sync, 'post', '/time-punches/batch', 200);
    expect($sync->json('data.results.0.status'))->toBe('recorded')
        ->and($sync->json('data.results.0.punch.punched_at'))->toBe('2026-03-02T12:10:00+00:00')
        ->and($sync->json('data.results.0.punch.is_offline'))->toBeTrue()
        ->and($sync->json('data.results.0.punch.has_selfie'))->toBeTrue()
        ->and($sync->json('data.results.0.punch.observations'))->toBe(['outside_geofence']);

    // Reintentar la misma sincronización no duplica marcas ni fotos.
    expect(appc($this->employee, 'POST', '/time-punches/batch', $body)->json('data.results.0.status'))->toBe('already_synced');
    TenancyScope::runAs(APP_TENANT, function (): void {
        expect(DB::table('attendance_punches')->where('client_id', 'off-1')->count())->toBe(1)
            ->and(DB::table('stored_files')->where('classification', 'restricted')->count())->toBe(1);
    });
});

test('ASI-3 · geocercas: alta, edición, archivar y restaurar, permisos, módulo y aislamiento', function (): void {
    $bad = appc($this->admin, 'POST', '/geofences', ['name' => 'Mala', 'latitude' => 120, 'longitude' => 0, 'radius_m' => 50]);
    $this->assertMatchesOpenApi($bad, 'post', '/geofences', 422);
    $g = appc($this->admin, 'POST', '/geofences', ['name' => 'Obra Ate', 'latitude' => -12.03, 'longitude' => -76.92, 'radius_m' => 300])->assertCreated();
    $id = (string) $g->json('data.id');
    expect($g->json('data.site_id'))->toBeNull()->and($g->json('data.allowed_actions'))->toBe(['archive']);

    $list = appc($this->hr, 'GET', '/geofences');
    $this->assertMatchesOpenApi($list, 'get', '/geofences', 200);
    expect($list->json('meta.total'))->toBe(1);
    $upd = appc($this->hr, 'PATCH', "/geofences/{$id}", ['radius_m' => 250]);
    $this->assertMatchesOpenApi($upd, 'patch', '/geofences/{id}', 200);
    expect($upd->json('data.radius_m'))->toBe(250);
    $this->assertMatchesOpenApi(appc($this->hr, 'GET', "/geofences/{$id}"), 'get', '/geofences/{id}', 200);

    $arch = appc($this->admin, 'POST', "/geofences/{$id}/archive");
    $this->assertMatchesOpenApi($arch, 'post', '/geofences/{id}/archive', 200);
    expect($arch->json('data.status'))->toBe('archived');
    $twice = appc($this->admin, 'POST', "/geofences/{$id}/archive");
    $this->assertMatchesOpenApi($twice, 'post', '/geofences/{id}/archive', 409);
    expect($twice->json('error.code'))->toBe('invalid_transition');
    $rest = appc($this->admin, 'POST', "/geofences/{$id}/restore");
    $this->assertMatchesOpenApi($rest, 'post', '/geofences/{id}/restore', 200);

    // El colaborador no administra geocercas; otra organización no las ve.
    $this->assertMatchesOpenApi(appc($this->employee, 'POST', '/geofences', ['name' => 'X', 'latitude' => 0, 'longitude' => 0, 'radius_m' => 5]), 'post', '/geofences', 403);
    $this->assertMatchesOpenApi(appc(F::user(APP_OTHER, 'admin_empresa'), 'GET', "/geofences/{$id}"), 'get', '/geofences/{id}', 404);

    IdentityFixtures::disableModule(APP_TENANT, 'attendance');
    $off = appc($this->employee, 'POST', '/me/attendance/app-punches', ['kind' => 'in']);
    $this->assertMatchesOpenApi($off, 'post', '/me/attendance/app-punches', 403);
    expect($off->json('error.code'))->toBe('module_not_enabled');
});
