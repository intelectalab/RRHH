<?php

namespace App\Modules\Privacy\Application;

use App\Modules\Privacy\Application\PrivacyAccess as Access;
use Carbon\CarbonImmutable;

/**
 * Utilidades de presentación y validación del módulo de privacidad.
 */
final class Support
{
    public static function iso(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }

    public static function date(mixed $v): ?string
    {
        return $v === null ? null : substr((string) $v, 0, 10);
    }

    /** @param  array<string, mixed>  $input */
    public static function text(array $input, string $key, bool $required = false, int $max = 5000): ?string
    {
        $v = $input[$key] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '')) {
            if ($required) {
                throw Access::invalid($key, (string) trans('privacy.errors.required', ['field' => $key]));
            }

            return null;
        }
        if (! is_string($v) && ! is_numeric($v)) {
            throw Access::invalid($key, (string) trans('privacy.errors.invalid', ['field' => $key]));
        }
        $v = trim((string) $v);
        if (mb_strlen($v) > $max) {
            throw Access::invalid($key, (string) trans('privacy.errors.too_long', ['field' => $key, 'max' => $max]));
        }

        return $v;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     */
    public static function choice(array $input, string $key, array $allowed, bool $required = false): ?string
    {
        $v = self::text($input, $key, $required, 100);
        if ($v !== null && ! in_array($v, $allowed, true)) {
            throw Access::invalid($key, (string) trans('privacy.errors.invalid', ['field' => $key]));
        }

        return $v;
    }

    /** @param  array<string, mixed>  $input */
    public static function dateInput(array $input, string $key, bool $required = false): ?string
    {
        $v = self::text($input, $key, $required, 30);
        if ($v === null) {
            return null;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw Access::invalid($key, (string) trans('privacy.errors.invalid_date', ['field' => $key]));
        }

        return $v;
    }

    /** @param  array<string, mixed>  $input */
    public static function uuid(array $input, string $key, bool $required = false): ?string
    {
        $v = self::text($input, $key, $required, 64);
        if ($v !== null && ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v)) {
            throw Access::invalid($key, (string) trans('privacy.errors.invalid', ['field' => $key]));
        }

        return $v === null ? null : strtolower($v);
    }

    /** @param  array<string, mixed>  $input */
    public static function bool(array $input, string $key, bool $default): bool
    {
        $v = $input[$key] ?? null;
        if ($v === null) {
            return $default;
        }
        $b = filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($b === null) {
            throw Access::invalid($key, (string) trans('privacy.errors.invalid', ['field' => $key]));
        }

        return $b;
    }

    /**
     * Lista de textos cortos (categorías de datos) como arreglo de PostgreSQL.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>|null
     */
    public static function list(array $input, string $key): ?array
    {
        $v = $input[$key] ?? null;
        if ($v === null) {
            return null;
        }
        if (! is_array($v)) {
            throw Access::invalid($key, (string) trans('privacy.errors.invalid', ['field' => $key]));
        }
        $out = [];
        foreach ($v as $item) {
            if (! is_string($item) || ! preg_match('/^[a-z0-9_]{1,60}$/', $item)) {
                throw Access::invalid($key, (string) trans('privacy.errors.invalid', ['field' => $key]));
            }
            $out[] = $item;
        }

        return array_values(array_unique($out));
    }

    /** @param  list<string>|null  $items */
    public static function pgArray(?array $items): ?string
    {
        return $items === null ? null : '{'.implode(',', $items).'}';
    }

    /** @return list<string> */
    public static function fromPg(mixed $v): array
    {
        if ($v === null || $v === '' || $v === '{}') {
            return [];
        }
        if (is_array($v)) {
            return array_values(array_map('strval', $v));
        }

        return array_values(array_filter(array_map(fn (string $s): string => trim($s, '"'), explode(',', trim((string) $v, '{}'))), fn (string $s): bool => $s !== ''));
    }

    public static function personName(?\stdClass $p): ?string
    {
        if ($p === null) {
            return null;
        }

        return trim(implode(' ', array_filter([(string) ($p->first_names ?? ''), (string) ($p->paternal_surname ?? ''), (string) ($p->maternal_surname ?? '')])));
    }
}
