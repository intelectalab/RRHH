<?php

namespace App\Shared\Identity;

/**
 * EST-1/EST-2 · Cuentas con las que actúa un tercero autorizado dentro de la organización activa (persona de un
 * estudio contable). Las implementa el módulo de identidad; el módulo que delega solo las pide por este puerto.
 *
 * - La cuenta no tiene clave ni identificadores de ingreso: solo entra con un enlace de un solo uso.
 * - Lleva el rol delegado y, si la delegación se limita a una empresa, el alcance de esa empresa.
 * - Al revocar se desactiva y se cierran sus sesiones de inmediato.
 */
interface DelegatedAccounts
{
    /**
     * Crea o reactiva la cuenta y la deja con el rol (y la empresa) indicados. Devuelve el id del usuario.
     */
    public function ensure(?string $userId, string $displayName, ?string $email, string $roleId, ?string $legalEntityId): string;

    /** Desactiva la cuenta y cierra todas sus sesiones. */
    public function disable(string $userId): void;

    /** true si la cuenta existe y puede iniciar sesión. */
    public function canSignIn(string $userId): bool;

    /**
     * Rol de la organización con esos permisos (se crea una vez; si ya existe no se toca lo que la organización
     * haya ajustado). Devuelve el id del rol.
     *
     * @param  list<string>  $permissionCodes
     */
    public function ensureRole(string $code, string $name, string $description, array $permissionCodes): string;
}
