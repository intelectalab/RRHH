<?php

namespace App\Shared\Cache;

use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\Cache;

/**
 * NOT-3 · Recuerda de qué organización es cada correo enviado. El proveedor usa una sola dirección de avisos para toda
 * la cuenta, así que el aviso de rebote puede llegar por cualquier dominio. Guarda solo el identificador, sin dirección;
 * vive aquí porque la clave es de la plataforma y no de una organización (TEN-6).
 */
final class EmailReferences
{
    private const DAYS = 30;

    public static function remember(string $messageId): void
    {
        $tenant = TenancyScope::current();
        if ($tenant !== null && $messageId !== '') {
            Cache::put(self::key($messageId), $tenant, now()->addDays(self::DAYS));
        }
    }

    public static function tenantOf(string $messageId): ?string
    {
        $tenant = Cache::get(self::key($messageId));

        return is_string($tenant) && TenancyScope::isValidUuid($tenant) ? $tenant : null;
    }

    private static function key(string $messageId): string
    {
        return 'email-reference:'.hash('sha256', $messageId);
    }
}
