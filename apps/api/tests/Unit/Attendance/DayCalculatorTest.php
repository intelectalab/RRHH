<?php

/**
 * ASI-8 · Cálculo puro de un día: turno que cruza la medianoche, franja nocturna y explicación.
 */

use App\Modules\Attendance\Application\AttendanceDays;
use App\Modules\Attendance\Domain\DayCalculator;
use Carbon\CarbonImmutable;

function dcExpected(array $over = []): array
{
    return $over + ['date' => '2026-10-05', 'source' => 'shift', 'attendance_expected' => true, 'attendance_exempt' => false, 'is_rest_day' => false,
        'is_holiday' => false, 'segments' => [['starts_at' => '2026-10-05T22:00', 'ends_at' => '2026-10-06T06:00']], 'expected_minutes' => 480,
        'tolerance_minutes' => 5, 'flex_window_minutes' => null];
}

test('turno nocturno: lo trabajado pasada la medianoche cuenta para el día de inicio y es nocturno', function (): void {
    $r = DayCalculator::compute(dcExpected(), [
        ['id' => 'a', 'kind' => 'in', 'at' => '2026-10-05T22:03:00', 'observations' => []],
        ['id' => 'b', 'kind' => 'out', 'at' => '2026-10-06T06:30:00', 'observations' => []],
    ], ['full_day' => null, 'hourly' => []], ['rounding' => 0, 'night' => ['22:00', '06:00'], 'min_overtime' => 0, 'day_closed' => true]);
    expect($r)->toMatchArray(['status' => 'complete', 'worked_minutes' => 507, 'late_minutes' => 0, 'night_minutes' => 477, 'overtime_minutes' => 27]);
});

test('sin franja nocturna no se cuentan horas nocturnas y el cálculo lo advierte; un no sujeto a control no tiene falta', function (): void {
    $r = DayCalculator::compute(dcExpected(), [
        ['id' => 'a', 'kind' => 'in', 'at' => '2026-10-05T22:20:00', 'observations' => []],
    ], ['full_day' => null, 'hourly' => []], ['rounding' => 0, 'night' => null, 'min_overtime' => 0, 'day_closed' => true]);
    expect($r['status'])->toBe('incomplete')->and($r['late_minutes'])->toBe(20)
        ->and(collect($r['incidents'])->pluck('kind')->all())->toBe(['late', 'missing_punch']);
    $exempt = DayCalculator::compute(dcExpected(['attendance_exempt' => true]), [], ['full_day' => null, 'hourly' => []],
        ['rounding' => 0, 'night' => null, 'min_overtime' => 0, 'day_closed' => true]);
    expect($exempt['status'])->toBe('complete')->and($exempt['incidents'])->toBe([])->and($exempt['notes'])->toContain('attendance_exempt');
});

test('un permiso por horas descuenta la tardanza que cubre', function (): void {
    $r = DayCalculator::compute(dcExpected(['segments' => [['starts_at' => '2026-10-05T08:00', 'ends_at' => '2026-10-05T17:00']]]), [
        ['id' => 'a', 'kind' => 'in', 'at' => '2026-10-05T10:00:00', 'observations' => []],
        ['id' => 'b', 'kind' => 'out', 'at' => '2026-10-05T17:00:00', 'observations' => []],
    ], ['full_day' => null, 'hourly' => [['id' => 'p', 'start_time' => '08:00', 'end_time' => '09:30', 'minutes' => 90]]],
        ['rounding' => 0, 'night' => null, 'min_overtime' => 0, 'day_closed' => true]);
    expect($r['late_minutes'])->toBe(30)->and($r['notes'])->toContain('late_covered_by_permit');
});

test('la franja nocturna se lee en sus formas admitidas', function (): void {
    expect(AttendanceDays::parseWindow('22:00-06:00'))->toBe(['22:00', '06:00'])
        ->and(AttendanceDays::parseWindow(['from' => '21:00', 'to' => '05:00']))->toBe(['21:00', '05:00'])
        ->and(AttendanceDays::parseWindow(null))->toBeNull()
        ->and(DayCalculator::nightOverlap(CarbonImmutable::parse('2026-10-05 20:00'), CarbonImmutable::parse('2026-10-06 01:00'), '22:00', '06:00'))->toBe(180);
});
