<?php

namespace App\Modules\Grievances\Application;

use Illuminate\Support\Facades\DB;

/**
 * Orden de mensajes y actos de un caso dentro del mismo día: un correlativo por caso, ya que no se guarda la hora.
 */
final class CaseSequence
{
    public static function next(string $table, string $complaintId): int
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$table.':'.$complaintId]);

        return ((int) DB::table($table)->where('complaint_id', $complaintId)->max('seq')) + 1;
    }
}
