<?php

namespace App\Shared\Integrations\Fake;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\SsoPort;
use InvalidArgumentException;

/**
 * INT-5 · Proveedor de identidad falso: la «respuesta» es un código firmado con la clave de la aplicación que lleva la
 * identidad (FakeSsoAdapter::code), así una prueba o el entorno de desarrollo simulan el ingreso sin un proveedor real.
 * Un código alterado o de otra conexión se rechaza. El directorio es el que se siembra con setDirectory().
 */
final class FakeSsoAdapter implements SsoPort
{
    /** @var list<array{subject: string, email: string|null, active: bool}> */
    private array $directory = [];

    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    /**
     * @param  list<string>  $groups
     */
    public static function code(string $connectionId, string $subject, string $email, ?string $name = null, array $groups = []): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode(['c' => $connectionId, 's' => $subject, 'e' => $email, 'n' => $name, 'g' => $groups])), '+/', '-_'), '=');

        return $payload.'.'.hash_hmac('sha256', $payload, self::key());
    }

    /** @param  list<array{subject: string, email: string|null, active: bool}>  $entries */
    public function setDirectory(array $entries): void
    {
        $this->directory = $entries;
    }

    public function authorizationUrl(array $connection, string $state, string $redirectUri): string
    {
        return $redirectUri.'?'.http_build_query(['state' => $state, 'fake_idp' => (string) ($connection['id'] ?? '')]);
    }

    public function identify(array $connection, array $response, string $redirectUri): array
    {
        $code = (string) ($response['code'] ?? '');
        $parts = explode('.', $code, 2);
        if (count($parts) !== 2 || ! hash_equals(hash_hmac('sha256', $parts[0], self::key()), $parts[1])) {
            $this->recorder?->record('fake_sso', 'identify', 0.0, 'failed', 'firma inválida', []);

            throw new InvalidArgumentException('Respuesta del proveedor de identidad inválida.');
        }
        /** @var array{c?: string, s?: string, e?: string, n?: string|null, g?: list<string>}|null $claims */
        $claims = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);
        if (! is_array($claims) || ($claims['c'] ?? null) !== (string) ($connection['id'] ?? '') || ($claims['s'] ?? '') === '') {
            throw new InvalidArgumentException('La respuesta no corresponde a esta conexión.');
        }
        $this->recorder?->record('fake_sso', 'identify', 0.0, 'success', null, []);

        return ['subject' => (string) $claims['s'], 'email' => (string) ($claims['e'] ?? ''), 'name' => $claims['n'] ?? null, 'groups' => array_map('strval', $claims['g'] ?? [])];
    }

    public function directory(array $connection): array
    {
        return $this->directory;
    }

    public function providerName(): string
    {
        return 'fake_sso';
    }

    public function isFake(): bool
    {
        return true;
    }

    private static function key(): string
    {
        return 'fake-sso|'.(string) config('app.key');
    }
}
