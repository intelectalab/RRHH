<?php

namespace App\Modules\Attendance\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\ScheduledWork;
use App\Shared\Time\TimeBankBalances;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * BHO-3 · BHO-4 · BHO-5 · Libro de la bolsa de horas (time_bank_entries, solo inserción). Cada movimiento lleva
 * minutos con signo y referencia lo que lo originó: el sobretiempo calificado del día (abono), la ausencia
 * compensatoria (uso), el vencimiento (pago en planilla, RN-BHO-04) o el ajuste manual con motivo. El saldo es la
 * suma de los movimientos; nada se edita ni se borra: una corrección es otro movimiento.
 *
 * Abonos (RN-BHO-03): el sobretiempo aprobado con destino «bolsa» de un día y tramo se acredita multiplicado por la
 * equivalencia de la política (horas_extra.equivalencia_bolsa). Si la calificación del día cambia, la diferencia
 * se acredita o se revierte. El destino es único por registro de sobretiempo: lo que se acredita aquí no llega a
 * planilla como pago y lo pagado no se acredita (AttendanceRecordsQuery solo envía el destino «pago»).
 *
 * Saldos por lote: cada abono vence a los días de la política (time_policies.time_bank_expiry_days o el parámetro
 * horas_extra.vencimiento_bolsa_dias) contados desde la fecha trabajada. Los usos se aplican primero a lo que vence
 * antes. Lo vencido sin usar se paga en la planilla siguiente con la sobretasa de su tramo (RN-BHO-04).
 */
final class TimeBank implements TimeBankBalances
{
    /** Ausencias compensatorias que reservan saldo mientras se tramitan. */
    private const RESERVING = ['pending', 'pending_document', 'approved', 'in_progress', 'taken'];

    public function __construct(
        private readonly ScheduledWork $schedule,
        private readonly ParameterResolver $parameters,
        private readonly ModuleGate $modules,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
    ) {}

    // ------------------------------------------------------------------ Abonos (BHO-3)

