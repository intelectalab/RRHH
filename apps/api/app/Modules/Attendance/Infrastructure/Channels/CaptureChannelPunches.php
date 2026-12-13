<?php

namespace App\Modules\Attendance\Infrastructure\Channels;

use App\Modules\Attendance\Application\AppPunchCapture;
use App\Shared\Exceptions\AyniException;
use App\Shared\Time\ChannelPunches;
use Carbon\CarbonImmutable;

/**
 * WHA-5 · Marcación desde WhatsApp con la captura de la app (ASI-3): la misma geocerca y política (RN-ASI-07), la
 * misma deduplicación por client_id (el id del mensaje) y el aviso al supervisor si queda fuera de la geocerca.
 */
final class CaptureChannelPunches implements ChannelPunches
{
    public function __construct(private readonly AppPunchCapture $capture) {}

    public function punch(string $employmentId, string $kind, float $latitude, float $longitude, string $clientId, string $userId, string $channel): array
    {
        if (! in_array($kind, ['in', 'out'], true) || $channel !== 'whatsapp') {
            throw new AyniException('validation_failed', 422);
        }
        $result = $this->capture->capture($employmentId, ['kind' => $kind, 'client_id' => $clientId, 'latitude' => $latitude, 'longitude' => $longitude],
            ['user_id' => $userId, 'source_ref' => 'whatsapp', 'method' => 'whatsapp']);
        $punch = $result['punch'];
        $raw = trim((string) ($punch->getRawOriginal('observations') ?? ''), '{}');
        $observations = $raw === '' ? [] : array_map(fn (string $o): string => trim($o, '"'), explode(',', $raw));

        return [
            'id' => (string) $punch->id,
            'created' => $result['created'],
            'kind' => (string) $punch->kind,
            'punched_at' => CarbonImmutable::parse($punch->punched_at)->toIso8601String(),
            'observations' => $observations,
            'outside_geofence' => in_array('outside_geofence', $observations, true),
        ];
    }
}
