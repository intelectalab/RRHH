<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Forma pública de una marca (esquema TimePunch): estado derivado (ME-13), hora local de la sede y, en el
 * detalle, los datos del registro de asistencia del DS 004-2006-TR (empleador con RUC, trabajador, fecha y
 * hora) y la cadena de correcciones con su autor y motivo.
 */
final class PunchPresenter
{
    public function __construct(private readonly PunchLedger $ledger, private readonly EmploymentClock $clock) {}

    /**
     * @param  iterable<AttendancePunch>  $punches
     * @return list<array<string, mixed>>
     */
    public function many(iterable $punches): array
    {
        $list = [];
        foreach ($punches as $p) {
            $list[] = $p;
        }
        $replaced = $this->ledger->replaced(array_map(fn (AttendancePunch $p): string => (string) $p->id, $list));
        $names = $this->names(array_map(fn (AttendancePunch $p): string => (string) $p->employment_id, $list));

        return array_map(fn (AttendancePunch $p): array => $this->row($p, isset($replaced[(string) $p->id]), $names[(string) $p->employment_id] ?? null), $list);
    }

    /**
     * @return array<string, mixed>
     */
    public function one(AttendancePunch $punch, bool $detail = false): array
    {
        $row = $this->many([$punch])[0];
        if (! $detail) {
            return $row;
        }
        $employer = DB::table('employments as e')->join('legal_entities as l', 'l.id', '=', 'e.legal_entity_id')
            ->where('e.id', $punch->employment_id)->first(['l.id', 'l.legal_name', 'l.tax_id']);
        $row['legal_entity_id'] = $employer === null ? null : (string) $employer->id;
        $row['employer_name'] = $employer?->legal_name;
        $row['employer_tax_id'] = $employer?->tax_id;
        $row['registered_by_name'] = $punch->registered_by_user_id === null ? null
            : DB::table('users')->where('id', $punch->registered_by_user_id)->value('display_name');

        // Cadena: la original y todas sus versiones posteriores, en orden.
        $root = $punch;
        while ($root->corrects_punch_id !== null) {
            $parent = AttendancePunch::query()->find($root->corrects_punch_id);
            if (! $parent instanceof AttendancePunch) {
                break;
            }
            $root = $parent;
        }
        $chain = [$root];
        $cursor = $root;
        while (($next = AttendancePunch::query()->where('corrects_punch_id', $cursor->id)->orderBy('created_at')->first()) instanceof AttendancePunch) {
            $chain[] = $next;
            $cursor = $next;
        }
        $authors = DB::table('users')->whereIn('id', array_filter(array_map(fn (AttendancePunch $p) => $p->registered_by_user_id, $chain)))->pluck('display_name', 'id');
        $row['history'] = array_map(function (array $r) use ($authors): array {
            $r['registered_by_name'] = $r['registered_by_user_id'] === null ? null : ($authors[$r['registered_by_user_id']] ?? null);

            return $r;
        }, count($chain) > 1 ? $this->many($chain) : []);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(AttendancePunch $p, bool $replaced, ?object $who): array
    {
        $at = CarbonImmutable::parse($p->punched_at);
        $tz = $this->clock->of((string) $p->employment_id, $at)['timezone'];
        $local = $at->setTimezone($tz);

        return [
            'id' => (string) $p->id,
            'employment_id' => (string) $p->employment_id,
            'employee_name' => $who === null ? null : trim(($who->first_names ?? '').' '.($who->paternal_surname ?? '').' '.($who->maternal_surname ?? '')),
            'employee_code' => $who === null ? null : ($who->employee_code ?? null),
            'punched_at' => $at->utc()->toIso8601String(),
            'local_date' => $local->toDateString(),
            'local_time' => $local->format('H:i:s'),
            'timezone' => $tz,
            'kind' => (string) $p->kind,
            'method' => (string) $p->method,
            'entry_type' => (string) $p->entry_type,
            'status' => $this->ledger->status($p, $replaced),
            'site_id' => $p->site_id,
            'device_id' => $p->attendance_device_id,
            'is_offline' => (bool) $p->is_offline,
            'device_recorded_at' => $p->device_recorded_at === null ? null : CarbonImmutable::parse($p->device_recorded_at)->utc()->toIso8601String(),
            'client_id' => $p->client_id,
            'corrects_punch_id' => $p->corrects_punch_id,
            'correction_reason' => $p->correction_reason,
            'registered_by_user_id' => $p->registered_by_user_id,
            'observations' => $this->ledger->observations($p),
            'is_duplicate' => (bool) $p->is_duplicate,
            'source_ref' => $p->source_ref,
            // ASI-3 · Sin coordenadas ni foto: solo si cayó dentro de la geocerca y si hay evidencia. La ubicación y la
            // selfie se leen en /time-punches/{id}/evidence con permiso por campo (regla 6) y quedan registradas (regla 7).
            'geofence_id' => $p->geofence_id,
            'within_geofence' => $p->within_geofence === null ? null : (bool) $p->within_geofence,
            'has_location' => $p->latitude !== null,
            'has_selfie' => $p->selfie_file_id !== null,
            'liveness_score' => $p->liveness_score === null ? null : (float) $p->liveness_score,
            'created_at' => CarbonImmutable::parse($p->created_at)->utc()->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, string>  $employmentIds
     * @return array<string, object>
     */
    private function names(array $employmentIds): array
    {
        if ($employmentIds === []) {
            return [];
        }
        $rows = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')
            ->whereIn('e.id', array_values(array_unique($employmentIds)))
            ->get(['e.id', 'e.employee_code', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname']);
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->id] = $r;
        }

        return $out;
    }
}
