<?php

namespace App\Modules\Grievances\Application;

use Illuminate\Support\Facades\DB;

/**
 * Fecha laboral del día en la zona horaria de la empresa (las fechas del caso son date sin hora, regla 12).
 */
final class Today
{
    public static function for(?string $legalEntityId): string
    {
        $tz = $legalEntityId === null ? null : DB::table('legal_entities')->where('id', $legalEntityId)->value('timezone');

        return now()->setTimezone(is_string($tz) && $tz !== '' ? $tz : (string) config('app.business_timezone', 'America/Lima'))->toDateString();
    }
}
