<?php

namespace App\Shared\Setup;

use Illuminate\Support\Facades\DB;

/**
 * PAI-1 · PAI-2 · RN-PAI-01 · Lectura de los datos que aporta cada paquete de país (packages/country-xx/data/*.php).
 * El núcleo no pregunta «¿es Perú?»: pide al paquete del país de la empresa (o de la organización) el dato que
 * necesita y, si el paquete no lo trae, sigue sin esa regla.
 */
final class CountryPackData
{
    /**
     * Archivo de datos del paquete del país; null si el país no tiene paquete o el paquete no trae ese archivo.
     *
     * @return array<mixed>|null
     */
    public static function file(string $country, string $name): ?array
    {
        $country = strtolower($country);
        if (preg_match('/^[a-z]{2}$/', $country) !== 1 || preg_match('/^[a-z0-9_]+$/', $name) !== 1) {
            return null;
        }
        $path = base_path("packages/country-{$country}/data/{$name}.php");
        if (! is_file($path)) {
            return null;
        }
        $data = require $path;

        return is_array($data) ? $data : null;
    }

    /** País de la organización activa (código ISO de dos letras; vacío sin organización). */
    public static function tenantCountry(): string
    {
        return strtoupper((string) (DB::table('current_tenant')->value('country_code') ?? ''));
    }

    /** País de la empresa; si no se indica o no existe, el de la organización. */
    public static function entityCountry(?string $legalEntityId): string
    {
        $country = $legalEntityId === null ? null : DB::table('legal_entities')->where('id', $legalEntityId)->value('country_code');

        return is_string($country) && $country !== '' ? strtoupper($country) : self::tenantCountry();
    }

    /**
     * Países con paquete instalable (carpetas packages/country-xx con su manifiesto).
     *
     * @return list<string>
     */
    public static function countries(): array
    {
        $out = [];
        foreach (glob(base_path('packages/country-*/data/paquete.php')) ?: [] as $file) {
            if (preg_match('#country-([a-z]{2})/data/paquete\.php$#', $file, $m) === 1) {
                $out[] = strtoupper($m[1]);
            }
        }
        sort($out);

        return $out;
    }
}
