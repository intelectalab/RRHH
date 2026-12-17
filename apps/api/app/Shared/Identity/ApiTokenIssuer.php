<?php

namespace App\Shared\Identity;

/**
 * API-1 · API-5 · Puerto para que otros módulos emitan, lean y revoquen tokens de API a nombre de un usuario (por
 * ejemplo, la autorización de un asistente por MCP) sin depender del módulo de identidad. Lo implementa Identity.
 */
interface ApiTokenIssuer
{
    /**
     * Emite un token: el secreto viaja solo en esta respuesta (campo token).
     *
     * @param  list<string>  $scopes
     * @return array<string, mixed>
     */
    public function issue(string $ownerUserId, string $name, array $scopes, string $kind, ?string $expiresAt): array;

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array;

    /**
     * Tokens de un usuario de un tipo.
     *
     * @return list<array<string, mixed>>
     */
    public function ownedBy(string $userId, string $kind): array;

    /**
     * Revoca el token; con $onlyOwner, solo si es de ese usuario (si no, 404).
     *
     * @return array<string, mixed>
     */
    public function revoke(string $id, ?string $reason = null, ?string $onlyOwner = null, ?string $onlyKind = null): array;
}
