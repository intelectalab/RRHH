<?php

/**
 * QA-12 · Revisión de seguridad: cabeceras, CORS y límites de intentos verificados en cada cambio.
 */

use App\Shared\Tenancy\TenancyScope;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\AttendanceFixtures as F;

uses(DatabaseTransactions::class);

const QA12_TENANT = 'aaaaaaaa-0a12-4000-8000-00000000000a';

test('QA-12 · toda respuesta JSON de la API lleva las cabeceras de seguridad', function (): void {
    $response = $this->getJson('/api/v1/health')->assertOk();
    $this->assertMatchesOpenApi($response, 'get', '/platform/health', 200);

    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'")
        ->and($response->headers->get('Permissions-Policy'))->toContain('camera=()')
        ->and($response->headers->has('X-Powered-By'))->toBeFalse();
});

test('QA-12 · los errores también llevan las cabeceras y no exponen detalles internos', function (): void {
    $response = $this->getJson('/api/v1/no-existe-esta-ruta');
    $response->assertNotFound();
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and((string) $response->getContent())->not->toContain('vendor/')
        ->and((string) $response->getContent())->not->toContain('Stack trace');
});

test('QA-12 · HSTS solo se envía cuando la petición llegó por HTTPS', function (): void {
    expect($this->getJson('/api/v1/health')->headers->has('Strict-Transport-Security'))->toBeFalse();
    $secure = $this->getJson('https://localhost/api/v1/health');
    expect($secure->headers->get('Strict-Transport-Security'))->toStartWith('max-age=');
});

test('QA-12 · las respuestas con sesión no se guardan en caché', function (): void {
    $response = $this->withCredentials()->withUnencryptedCookie('gestia_session', 'x')->getJson('/api/v1/health');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('QA-12 · CORS: ningún otro origen puede leer la API desde un navegador si no está en la lista', function (): void {
    $preflight = $this->call('OPTIONS', '/api/v1/health', [], [], [], [
        'HTTP_ORIGIN' => 'https://atacante.example',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ]);
    expect($preflight->headers->get('Access-Control-Allow-Origin'))->toBeNull();

    $get = $this->getJson('/api/v1/health', ['Origin' => 'https://atacante.example']);
    expect($get->headers->get('Access-Control-Allow-Origin'))->toBeNull()
        ->and($get->headers->get('Access-Control-Allow-Credentials'))->toBeNull();
});

test('QA-12 · el ingreso tiene límite de intentos con el formato único de error', function (): void {
    TenancyScope::clear();
    F::tenant(QA12_TENANT, 'qa12-org');
    RateLimiter::clear('ayni-login');
    $limit = (int) config('identity.login_attempts_per_minute');
    $last = null;
    for ($i = 0; $i <= $limit; $i++) {
        $last = $this->withHeaders(['X-Tenant-Id' => QA12_TENANT, 'Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/api/v1/auth/login', ['email' => 'nadie-qa12@ejemplo.test', 'password' => 'incorrecta']);
    }
    expect($last?->status())->toBe(429)
        ->and($last?->json('error.code'))->toBe('rate_limited')
        ->and($last?->headers->get('Retry-After'))->not->toBeNull();
});
