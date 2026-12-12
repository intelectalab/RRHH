<?php

namespace App\Modules\Grievances\Application;

/**
 * DEN-3 · RN-DEN-02 · Código de seguimiento: 100 bits aleatorios en base 32 (sin letras que se confunden), mostrado
 * una sola vez. La base guarda solo su huella HMAC con la clave de la aplicación: no se puede recuperar ni deducir
 * desde la base, y la búsqueda por huella no necesita el código en claro.
 */
final class TrackingCodes
{
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public static function generate(): string
    {
        $chars = '';
        for ($i = 0; $i < 20; $i++) {
            $chars .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return 'DN-'.implode('-', str_split($chars, 5));
    }

    public static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $code));
    }

    public static function hash(string $code): string
    {
        $key = (string) config('app.key');

        return hash_hmac('sha256', 'grievance-tracking|'.self::normalize($code), $key);
    }
}
