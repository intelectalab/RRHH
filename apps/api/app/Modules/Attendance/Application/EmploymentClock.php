<?php

namespace App\Modules\Attendance\Application;

use App\Shared\Exceptions\AyniException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Datos de la relación laboral que necesita la marcación: empresa, sede vigente, zona horaria y el día local.
 * Asistencia lee Core HR por tablas (no importa sus modelos).
 */
final class EmploymentClock
{
    /** Estados de la relación que admiten marcas. */
    public const PUNCHABLE = ['active', 'suspended', 'terminating'];

    /** @var array<string, array{legal_entity_id: string|null, site_id: string|null, timezone: string}> */
    private array $memo = [];

    /**
     * @return array{legal_entity_id: string|null, site_id: string|null, timezone: string}
     */
    public function of(string $employmentId, ?CarbonInterface $at = null): array
    {
        $day = ($at ?? CarbonImmutable::now())->toDateString();
        $key = $employmentId.'|'.$day;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $employment = DB::table('employments')->where('id', $employmentId)->first(['legal_entity_id']);
        $site = DB::table('employment_assignments')->where('employment_id', $employmentId)
            ->where('valid_from', '<=', $day)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $day))
            ->whereNull('deleted_at')->orderByDesc('valid_from')->value('site_id');
        $legalEntityId = $employment?->legal_entity_id === null ? null : (string) $employment->legal_entity_id;
        $timezone = $site === null ? null : DB::table('sites')->where('id', $site)->value('timezone');
        $timezone ??= $legalEntityId === null ? null : DB::table('legal_entities')->where('id', $legalEntityId)->value('timezone');

        return $this->memo[$key] = [
            'legal_entity_id' => $legalEntityId,
            'site_id' => $site === null ? null : (string) $site,
            'timezone' => is_string($timezone) && $timezone !== '' ? $timezone : (string) config('app.timezone', 'UTC'),
        ];
    }

    /**
     * Relación laboral propia que marca: la indicada (si es de la persona) o la única activa.
     * Fuera de la persona, 404; sin relación activa, 422.
     */
    public function own(?string $personId, ?string $employmentId = null): string
    {
        if ($personId === null) {
            throw new AyniException('no_employment', 422, (string) trans('attendance.punches.no_employment'));
        }
        $query = DB::table('employments')->where('person_id', $personId)->whereNull('deleted_at')
            ->whereIn('status', self::PUNCHABLE);
        if ($employmentId !== null) {
            $found = (clone $query)->where('id', $employmentId)->value('id');
            if ($found === null) {
                throw new AyniException('not_found', 404, (string) trans('attendance.punches.employment_unknown'));
            }

            return (string) $found;
        }
        $id = $query->orderByDesc('hire_date')->value('id');
        if ($id === null) {
            throw new AyniException('no_employment', 422, (string) trans('attendance.punches.no_employment'));
        }

        return (string) $id;
    }

    /**
     * Límites en UTC del día local de la relación.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}
     */
    public function dayBounds(string $employmentId, ?CarbonInterface $at = null): array
    {
        $tz = $this->of($employmentId, $at)['timezone'];
        $local = CarbonImmutable::instance($at ?? CarbonImmutable::now())->setTimezone($tz);
        $start = $local->startOfDay();

        return [$start->utc(), $start->addDay()->utc(), $local->toDateString()];
    }

    public function forget(): void
    {
        $this->memo = [];
    }
}
