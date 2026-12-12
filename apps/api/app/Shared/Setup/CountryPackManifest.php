<?php

namespace App\Shared\Setup;

/**
 * PAI-1 · Contrato del paquete de país (docs/contrato-paquete-de-pais.md). Un paquete es una carpeta
 * packages/country-xx con su manifiesto data/paquete.php y sus archivos de datos; se instala y se actualiza sin
 * tocar el núcleo. Esta clase valida que el manifiesto cumpla el contrato antes de instalarlo.
 */
final class CountryPackManifest
{
    /** Partes que el núcleo sabe instalar; cada una la siembra su módulo dueño (CountryPackComponent). */
    public const COMPONENTS = ['contract_types', 'absence_types', 'holidays', 'document_templates', 'vacation_policies', 'termination_reasons', 'roles', 'payroll_concepts'];

    /** Claves obligatorias del manifiesto. */
    public const REQUIRED = ['code', 'country', 'version', 'released_on', 'components', 'payroll', 'norms', 'changelog', 'por_validar'];

    /**
     * Errores de contrato del manifiesto (vacío si cumple).
     *
     * @param  array<mixed>  $m
     * @return list<string>
     */
    public static function errors(array $m, ?string $folderCountry = null): array
    {
        $errors = [];
        foreach (self::REQUIRED as $key) {
            if (! array_key_exists($key, $m)) {
                $errors[] = "missing:{$key}";
            }
        }
        if ($errors !== []) {
            return $errors;
        }
        if (! is_string($m['code']) || preg_match('/^[a-z]{2}-[a-z0-9-]+$/', $m['code']) !== 1) {
            $errors[] = 'code';
        }
        if (! is_string($m['country']) || preg_match('/^[A-Z]{2}$/', $m['country']) !== 1 || ($folderCountry !== null && $m['country'] !== strtoupper($folderCountry))) {
            $errors[] = 'country';
        }
        if (! is_string($m['version']) || preg_match('/^\d+\.\d+\.\d+$/', $m['version']) !== 1) {
            $errors[] = 'version';
        }
        if (! is_string($m['released_on']) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $m['released_on']) !== 1) {
            $errors[] = 'released_on';
        }
        if (! is_array($m['components']) || array_diff($m['components'], self::COMPONENTS) !== []) {
            $errors[] = 'components';
        }
        if (! is_bool($m['payroll'])) {
            $errors[] = 'payroll';
        }
        // Cada parte declara la norma que la sustenta (o «por validar» si aún no se confirmó).
        if (! is_array($m['norms']) || (is_array($m['components']) && array_diff($m['components'], array_keys($m['norms'])) !== [])) {
            $errors[] = 'norms';
        }
        if (! is_array($m['changelog']) || ! is_string($m['version']) || ! array_key_exists($m['version'], $m['changelog'])) {
            $errors[] = 'changelog';
        }
        if (! is_array($m['por_validar'])) {
            $errors[] = 'por_validar';
        }

        return $errors;
    }

    /**
     * Manifiesto del paquete del país; null si el país no tiene paquete.
     *
     * @return array<mixed>|null
     */
    public static function forCountry(string $country): ?array
    {
        return CountryPackData::file($country, 'paquete');
    }

    /**
     * RN-PAI-06 · true si el paquete del país trae la nómina (sin paquete o con payroll=false, la nómina no está).
     */
    public static function payrollAvailable(string $country): bool
    {
        $m = self::forCountry($country);

        return is_array($m) && ($m['payroll'] ?? false) === true;
    }
}
