<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ME-13 · Estado derivado de una marca y marcas que cuentan (RN-ASI-01, RN-ASI-14).
 *
 * Las marcas no se editan: una corrección o una anulación es otra fila que apunta a la original. Cuenta la última
 * versión de cada marca (la original sin corregir o su corrección vigente), nunca una anulación ni una duplicada.
 */
final class PunchLedger
{
    /** @var list<string> */
    public const STATUSES = ['registered', 'with_incident', 'validated', 'replaced', 'duplicate'];

    /**
     * Marcas que cuentan de una relación en un rango (UTC), ordenadas por hora.
     *
     * @return Collection<int, AttendancePunch>
     */
    public function effective(string $employmentId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return $this->effectiveQuery()
            ->where('employment_id', $employmentId)
            ->where('punched_at', '>=', $from)->where('punched_at', '<', $to)
            ->orderBy('punched_at')->orderBy('created_at')->get();
    }

    /**
     * @return Builder<AttendancePunch>
     */
    public function effectiveQuery(): Builder
    {
        return AttendancePunch::query()
            ->where('entry_type', '!=', 'annulment')
            ->where('is_duplicate', false)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('attendance_punches as c')
                ->whereColumn('c.corrects_punch_id', 'attendance_punches.id')
                ->whereColumn('c.tenant_id', 'attendance_punches.tenant_id'));
    }

    /**
     * Ids (de la lista) que ya tienen una corrección o anulación.
     *
     * @param  array<int, string>  $ids
     * @return array<string, true>
     */
    public function replaced(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_fill_keys(AttendancePunch::query()->whereIn('corrects_punch_id', $ids)
            ->pluck('corrects_punch_id')->map(fn ($id): string => (string) $id)->unique()->values()->all(), true);
    }

    public function status(AttendancePunch $punch, bool $replaced): string
    {
        return match (true) {
            $replaced => 'replaced',
            (bool) $punch->is_duplicate => 'duplicate',
            $this->observations($punch) !== [] => 'with_incident',
            default => 'registered',
        };
    }

    /**
     * @return list<string>
     */
    public function observations(AttendancePunch $punch): array
    {
        $raw = $punch->getAttribute('observations');
        if (is_array($raw)) {
            return array_values(array_map('strval', $raw));
        }
        if (! is_string($raw) || $raw === '' || $raw === '{}') {
            return [];
        }

        return array_values(array_filter(array_map(fn (string $v): string => trim($v, '"'), explode(',', trim($raw, '{}'))), fn (string $v): bool => $v !== ''));
    }

    /**
     * Minutos trabajados de una secuencia de marcas: de entrada (o fin de descanso) a salida (o inicio de
     * descanso). Si la última abre un tramo, cuenta hasta $until. El navegador no calcula (regla 11).
     *
     * @param  iterable<AttendancePunch>  $punches  ordenadas por hora
     * @return array{worked_minutes: int, open: bool, last_kind: string|null}
     */
    public function worked(iterable $punches, ?CarbonInterface $until = null): array
    {
        $seconds = 0;
        $openedAt = null;
        $last = null;
        foreach ($punches as $p) {
            $at = CarbonImmutable::parse($p->punched_at);
            $kind = (string) $p->kind;
            $last = $kind;
            if (in_array($kind, ['in', 'break_end'], true)) {
                $openedAt ??= $at;
            } elseif ($openedAt !== null) {
                $seconds += max(0, $at->getTimestamp() - $openedAt->getTimestamp());
                $openedAt = null;
            }
        }
        $open = $openedAt !== null;
        if ($open && $until !== null) {
            $seconds += max(0, $until->getTimestamp() - $openedAt->getTimestamp());
        }

        return ['worked_minutes' => intdiv($seconds, 60), 'open' => $open, 'last_kind' => $last];
    }

    /** Tipo que sigue cuando la marca no lo trae (reloj sin estado o kiosko): alterna entrada y salida. */
    public function nextKind(?string $lastKind): string
    {
        return match ($lastKind) {
            'in', 'break_end' => 'out',
            'break_start' => 'break_end',
            default => 'in',
        };
    }
}
