<?php

namespace App\Shared\Time;

use App\Shared\Exceptions\AyniException;

/**
 * WHA-5 · Contrato público para marcar asistencia desde un canal de mensajería. Lo implementa el módulo de asistencia
 * con la misma captura que la app (ASI-3): geocerca y política de la organización (RN-ASI-07), método permitido y
 * deduplicación por client_id; el medio queda como «whatsapp» con su ubicación (RN-WHA-05).
 */
interface ChannelPunches
{
    /**
     * @param  string  $kind  in | out
     * @return array{id: string, created: bool, kind: string, punched_at: string, observations: list<string>, outside_geofence: bool}
     *
     * @throws AyniException outside_geofence si la política rechaza fuera de la geocerca
     */
    public function punch(string $employmentId, string $kind, float $latitude, float $longitude, string $clientId, string $userId, string $channel): array;
}
