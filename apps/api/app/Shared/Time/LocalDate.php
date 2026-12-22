<?php

namespace App\Shared\Time;

use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Fecha laboral de hoy en la zona horaria de la organización (regla 12).
 *
 * Las horas se guardan en UTC, pero «hoy» para un cese, una vacación o una vigencia es el día del calendario del
 * lugar de trabajo. En Perú, desde las 19:00 el día UTC ya es el siguiente: por eso está prohibido usar
 * now()->toDateString() o today() como fecha laboral.
 */
final class LocalDate
{
    /** @var array<string, array{timezone: string, until: int}> zona por organización, con vida corta en trabajadores de larga duración */
    private static array $cache = [];

    /** Hoy como AAAA-MM-DD. */
    public static function string(): string
    {
        return CarbonImmutable::now()->setTimezone(self::timezone())->toDateString();
    }

    /** Hoy como fecha sin hora (medianoche UTC, igual que se leen las columnas date). */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::string(), 'UTC');
    }

    /** Zona horaria de la organización actual; sin organización (consola, tareas globales), la de la plataforma. */
    public static function timezone(): string
    {
        $default = (string) config('app.labor_timezone', 'America/Lima');
        $tenant = TenancyScope::current();
        if ($tenant === null) {
            return $default;
        }
        $hit = self::$cache[$tenant] ?? null;
        if ($hit !== null && $hit['until'] > time()) {
            return $hit['timezone'];
        }
        $value = DB::table('current_tenant')->value('timezone');
        $timezone = is_string($value) && in_array($value, \DateTimeZone::listIdentifiers(), true) ? $value : $default;
        self::$cache[$tenant] = ['timezone' => $timezone, 'until' => time() + 60];

        return $timezone;
    }

    public static function forget(): void
    {
        self::$cache = [];
    }
}
