<?php

namespace App\Shared\Usage;

use App\Shared\Settings\ParameterResolver;

/**
 * API-3 · RN-API-03 · Llamadas por minuto que admite un token de API. Orden: el límite propio del token (si lo
 * fijó el administrador, nunca por encima del plan), el del plan (tenant_limits «api_requests_per_minute») y, sin
 * plan, el parámetro de la organización api.limite_por_minuto. Superarlo responde 429 rate_limited con Retry-After.
 */
final class ApiRateLimits
{
    public const PLAN_LIMIT = 'api_requests_per_minute';

    private const FALLBACK = 120;

    public function __construct(
        private readonly UsageLimits $limits,
        private readonly ParameterResolver $parameters,
    ) {}

    public function perMinute(?int $tokenLimit): int
    {
        $plan = $this->limits->limit(self::PLAN_LIMIT);
        $planValue = $plan === null || $plan['unlimited'] || $plan['cents'] === null ? null : max(1, intdiv($plan['cents'], 100));
        $base = $planValue ?? max(1, (int) ($this->parameters->value('api.limite_por_minuto') ?? self::FALLBACK));

        return $tokenLimit !== null ? max(1, min($tokenLimit, $base)) : $base;
    }
}
