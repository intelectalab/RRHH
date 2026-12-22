<?php

namespace App\Shared\Payroll;

use Illuminate\Http\Request;

/** NOM · Hallazgos sin revisar del último cálculo de un periodo, con el alcance de quien pregunta. */
interface PeriodFindings
{
    /**
     * @return array{period: string, status: string, findings: list<array{id: string, rule: string, label: string, severity: string, person: string|null, variation_pct: string|null, concepts: list<string>}>}|null
     *     null si el periodo no existe o no lo puede ver
     */
    public function open(Request $request, string $periodId): ?array;
}
