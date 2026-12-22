<?php

namespace App\Shared\Payroll;

use Illuminate\Http\Request;

/** PER-7 · Hallazgos sin revisar del último cálculo de un periodo, con el alcance de quien pregunta. */
interface PeriodFindings
{
    /**
     * Devuelve null si el periodo no existe o no se puede ver.
     *
     * @return array{period: string, status: string, findings: list<array{id: string, rule: string, severity: string, person: string|null, variation_pct: string|null, concepts: list<string>}>}|null
     */
    public function open(Request $request, string $periodId): ?array;
}
