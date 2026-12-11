<?php

namespace App\Modules\Compliance\Infrastructure\Adapters;

use App\Modules\Compliance\Domain\Ports\TimestampAuthority;

/**
 * CUM-8 · Sello de tiempo falso: firma la huella con la clave de la aplicación. Sirve para desarrollo y pruebas; no
 * tiene valor probatorio frente a terceros.
 */
final class FakeTimestampAuthority implements TimestampAuthority
{
    public function stamp(string $sha256Hex): array
    {
        $at = now()->utc()->format('Y-m-d\TH:i:s\Z');

        return ['token' => 'fake-tsa:'.$at.':'.hash_hmac('sha256', $sha256Hex.'|'.$at, (string) config('app.key')), 'authority' => 'fake-tsa'];
    }
}
