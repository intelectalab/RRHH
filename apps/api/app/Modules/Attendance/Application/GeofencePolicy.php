<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\GeoPoint;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCrew;
use App\Modules\Attendance\Infrastructure\Models\AttendanceGeofence;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * ASI-3 · RN-ASI-07 · Geocercas válidas para una marca de la app: el radio de la sede asignada (ORG-2), las
 * geocercas activas de esa sede y el punto de trabajo de la cuadrilla vigente de la persona (ASI-5). Sin ninguna
 * geocerca configurada no hay restricción de ubicación. Una marca sin ubicación cuenta como fuera.
 */
final class GeofencePolicy
{
    public function __construct(private readonly EmploymentClock $clock) {}

    /**
     * @return list<array{geofence_id: string|null, name: string, latitude: float, longitude: float, radius_m: int}>
     */
    public function zones(string $employmentId, CarbonInterface $at): array
    {
        $context = $this->clock->of($employmentId, $at);
        $localDate = $at->copy()->setTimezone($context['timezone'])->toDateString();
        $zones = $this->siteZones($context['site_id']);

        $crewId = DB::table('attendance_crew_members')->where('employment_id', $employmentId)
            ->where('valid_from', '<=', $localDate)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $localDate))
            ->value('attendance_crew_id');
        $crew = $crewId === null ? null : AttendanceCrew::query()->whereKey($crewId)->where('status', 'active')->first();
        if ($crew instanceof AttendanceCrew) {
            $zones = array_merge($zones, $this->crewZones($crew));
        }

        return $this->unique($zones);
    }

    /**
     * Punto de trabajo de una cuadrilla: su geocerca y, si tiene sede, las zonas de la sede.
     *
     * @return list<array{geofence_id: string|null, name: string, latitude: float, longitude: float, radius_m: int}>
     */
    public function crewZones(AttendanceCrew $crew): array
    {
        $zones = $crew->site_id === null ? [] : $this->siteZones($crew->site_id);
        if ($crew->geofence_id !== null) {
            $g = AttendanceGeofence::query()->whereKey($crew->geofence_id)->where('is_active', true)->first();
            if ($g instanceof AttendanceGeofence) {
                $zones[] = $this->zone($g);
            }
        }

        return $this->unique($zones);
    }

    /**
     * @param  list<array{geofence_id: string|null, name: string, latitude: float, longitude: float, radius_m: int}>  $zones
     * @return array{restricted: bool, inside: bool, geofence_id: string|null, distance_m: int|null}
     */
    public function evaluate(array $zones, ?float $latitude, ?float $longitude): array
    {
        if ($zones === []) {
            return ['restricted' => false, 'inside' => true, 'geofence_id' => null, 'distance_m' => null];
        }
        if ($latitude === null || $longitude === null) {
            return ['restricted' => true, 'inside' => false, 'geofence_id' => null, 'distance_m' => null];
        }
        $point = new GeoPoint($latitude, $longitude);
        $best = null;
        foreach ($zones as $z) {
            $distance = $point->distanceTo(new GeoPoint($z['latitude'], $z['longitude']));
            if ($distance <= $z['radius_m']) {
                return ['restricted' => true, 'inside' => true, 'geofence_id' => $z['geofence_id'], 'distance_m' => (int) round($distance)];
            }
            $outside = $distance - $z['radius_m'];
            if ($best === null || $outside < $best) {
                $best = $outside;
            }
        }

        // $zones no está vacío: siempre hay una distancia mínima.
        return ['restricted' => true, 'inside' => false, 'geofence_id' => null, 'distance_m' => (int) round((float) $best)];
    }

    /**
     * @return list<array{geofence_id: string|null, name: string, latitude: float, longitude: float, radius_m: int}>
     */
    private function siteZones(?string $siteId): array
    {
        if ($siteId === null) {
            return [];
        }
        $zones = [];
        $site = DB::table('sites')->where('id', $siteId)->whereNull('deleted_at')->first(['name', 'latitude', 'longitude', 'geofence_radius_m']);
        if ($site !== null && $site->latitude !== null && $site->longitude !== null && $site->geofence_radius_m !== null) {
            $zones[] = ['geofence_id' => null, 'name' => (string) $site->name, 'latitude' => (float) $site->latitude,
                'longitude' => (float) $site->longitude, 'radius_m' => (int) $site->geofence_radius_m];
        }
        foreach (AttendanceGeofence::query()->where('site_id', $siteId)->where('is_active', true)->orderBy('name')->get() as $g) {
            $zones[] = $this->zone($g);
        }

        return $zones;
    }

    /**
     * @return array{geofence_id: string|null, name: string, latitude: float, longitude: float, radius_m: int}
     */
    private function zone(AttendanceGeofence $g): array
    {
        return ['geofence_id' => (string) $g->id, 'name' => $g->name, 'latitude' => (float) $g->latitude,
            'longitude' => (float) $g->longitude, 'radius_m' => (int) $g->radius_m];
    }

    /**
     * @param  list<array{geofence_id: string|null, name: string, latitude: float, longitude: float, radius_m: int}>  $zones
     * @return list<array{geofence_id: string|null, name: string, latitude: float, longitude: float, radius_m: int}>
     */
    private function unique(array $zones): array
    {
        $seen = [];
        $out = [];
        foreach ($zones as $z) {
            $key = $z['geofence_id'] ?? 'site:'.$z['latitude'].','.$z['longitude'];
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $z;
            }
        }

        return $out;
    }
}