    /** Concilia los abonos de un día con el sobretiempo aprobado para compensación (dentro de la transacción del cálculo). */
    public function syncDay(string $employmentId, string $date): void
    {
        $approved = DB::table('overtime_records')->where('employment_id', $employmentId)->where('work_date', $date)
            ->where('status', 'approved')->where('compensation', 'time_bank')->groupBy('tier')
            ->selectRaw('tier, sum(minutes) as minutes, min(id::text) as record_id')->get()->keyBy('tier');
        $credited = DB::table('time_bank_entries')->where('employment_id', $employmentId)->where('work_date', $date)
            ->whereIn('entry_type', ['credit', 'reversal'])->whereNull('absence_request_id')->groupBy('tier')
            ->selectRaw('tier, sum(minutes) as minutes')->pluck('minutes', 'tier');
        $tiers = array_unique(array_merge($approved->keys()->map(fn ($t): string => (string) $t)->all(), array_map('strval', array_keys($credited->all()))));
        if ($tiers === []) {
            return;
        }
        $legalEntity = $this->legalEntity($employmentId);
        $factor = BigDecimal::of((string) ($this->parameters->value('horas_extra.equivalencia_bolsa', $legalEntity, $date) ?? '1'));
        $expiresOn = $this->expiresOn($employmentId, $date, $legalEntity);
        foreach ($tiers as $tier) {
            $row = $approved->get($tier);
            $want = $row === null ? 0 : BigDecimal::of((int) $row->minutes)->multipliedBy($factor)->toScale(0, RoundingMode::HALF_UP)->toInt();
            $have = (int) ($credited[$tier] ?? 0);
            $delta = $want - $have;
            if ($delta === 0) {
                continue;
            }
            $id = (string) DB::table('time_bank_entries')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
                'employment_id' => $employmentId,
                'entry_type' => $delta > 0 ? 'credit' : 'reversal',
                'minutes' => $delta,
                'effective_on' => $date,
                'expires_on' => $delta > 0 ? $expiresOn : null,
                'work_date' => $date,
                'tier' => $tier,
                'overtime_record_id' => $row?->record_id,
                'reverses_entry_id' => $delta < 0 ? $this->lastCredit($employmentId, $date, $tier) : null,
                'reason' => $delta > 0 ? 'RN-BHO-03' : 'RN-BHO-08',
            ]);
            $this->outbox->record(DomainEventTypes::TIME_BANK_CREDITED, 'time_bank_entry', $id, [
                'time_bank_entry_id' => $id, 'employment_id' => $employmentId, 'date' => $date, 'minutes' => $delta, 'tier' => $tier,
            ]);
        }
    }

    // ------------------------------------------------------------------ Usos (BHO-4)

    /** Minutos de descanso que pide una ausencia compensatoria: horas pedidas o la jornada esperada de cada día. */
    public function minutesFor(string $employmentId, string $startsOn, string $endsOn, ?string $hours): int
    {
        if ($hours !== null && $hours !== '' && BigDecimal::of($hours)->isPositive()) {
            return BigDecimal::of($hours)->multipliedBy(60)->toScale(0, RoundingMode::HALF_UP)->toInt();
        }
        $minutes = 0;
        for ($d = CarbonImmutable::parse($startsOn); $d->toDateString() <= $endsOn; $d = $d->addDay()) {
            $day = $this->schedule->day($employmentId, $d->toDateString());
            if ($day['attendance_expected'] && ! $day['is_rest_day'] && ! $day['is_holiday']) {
                $minutes += (int) $day['expected_minutes'];
            }
        }

        return $minutes;
    }

    public function compensatoryCheck(string $employmentId, string $startsOn, string $endsOn, ?string $hours, ?string $ignoreAbsenceId = null): ?array
    {
        if (! $this->modules->isEnabled('attendance')) {
            return null;
        }
        $required = $this->minutesFor($employmentId, $startsOn, $endsOn, $hours);

        return ['required_minutes' => $required, 'available_minutes' => $this->available($employmentId, $ignoreAbsenceId)];
    }

    /** Saldo menos lo reservado por ausencias compensatorias en trámite que aún no se descontaron. */
    public function available(string $employmentId, ?string $ignoreAbsenceId = null): int
    {
        $balance = $this->balance($employmentId);
        $reserved = 0;
        $pending = DB::table('absence_requests as a')->join('absence_types as t', 't.id', '=', 'a.absence_type_id')
            ->where('a.employment_id', $employmentId)->where('t.category', 'compensatory')->whereNull('a.deleted_at')
            ->whereIn('a.status', self::RESERVING)
            ->when($ignoreAbsenceId !== null, fn ($q) => $q->where('a.id', '!=', $ignoreAbsenceId))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('time_bank_entries as e')->whereColumn('e.absence_request_id', 'a.id')->where('e.entry_type', 'debit'))
            ->get(['a.starts_at', 'a.ends_at', 'a.hours']);
        foreach ($pending as $p) {
            [$from, $to] = $this->localRange((string) $p->starts_at, (string) $p->ends_at);
            $reserved += $this->minutesFor($employmentId, $from, $to, $p->hours === null ? null : (string) $p->hours);
        }

        return $balance - $reserved;
    }

    /** Descuenta el descanso compensatorio aprobado (idempotente por ausencia). */
    public function debitAbsence(string $absenceId, string $employmentId, string $startsOn, string $endsOn, ?string $hours): void
    {
        DB::transaction(function () use ($absenceId, $employmentId, $startsOn, $endsOn, $hours): void {
            DB::table('employments')->where('id', $employmentId)->lockForUpdate()->value('id');
            if (DB::table('time_bank_entries')->where('absence_request_id', $absenceId)->where('entry_type', 'debit')->exists()) {
                return;
            }
            $minutes = $this->minutesFor($employmentId, $startsOn, $endsOn, $hours);
            if ($minutes <= 0) {
                return;
            }
            $id = (string) DB::table('time_bank_entries')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
                'employment_id' => $employmentId, 'entry_type' => 'debit', 'minutes' => -$minutes, 'effective_on' => $startsOn,
                'absence_request_id' => $absenceId, 'reason' => 'BHO-4',
            ]);
            $this->outbox->record(DomainEventTypes::TIME_BANK_USED, 'time_bank_entry', $id, [
                'time_bank_entry_id' => $id, 'employment_id' => $employmentId, 'absence_request_id' => $absenceId, 'minutes' => -$minutes,
            ]);
        });
    }

    /** Devuelve a la bolsa el descanso de una ausencia compensatoria cancelada (idempotente). */
    public function restoreAbsence(string $absenceId): void
    {
        DB::transaction(function () use ($absenceId): void {
            $debit = DB::table('time_bank_entries')->where('absence_request_id', $absenceId)->where('entry_type', 'debit')->first();
            if ($debit !== null) {
                // El libro es de solo inserción: se bloquea la relación laboral para serializar el reverso.
                DB::table('employments')->where('id', $debit->employment_id)->lockForUpdate()->value('id');
            }
            if ($debit === null || DB::table('time_bank_entries')->where('reverses_entry_id', $debit->id)->exists()) {
                return;
            }
            DB::table('time_bank_entries')->insert(['tenant_id' => TenancyScope::requireTenant(),
                'employment_id' => $debit->employment_id, 'entry_type' => 'reversal', 'minutes' => -((int) $debit->minutes),
                'effective_on' => now((string) (DB::table('current_tenant')->value('timezone') ?? 'America/Lima'))->toDateString(), 'absence_request_id' => $absenceId, 'reverses_entry_id' => $debit->id,
                'reason' => 'BHO-4 · cancelada',
            ]);
        });
    }

    // ------------------------------------------------------------------ Ajustes y vencimiento (BHO-3, BHO-5)

    /**
     * Ajuste manual con motivo (time.time_bank.create): suma o resta minutos. No deja el saldo bajo cero.
     *
     * @return array<string, mixed>
     */
    public function adjust(string $employmentId, int $minutes, string $date, string $reason, ?string $userId): array
    {
        return DB::transaction(function () use ($employmentId, $minutes, $date, $reason, $userId): array {
            DB::table('employments')->where('id', $employmentId)->lockForUpdate()->value('id');
            if ($minutes < 0 && $this->available($employmentId) + $minutes < 0) {
                throw new AyniException('insufficient_time_bank', 422, (string) trans('attendance.time_bank.insufficient', ['available' => self::hm($this->available($employmentId))]));
            }
            $id = (string) DB::table('time_bank_entries')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
                'employment_id' => $employmentId, 'entry_type' => 'adjustment', 'minutes' => $minutes, 'effective_on' => $date,
                'expires_on' => $minutes > 0 ? $this->expiresOn($employmentId, $date, $this->legalEntity($employmentId)) : null,
                'reason' => $reason, 'created_by_user_id' => $userId,
            ]);
            $this->audit->record('time_bank.adjusted', 'time_bank_entry', $id, null, ['employment_id' => $employmentId, 'minutes' => $minutes, 'date' => $date], $reason);

            return $this->entry($id);
        });
    }

    /**
     * BHO-5 · RN-BHO-04 · Lo vencido sin usar se paga: cada lote vencido deja un movimiento «payout» con su tramo que
     * la planilla del periodo que lo contiene recibe como horas extra por pagar. Idempotente: un lote ya pagado no
     * tiene saldo.
     *
     * @return array{lots: int, minutes: int}
     */
    public function expire(?string $today = null): array
    {
        $today ??= now('America/Lima')->toDateString();
        $lots = 0;
        $total = 0;
        $employments = DB::table('time_bank_entries')->whereIn('entry_type', ['credit', 'adjustment'])->where('minutes', '>', 0)
            ->whereNotNull('expires_on')->where('expires_on', '<', $today)->distinct()->pluck('employment_id');
        foreach ($employments as $employmentId) {
            DB::transaction(function () use ($employmentId, $today, &$lots, &$total): void {
                DB::table('employments')->where('id', $employmentId)->lockForUpdate()->value('id');
                foreach ($this->lots((string) $employmentId) as $lot) {
                    if ($lot['remaining'] <= 0 || $lot['expires_on'] === null || $lot['expires_on'] >= $today) {
                        continue;
                    }
                    $id = (string) DB::table('time_bank_entries')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
                        'employment_id' => $employmentId, 'entry_type' => 'payout', 'minutes' => -$lot['remaining'], 'effective_on' => $today,
                        'work_date' => $lot['work_date'], 'tier' => $lot['tier'] ?? 'tier1', 'reverses_entry_id' => $lot['id'], 'reason' => 'RN-BHO-04',
                    ]);
                    $this->outbox->record(DomainEventTypes::TIME_BANK_EXPIRED, 'time_bank_entry', $id, [
                        'time_bank_entry_id' => $id, 'employment_id' => (string) $employmentId, 'minutes' => $lot['remaining'], 'tier' => $lot['tier'] ?? 'tier1',
                    ]);
                    $lots++;
                    $total += $lot['remaining'];
                }
            });
        }

        return ['lots' => $lots, 'minutes' => $total];
    }

    // ------------------------------------------------------------------ Consultas

    public function balance(string $employmentId): int
    {
        return (int) DB::table('time_bank_entries')->where('employment_id', $employmentId)->sum('minutes');
    }

    /**
     * Lotes con saldo: cada abono (o ajuste positivo) menos lo que le corresponde de los usos. Un movimiento negativo
     * que nombra su lote (reverso o pago al vencer) se aplica a ese lote; el resto se aplica a lo que vence antes.
     *
     * @return list<array{id: string, work_date: string|null, tier: string|null, effective_on: string, expires_on: string|null, minutes: int, remaining: int}>
     */
    public function lots(string $employmentId): array
    {
        $entries = DB::table('time_bank_entries')->where('employment_id', $employmentId)->orderBy('effective_on')->orderBy('created_at')->get();
        $lots = [];
        $free = 0;
        foreach ($entries as $e) {
            if ((int) $e->minutes > 0 && $e->reverses_entry_id === null) {
                $lots[(string) $e->id] = [
                    'id' => (string) $e->id, 'work_date' => $e->work_date === null ? null : substr((string) $e->work_date, 0, 10), 'tier' => $e->tier,
                    'effective_on' => substr((string) $e->effective_on, 0, 10), 'expires_on' => $e->expires_on === null ? null : substr((string) $e->expires_on, 0, 10),
                    'minutes' => (int) $e->minutes, 'remaining' => (int) $e->minutes,
                ];
            }
        }
        foreach ($entries as $e) {
            $m = (int) $e->minutes;
            if ($m > 0 && $e->reverses_entry_id === null) {
                continue;
            }
            if ($m > 0) {
                // Devolución de un uso (ausencia cancelada): vuelve a lo que vence antes.
                $free -= $m;

                continue;
            }
            $target = $e->reverses_entry_id === null ? null : (string) $e->reverses_entry_id;
            if ($target !== null && isset($lots[$target])) {
                $take = min(-$m, $lots[$target]['remaining']);
                $lots[$target]['remaining'] -= $take;
                $free += -$m - $take;
            } else {
                $free += -$m;
            }
        }
        uasort($lots, fn (array $a, array $b): int => [$a['expires_on'] ?? '9999-12-31', $a['effective_on']] <=> [$b['expires_on'] ?? '9999-12-31', $b['effective_on']]);
        foreach ($lots as &$lot) {
            if ($free <= 0) {
                break;
            }
            $take = min($free, $lot['remaining']);
            $lot['remaining'] -= $take;
            $free -= $take;
        }
        unset($lot);

        return array_values($lots);
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(string $employmentId, ?string $today = null): array
    {
        $today ??= now('America/Lima')->toDateString();
        $soon = CarbonImmutable::parse($today)->addDays(30)->toDateString();
        $lots = $this->lots($employmentId);
        $expiring = array_values(array_filter($lots, fn (array $l): bool => $l['remaining'] > 0 && $l['expires_on'] !== null && $l['expires_on'] <= $soon));

        return [
            'employment_id' => $employmentId,
            'balance_minutes' => $this->balance($employmentId),
            'available_minutes' => $this->available($employmentId),
            'expiring_minutes' => array_sum(array_column($expiring, 'remaining')),
            'next_expiry' => $expiring === [] ? null : min(array_column($expiring, 'expires_on')),
            'lots' => array_values(array_filter($lots, fn (array $l): bool => $l['remaining'] > 0)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function entry(string $id): array
    {
        $e = DB::table('time_bank_entries')->where('id', $id)->first();
        abort_if($e === null, 404);

        return self::present($e);
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(\stdClass $e): array
    {
        $source = match (true) {
            $e->absence_request_id !== null => ['absence_request', (string) $e->absence_request_id],
            $e->overtime_record_id !== null => ['overtime_record', (string) $e->overtime_record_id],
            $e->reverses_entry_id !== null => ['time_bank_entry', (string) $e->reverses_entry_id],
            default => [null, null],
        };

        return [
            'id' => (string) $e->id,
            'employment_id' => (string) $e->employment_id,
            'date' => substr((string) $e->effective_on, 0, 10),
            'minutes' => (int) $e->minutes,
            'kind' => (string) $e->entry_type,
            'work_date' => $e->work_date === null ? null : substr((string) $e->work_date, 0, 10),
            'tier' => $e->tier,
            'expires_on' => $e->expires_on === null ? null : substr((string) $e->expires_on, 0, 10),
            'reason' => $e->reason,
            'source_type' => $source[0],
            'source_id' => $source[1],
            'created_by_user_id' => $e->created_by_user_id,
        ];
    }

    public static function hm(int $minutes): string
    {
        $sign = $minutes < 0 ? '-' : '';
        $minutes = abs($minutes);

        return sprintf('%s%d:%02d', $sign, intdiv($minutes, 60), $minutes % 60);
    }

    private function lastCredit(string $employmentId, string $date, string $tier): ?string
    {
        $id = DB::table('time_bank_entries')->where('employment_id', $employmentId)->where('work_date', $date)->where('tier', $tier)
            ->where('entry_type', 'credit')->orderByDesc('created_at')->value('id');

        return $id === null ? null : (string) $id;
    }

    private function expiresOn(string $employmentId, string $date, ?string $legalEntity): ?string
    {
        $policy = $this->schedule->policy($employmentId, $date);
        $days = $policy['time_bank_expiry_days'] ?? null;
        $days ??= $this->parameters->value('horas_extra.vencimiento_bolsa_dias', $legalEntity, $date);
        if (! is_numeric($days) || (int) $days <= 0) {
            return null;
        }

        return CarbonImmutable::parse($date)->addDays((int) $days)->toDateString();
    }

    private function legalEntity(string $employmentId): ?string
    {
        $id = DB::table('employments')->where('id', $employmentId)->value('legal_entity_id');

        return $id === null ? null : (string) $id;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function localRange(string $startsAt, string $endsAt): array
    {
        $tz = (string) (DB::table('current_tenant')->value('timezone') ?? 'America/Lima');

        return [CarbonImmutable::parse($startsAt)->setTimezone($tz)->toDateString(), CarbonImmutable::parse($endsAt)->setTimezone($tz)->toDateString()];
    }
}
