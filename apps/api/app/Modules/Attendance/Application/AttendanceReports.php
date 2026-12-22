<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Infrastructure\Models\AttendanceDay;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Exceptions\AyniException;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Setup\CountryPackData;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ASI-10 · Tablero de asistencia del día y registro de control de asistencia (DS 004-2006-TR, RN-ASI-02).
 *
 * El tablero calcula al momento los días del alcance (el cálculo es idempotente) y cuenta, por sede, presentes,
 * ausentes, tardanzas, con licencia y quienes todavía no marcan.
 *
 * El registro legal sale del registro inalterable de marcas: por trabajador y fecha, razón social, RUC, nombre y
 * documento, hora y minutos de ingreso y de salida, tiempo trabajado y sobretiempo, más la bitácora de
 * correcciones con su motivo. Se puede generar para cualquier periodo dentro del plazo de conservación (parámetro
 * legal asistencia_conservacion_anios, RN-ASI-03), en tramos de hasta 31 días.
 */
final class AttendanceReports
{
    public const MAX_DAYS = 31;

    public const MAX_EMPLOYMENTS = 1000;

    public function __construct(
        private readonly AttendanceDays $days,
        private readonly EmploymentClock $clock,
        private readonly LegalParameters $legal,
    ) {}

    /**
     * @param  Builder  $employments  relaciones del alcance (ya filtradas)
     * @return array<string, mixed>
     */
    public function dashboard(Builder $employments, string $date): array
    {
        $ids = $employments->where('employments.hire_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('employments.termination_date')->orWhere('employments.termination_date', '>=', $date))
            ->limit(self::MAX_EMPLOYMENTS)->pluck('employments.id')->map(fn ($id): string => (string) $id)->all();
        $counts = [];
        $siteOf = [];
        $people = [];
        $totals = ['expected' => 0, 'present' => 0, 'absent' => 0, 'late' => 0, 'on_leave' => 0, 'not_arrived' => 0, 'off' => 0];
        foreach ($ids as $id) {
            $day = $this->days->calculate($id, $date)['day'];
            $state = $this->state($day);
            $siteId = $day->site_id === null ? 'none' : (string) $day->site_id;
            $siteOf[$siteId] = $day->site_id;
            $counts[$siteId] ??= array_map(fn (): int => 0, $totals);
            foreach ($state['counts'] as $k) {
                $counts[$siteId][$k] = ($counts[$siteId][$k] ?? 0) + 1;
                $totals[$k]++;
            }
            if ($state['status'] !== 'off') {
                $people[] = ['employment_id' => $id, 'site_id' => $day->site_id, 'status' => $state['status'], 'late_minutes' => (int) $day->late_minutes,
                    'first_in' => $day->first_in_at === null ? null : CarbonImmutable::parse($day->first_in_at)->setTimezone($this->clock->of($id)['timezone'])->format('H:i')];
            }
        }
        $siteNames = DB::table('sites')->whereIn('id', array_values(array_filter($siteOf)))->pluck('name', 'id')->all();
        $sites = [];
        foreach ($counts as $key => $c) {
            $site = $siteOf[$key] ?? null;
            $sites[] = ['site_id' => $site, 'site_name' => $site === null ? null : ($siteNames[$site] ?? null)] + $c;
        }
        $names = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->whereIn('e.id', array_column($people, 'employment_id'))
            ->get(['e.id', 'e.employee_code', 'p.first_names', 'p.paternal_surname'])->keyBy('id');
        foreach ($people as $i => $p) {
            $n = $names->get($p['employment_id']);
            $people[$i]['person_name'] = $n === null ? null : trim($n->first_names.' '.$n->paternal_surname);
            $people[$i]['employee_code'] = $n?->employee_code;
            $people[$i]['site_name'] = $p['site_id'] === null ? null : ($siteNames[$p['site_id']] ?? null);
        }
        usort($people, fn (array $a, array $b): int => [$a['status'], (string) $a['person_name']] <=> [$b['status'], (string) $b['person_name']]);

        return ['date' => $date, 'totals' => $totals, 'sites' => $sites, 'people' => $people, 'generated_at' => now()->toIso8601String()];
    }

    /**
     * Estado del colaborador en el tablero y los contadores que suma.
     *
     * @return array{status: string, counts: list<string>}
     */
    private function state(AttendanceDay $day): array
    {
        $expected = (int) ($day->scheduled_minutes ?? 0) > 0;
        $present = $day->first_in_at !== null;

        return match (true) {
            $day->status === 'leave' => ['status' => 'on_leave', 'counts' => ['on_leave']],
            $day->status === 'absent' => ['status' => 'absent', 'counts' => ['expected', 'absent']],
            $present && (int) $day->late_minutes > 0 => ['status' => 'late', 'counts' => $expected ? ['present', 'late', 'expected'] : ['present', 'late']],
            $present => ['status' => 'present', 'counts' => $expected ? ['present', 'expected'] : ['present']],
            $expected && ! (bool) $day->is_exempt => ['status' => 'not_arrived', 'counts' => ['expected', 'not_arrived']],
            default => ['status' => 'off', 'counts' => ['off']],
        };
    }

    /**
     * @param  Builder  $employments  relaciones del alcance (ya filtradas)
     * @return array{rows: list<array<string, mixed>>, truncated: bool, retention_years: int|null}
     */
    public function legalRegister(Builder $employments, string $from, string $to, ?int $limit = null): array
    {
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) >= self::MAX_DAYS) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.reports.range_too_long', ['days' => self::MAX_DAYS]));
        }
        $country = (string) (DB::table('legal_entities')->orderBy('created_at')->value('country_code') ?? CountryPackData::tenantCountry());
        $retention = $this->legal->at($country, 'asistencia_conservacion_anios', CarbonImmutable::now());
        $years = $retention === null || ! is_numeric($retention['value']) ? null : (int) $retention['value'];
        if ($years !== null && $from < LocalDate::today()->subYears($years)->toDateString()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.reports.outside_retention', ['years' => $years]));
        }
        $today = LocalDate::string();
        $to = min($to, $today);
        $list = $employments->join('people as p', 'p.id', '=', 'employments.person_id')
            ->join('legal_entities as le', 'le.id', '=', 'employments.legal_entity_id')
            ->where('employments.hire_date', '<=', $to)
            ->where(fn ($q) => $q->whereNull('employments.termination_date')->orWhere('employments.termination_date', '>=', $from))
            ->orderBy('le.legal_name')->orderBy('p.paternal_surname')->orderBy('p.first_names')
            ->limit(self::MAX_EMPLOYMENTS)
            ->get(['employments.id', 'employments.person_id', 'employments.hire_date', 'employments.termination_date', 'le.legal_name', 'le.tax_id',
                'p.first_names', 'p.paternal_surname', 'p.maternal_surname']);
        $rows = [];
        $truncated = false;
        foreach ($list as $e) {
            $doc = DB::table('person_documents')->where('person_id', $e->person_id)->orderByDesc('is_primary')->first(['doc_type', 'number_enc']);
            $number = null;
            if ($doc !== null) {
                try {
                    $number = Crypt::decryptString((string) $doc->number_enc);
                } catch (Throwable) {
                    $number = null;
                }
            }
            $start = max($from, substr((string) $e->hire_date, 0, 10));
            $end = $e->termination_date === null ? $to : min($to, substr((string) $e->termination_date, 0, 10));
            $tz = $this->clock->of((string) $e->id)['timezone'];
            for ($d = CarbonImmutable::parse($start); $d->toDateString() <= $end; $d = $d->addDay()) {
                if ($limit !== null && count($rows) >= $limit) {
                    $truncated = true;
                    break 2;
                }
                $day = $this->days->calculate((string) $e->id, $d->toDateString())['day'];
                $detail = is_array($day->detail) ? $day->detail : [];
                [$wStart, $wEnd] = [(string) ($detail['window'][0] ?? ''), (string) ($detail['window'][1] ?? '')];
                $corrections = $wStart === '' ? collect() : AttendancePunch::query()->where('employment_id', $e->id)
                    ->where('punched_at', '>=', $wStart)->where('punched_at', '<', $wEnd)->whereIn('entry_type', ['correction', 'annulment'])
                    ->orderBy('created_at')->get();
                $log = [];
                foreach ($corrections as $c) {
                    $original = $c->corrects_punch_id === null ? null : AttendancePunch::query()->whereKey($c->corrects_punch_id)->first();
                    $log[] = [
                        'type' => (string) $c->entry_type,
                        'kind' => (string) $c->kind,
                        'original' => $original === null ? null : CarbonImmutable::parse($original->punched_at)->setTimezone($tz)->format('H:i'),
                        'corrected' => $c->entry_type === 'annulment' ? null : CarbonImmutable::parse($c->punched_at)->setTimezone($tz)->format('H:i'),
                        'reason' => (string) $c->correction_reason,
                        'recorded_at' => CarbonImmutable::parse($c->created_at)->toIso8601String(),
                    ];
                }
                // Marcas omitidas regularizadas: son originales de medio manual con su motivo.
                if ($wStart !== '') {
                    foreach (AttendancePunch::query()->where('employment_id', $e->id)->where('punched_at', '>=', $wStart)->where('punched_at', '<', $wEnd)
                        ->where('entry_type', 'original')->whereNotNull('correction_request_id')->orderBy('created_at')->get() as $m) {
                        $log[] = ['type' => 'regularized', 'kind' => (string) $m->kind, 'original' => null,
                            'corrected' => CarbonImmutable::parse($m->punched_at)->setTimezone($tz)->format('H:i'), 'reason' => (string) $m->correction_reason,
                            'recorded_at' => CarbonImmutable::parse($m->created_at)->toIso8601String()];
                    }
                }
                $rows[] = [
                    'legal_name' => (string) $e->legal_name,
                    'tax_id' => (string) $e->tax_id,
                    'employment_id' => (string) $e->id,
                    'person_name' => trim(implode(' ', array_filter([(string) $e->paternal_surname, (string) ($e->maternal_surname ?? ''), (string) $e->first_names]))),
                    'document_type' => $doc === null ? null : (string) $doc->doc_type,
                    'document_number' => $number,
                    'date' => $d->toDateString(),
                    'time_in' => $day->first_in_at === null ? null : CarbonImmutable::parse($day->first_in_at)->setTimezone($tz)->format('H:i'),
                    'time_out' => $day->last_out_at === null ? null : CarbonImmutable::parse($day->last_out_at)->setTimezone($tz)->format('H:i'),
                    'worked_minutes' => (int) $day->worked_minutes,
                    'overtime_minutes' => (int) $day->overtime_minutes,
                    'status' => (string) $day->status,
                    'corrections' => $log,
                ];
            }
        }

        return ['rows' => $rows, 'truncated' => $truncated, 'retention_years' => $years];
    }

    public static function hm(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
