<?php

namespace App\Modules\Attendance\Application;

use App\Shared\Permissions\ModuleGate;
use App\Shared\Time\AttendanceRecords;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * ASI-8 · BHO-2 · Implementación del puerto AttendanceRecords con los días calculados, las incidencias y el
 * sobretiempo calificado. Lo leen el resumen de ausencias (AUS-6, días laborados) y el consumo de tiempo de la
 * planilla (PER-3, NOM-5).
 *
 * Conceptos del paquete de país: faltas (días), tardanzas (minutos), trabajo_nocturno (horas), he_tramo1 y
 * he_tramo2 (horas) y feriado_trabajado (horas, también para el descanso semanal trabajado sin descanso
 * sustitutorio, RN-BHO-07; por validar con el especialista). Solo el sobretiempo aprobado con destino «pago»
 * llega a planilla; el compensado va a la bolsa de horas (M-BHO) y vuelve a planilla solo si vence sin usarse.
 */
final class AttendanceRecordsQuery implements AttendanceRecords
{
    public const CONCEPTS = [
        'absence' => 'faltas',
        'late' => 'tardanzas',
        'night' => 'trabajo_nocturno',
        'tier1' => 'he_tramo1',
        'tier2' => 'he_tramo2',
        'holiday' => 'feriado_trabajado',
        'rest_day' => 'feriado_trabajado',
    ];

    public function __construct(private readonly ModuleGate $modules) {}

    public function isActive(): bool
    {
        return $this->modules->isEnabled('attendance');
    }

    public function days(string $employmentId, string $from, string $to): array
    {
        if (! $this->isActive()) {
            return [];
        }
        $justified = DB::table('attendance_incidents')->where('employment_id', $employmentId)->whereBetween('work_date', [$from, $to])
            ->where('kind', 'absence')->whereIn('status', ['justified', 'dismissed'])->pluck('work_date')
            ->map(fn ($d): string => substr((string) $d, 0, 10))->flip()->all();
        $out = [];
        foreach (DB::table('attendance_days')->where('employment_id', $employmentId)->whereBetween('work_date', [$from, $to])->orderBy('work_date')
            ->get(['work_date', 'status', 'worked_minutes', 'late_minutes', 'overtime_minutes', 'night_minutes']) as $d) {
            $date = substr((string) $d->work_date, 0, 10);
            $out[$date] = [
                'status' => (string) $d->status,
                'worked_minutes' => (int) $d->worked_minutes,
                'late_minutes' => (int) $d->late_minutes,
                'overtime_minutes' => (int) $d->overtime_minutes,
                'night_minutes' => (int) $d->night_minutes,
                'absence_justified' => isset($justified[$date]) || $d->status === 'justified',
            ];
        }

        return $out;
    }

    public function payrollItems(string $employmentId, string $from, string $to): array
    {
        if (! $this->isActive()) {
            return [];
        }
        $items = [];
        $absent = DB::table('attendance_days')->where('employment_id', $employmentId)->whereBetween('work_date', [$from, $to])->where('status', 'absent')->count();
        if ($absent > 0) {
            $items[] = ['source' => 'attendance', 'source_type' => 'attendance:absence', 'concept_code' => self::CONCEPTS['absence'], 'quantity' => (string) $absent,
                'unit' => 'days', 'explanation' => 'RN-ASI-05'];
        }
        $late = (int) DB::table('attendance_incidents')->where('employment_id', $employmentId)->whereBetween('work_date', [$from, $to])
            ->where('kind', 'late')->whereIn('status', ['open', 'unjustified'])->sum('minutes');
        if ($late > 0) {
            $items[] = ['source' => 'attendance', 'source_type' => 'attendance:late', 'concept_code' => self::CONCEPTS['late'], 'quantity' => (string) $late,
                'unit' => 'minutes', 'explanation' => 'RN-ASI-04'];
        }
        $night = (int) DB::table('attendance_days')->where('employment_id', $employmentId)->whereBetween('work_date', [$from, $to])
            ->where('is_exempt', false)->sum('night_minutes');
        if ($night > 0) {
            $items[] = ['source' => 'attendance', 'source_type' => 'attendance:night', 'concept_code' => self::CONCEPTS['night'], 'quantity' => self::hours($night),
                'unit' => 'hours', 'explanation' => 'RN-ASI-12'];
        }
        $tiers = DB::table('overtime_records')->where('employment_id', $employmentId)->whereBetween('work_date', [$from, $to])
            ->where('status', 'approved')->where('compensation', 'pay')->groupBy('tier')->orderBy('tier')
            ->selectRaw('tier, sum(minutes) as minutes')->get();
        $byConcept = [];
        foreach ($tiers as $t) {
            $concept = self::CONCEPTS[(string) $t->tier] ?? null;
            if ($concept === null) {
                continue;
            }
            $byConcept[$concept] = ($byConcept[$concept] ?? 0) + (int) $t->minutes;
        }
        foreach ($byConcept as $concept => $minutes) {
            $items[] = ['source' => 'overtime', 'source_type' => 'overtime:'.$concept, 'concept_code' => $concept, 'quantity' => self::hours($minutes),
                'unit' => 'hours', 'explanation' => $concept === 'feriado_trabajado' ? 'RN-BHO-07' : 'RN-BHO-02'];
        }
        // BHO-5 · RN-BHO-04 · Saldo vencido de la bolsa de horas: se paga en el periodo del vencimiento con la sobretasa
        // del tramo en que se trabajó. Nunca es el mismo minuto que se pagó arriba: aquel salió con destino «pago».
        $expired = DB::table('time_bank_entries')->where('employment_id', $employmentId)->whereBetween('effective_on', [$from, $to])
            ->where('entry_type', 'payout')->groupBy('tier')->selectRaw('tier, sum(minutes) as minutes')->get();
        $byConcept = [];
        foreach ($expired as $t) {
            $concept = self::CONCEPTS[(string) ($t->tier ?? 'tier1')] ?? self::CONCEPTS['tier1'];
            $byConcept[$concept] = ($byConcept[$concept] ?? 0) + abs((int) $t->minutes);
        }
        foreach ($byConcept as $concept => $minutes) {
            if ($minutes > 0) {
                $items[] = ['source' => 'overtime', 'source_type' => 'time_bank:'.$concept, 'concept_code' => $concept, 'quantity' => self::hours($minutes),
                    'unit' => 'hours', 'explanation' => 'RN-BHO-04'];
            }
        }

        return $items;
    }

    private static function hours(int $minutes): string
    {
        return (string) BigDecimal::of($minutes)->dividedBy(60, 4, RoundingMode::HALF_UP);
    }
}
