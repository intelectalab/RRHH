<?php

namespace App\Shared\Security;

use Illuminate\Support\Facades\DB;

/**
 * INT-5 · Dominios con inicio de sesión único obligatorio: su correo no entra con clave. El ingreso con documento o
 * usuario (personal operativo) no se toca.
 */
final class SsoEnforcement
{
    /** Id de la conexión SSO activa que obliga el dominio del correo, o null. */
    public function requiredFor(string $email): ?string
    {
        $domain = mb_strtolower(substr((string) strrchr(trim($email), '@'), 1));
        if ($domain === '') {
            return null;
        }
        $id = DB::table('sso_connections')->where('status', 'active')->where('enforced', true)->whereNull('deleted_at')->whereRaw('? = ANY(domains)', [$domain])->value('id');

        return $id === null ? null : (string) $id;
    }
}
