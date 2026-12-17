<?php

namespace App\Modules\PublicApi\Domain;

/**
 * API-4 · RN-API-04 · Firma de cada entrega: HMAC-SHA256 con el secreto de la suscripción sobre «marca_de_tiempo.cuerpo».
 * Cabecera: X-Gestia-Signature: t=<segundos unix>,v1=<firma hexadecimal>. El receptor recalcula la firma con su
 * secreto, la compara en tiempo constante y rechaza marcas de tiempo viejas (repetición).
 */
final class WebhookSignature
{
    public const HEADER = 'X-Gestia-Signature';

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function verify(string $secret, string $header, string $body, int $toleranceSeconds = 300, ?int $now = null): bool
    {
        $parts = [];
        foreach (explode(',', $header) as $piece) {
            [$k, $v] = array_pad(explode('=', trim($piece), 2), 2, '');
            $parts[$k] = $v;
        }
        if (! isset($parts['t'], $parts['v1']) || ! ctype_digit($parts['t'])) {
            return false;
        }
        $t = (int) $parts['t'];
        if (abs(($now ?? time()) - $t) > $toleranceSeconds) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $t.'.'.$body, $secret), $parts['v1']);
    }
}
