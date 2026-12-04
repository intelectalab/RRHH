<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\Cidr;
use App\Modules\Attendance\Infrastructure\Models\AttendanceAllowedNetwork;

/**
 * ASI-2 · Política de la marcación web: si la empresa o la sede del colaborador tienen redes permitidas, la
 * marca hecha desde otra red se registra observada («outside_network»), no se descarta. Sin redes
 * configuradas no hay restricción de red.
 */
final class WebPunchPolicy
{
    /**
     * @return array{restricted: bool, inside: bool}
     */
    public function network(?string $legalEntityId, ?string $siteId, ?string $ip): array
    {
        $networks = AttendanceAllowedNetwork::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('legal_entity_id')->orWhere('legal_entity_id', $legalEntityId))
            ->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $siteId))
            ->pluck('cidr');
        if ($networks->isEmpty()) {
            return ['restricted' => false, 'inside' => true];
        }
        foreach ($networks as $cidr) {
            if (Cidr::contains((string) $cidr, $ip)) {
                return ['restricted' => true, 'inside' => true];
            }
        }

        return ['restricted' => true, 'inside' => false];
    }
}
