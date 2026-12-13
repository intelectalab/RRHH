<?php

namespace App\Shared\Identity;

/**
 * API-1 · Token de API con el que se autenticó la petición en curso (vacío con sesión de usuario).
 *
 * Lo fija el guard de la organización al validar «Authorization: Bearer». Con él, PermissionResolver recorta los
 * permisos efectivos del dueño del token a los alcances (scopes) del token (RN-API-01, RN-API-02) y el límite de
 * uso se cuenta por token (RN-API-03).
 */
final class ApiTokenContext
{
    /** Prefijo público de todos los tokens de GestiaHR (permite detectarlos en un escaneo de secretos). */
    public const TOKEN_PREFIX = 'ghr_';

    /** @var array{id: string, kind: string, owner_user_id: string, scopes: list<string>, rate_limit_per_minute: int|null}|null */
    private ?array $current = null;

    /**
     * @param  array{id: string, kind: string, owner_user_id: string, scopes: list<string>, rate_limit_per_minute: int|null}  $token
     */
    public function enter(array $token): void
    {
        $this->current = $token;
    }

    public function clear(): void
    {
        $this->current = null;
    }

    public function active(): bool
    {
        return $this->current !== null;
    }

    /**
     * @return array{id: string, kind: string, owner_user_id: string, scopes: list<string>, rate_limit_per_minute: int|null}|null
     */
    public function current(): ?array
    {
        return $this->current;
    }

    public function id(): ?string
    {
        return $this->current['id'] ?? null;
    }

    /** ¿El token concede este permiso? Sin token, la pregunta no aplica (true). */
    public function allows(string $permission, ?string $userId = null): bool
    {
        if ($this->current === null || ($userId !== null && $userId !== $this->current['owner_user_id'])) {
            return true;
        }

        return ApiScopes::allows($this->current['scopes'], $permission);
    }
}
