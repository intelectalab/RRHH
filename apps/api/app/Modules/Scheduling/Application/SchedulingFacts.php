<?php

namespace App\Modules\Scheduling\Application;

use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Vigencia\EffectiveDated;
use Illuminate\Support\Facades\DB;

/**
 * TUR · Datos que el módulo lee de otros módulos por la base (nunca por sus clases): la relación laboral, su
 * asignación vigente (sede y unidad), su régimen, los feriados de su sede, las personas a avisar y los límites
 * legales de jornada y descanso (parámetros con vigencia, regla 4).
 */
final class SchedulingFacts
{
    public const WEEKLY_MAX = 'jornada_maxima_semanal_horas';

    public const DAILY_MAX = 'jornada_maxima_diaria_horas';

    public const MIN_REST = 'descanso_minimo_entre_jornadas_horas';

    /** @var array<string, array<string, mixed>|null> */
    private array $memo = [];

    public function __construct(private readonly LegalParameters $legal) {}

    /**
     * Relación laboral con su asignación vigente a la fecha.
     *
     * @return array{id: string, person_id: string, legal_entity_id: string, status: string, employee_code: string|null, person_name: string, site_id: string|null, org_unit_id: string|null, regime: string|null, country: string}|null
     */
    public function employment(string $employmentId, string $date): ?array
    {
        $key = $employmentId.'|'.$date;
        if (array_key_exists($key, $this->memo)) {
            /** @var array{id: string, person_id: string, legal_entity_id: string, status: string, employee_code: string|null, person_name: string, site_id: string|null, org_unit_id: string|null, regime: string|null, country: string}|null */
            return $this->memo[$key];
        }
        $row = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')
            ->join('legal_entities as l', 'l.id', '=', 'e.legal_entity_id')
            ->where('e.id', $employmentId)->whereNull('e.deleted_at')
            ->first(['e.id', 'e.person_id', 'e.legal_entity_id', 'e.status', 'e.employee_code', 'p.first_names', 'p.paternal_surname', 'l.country_code']);
        if ($row === null) {
            return $this->memo[$key] = null;
        }
        $assignment = DB::table('employment_assignments')->where('employment_id', $employmentId)->whereNull('deleted_at');
        EffectiveDated::applyAsOf($assignment, $date);
        $a = $assignment->first(['site_id', 'org_unit_id']);
        $regime = DB::table('employment_labor_regimes')->where('employment_id', $employmentId);
        EffectiveDated::applyAsOf($regime, $date);

        return $this->memo[$key] = [
            'id' => (string) $row->id,
            'person_id' => (string) $row->person_id,
            'legal_entity_id' => (string) $row->legal_entity_id,
            'status' => (string) $row->status,
            'employee_code' => $row->employee_code === null ? null : (string) $row->employee_code,
            'person_name' => trim($row->first_names.' '.$row->paternal_surname),
            'site_id' => $a?->site_id === null ? null : (string) $a->site_id,
            'org_unit_id' => $a?->org_unit_id === null ? null : (string) $a->org_unit_id,
            'regime' => ($r = $regime->value('labor_regime_code')) === null ? null : (string) $r,
            'country' => (string) $row->country_code,
        ];
    }

    /**
     * Feriado del calendario de la sede (o de los calendarios por defecto) en la fecha.
     *
     * @return array{name: string, kind: string}|null
     */
    public function holiday(?string $siteId, string $date, ?string $scheduleCalendarId = null): ?array
    {
        $calendars = DB::table('holiday_calendars')->whereNull('deleted_at')->where('is_default', true)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $own = $siteId === null ? null : DB::table('sites')->where('id', $siteId)->value('holiday_calendar_id');
        foreach ([$own, $scheduleCalendarId] as $c) {
            if ($c !== null) {
                $calendars[] = (string) $c;
            }
        }
        if ($calendars === []) {
            return null;
        }
        $h = DB::table('holidays')->whereIn('holiday_calendar_id', array_values(array_unique($calendars)))->where('holiday_date', $date)->first(['name', 'kind']);

        return $h === null ? null : ['name' => (string) $h->name, 'kind' => (string) $h->kind];
    }

    /**
     * Usuarios de la persona (para avisos).
     *
     * @return list<string>
     */
    public function usersOf(string $personId): array
    {
        /** @var list<string> */
        return DB::table('users')->where('person_id', $personId)->whereNull('deleted_at')->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
    }

    /**
     * Usuarios de la persona de una relación laboral.
     *
     * @return list<string>
     */
    public function usersOfEmployment(string $employmentId): array
    {
        $person = DB::table('employments')->where('id', $employmentId)->value('person_id');

        return $person === null ? [] : $this->usersOf((string) $person);
    }

    /** País de la organización (para leer los parámetros legales de un horario que aún no tiene trabajador). */
    public function tenantCountry(): string
    {
        return (string) DB::table('current_tenant')->value('country_code');
    }

    /**
     * Límite legal en minutos a la fecha (jornada diaria o semanal, descanso mínimo) con su estado de validación.
     *
     * @return array{code: string, minutes: int|null, pending_validation: bool, legal_source: string|null}
     */
    public function legalMinutes(string $country, string $code, string $date, ?string $regime = null): array
    {
        $p = $this->legal->at($country, $code, $date, $regime);
        $value = $p === null || ! is_numeric($p['value']) ? null : (int) round((float) $p['value'] * 60);

        return ['code' => $code, 'minutes' => $value, 'pending_validation' => $p === null || $p['pending_validation'] || $value === null, 'legal_source' => $p['legal_source'] ?? null];
    }

    public function forget(): void
    {
        $this->memo = [];
    }
}
