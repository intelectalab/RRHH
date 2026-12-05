<?php

namespace App\Modules\Attendance\Domain;

/**
 * ASI-3 · Punto geográfico (grados decimales WGS84) y distancia sobre la esfera (haversine), suficiente para
 * comparar contra radios de geocerca de decenas o cientos de metros.
 */
final class GeoPoint
{
    private const EARTH_RADIUS_M = 6371008.8;

    public function __construct(public readonly float $latitude, public readonly float $longitude) {}

    public static function valid(float $latitude, float $longitude): bool
    {
        return $latitude >= -90 && $latitude <= 90 && $longitude >= -180 && $longitude <= 180;
    }

    public function distanceTo(GeoPoint $other): float
    {
        $dLat = deg2rad($other->latitude - $this->latitude);
        $dLon = deg2rad($other->longitude - $this->longitude);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($this->latitude)) * cos(deg2rad($other->latitude)) * sin($dLon / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($a)));
    }
}
