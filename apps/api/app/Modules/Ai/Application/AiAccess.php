<?php

namespace App\Modules\Ai\Application;

use App\Modules\Ai\Domain\Ports\AiProvider;
use App\Shared\Exceptions\AyniException;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * IAR-10 · Puerta común de los casos de uso de IA: el plan lo incluye (bandera), la organización lo encendió, uno de
 * los roles del usuario está habilitado y no llegó a su límite de preguntas del periodo. Si el caso de uso no está
 * activo, la función no aparece (RN-IAR-05) y la API lo rechaza (403 feature_not_enabled · 429).
 */
final class AiAccess
{
    public function __construct(private readonly AiUseCaseSettings $settings, private readonly AiProvider $provider) {}

    /**
     * @return array{available: bool, notice: string|null, question_limit: int|null, limit_period: string|null, remaining: int|null}
     */
    public function availability(string $useCase, string $userId): array
    {
        // En producción sin proveedor configurado la IA no aparece: nunca responde el proveedor de prueba a una persona.
        if ($this->provider->isFake() && app()->isProduction()) {
            return ['available' => false, 'notice' => null, 'question_limit' => null, 'limit_period' => null, 'remaining' => null];
        }
        $s = $this->settings->get($useCase);
        $roles = DB::table('user_roles')->where('user_id', $userId)
            ->where(fn ($w) => $w->whereNull('valid_from')->orWhere('valid_from', '<=', LocalDate::string()))
            ->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', LocalDate::string()))
            ->pluck('role_id')->map(fn (mixed $id): string => (string) $id)->all();
        if (! $s['enabled'] || array_intersect($roles, $s['role_ids']) === []) {
            return ['available' => false, 'notice' => null, 'question_limit' => null, 'limit_period' => null, 'remaining' => null];
        }
        $remaining = null;
        if ($s['question_limit'] !== null) {
            $start = match ($s['limit_period']) {
                'week' => now()->startOfWeek(), 'month' => now()->startOfMonth(), default => now()->startOfDay()
            };
            $used = DB::table('ai_interactions')->where('user_id', $userId)->whereIn('use_case', AiUseCaseSettings::LOG_USE_CASES[$useCase] ?? [$useCase])
                ->where('was_blocked', false)->where('occurred_at', '>=', $start)->count();
            $remaining = max(0, $s['question_limit'] - $used);
        }

        return ['available' => true, 'notice' => $s['notice'], 'question_limit' => $s['question_limit'], 'limit_period' => $s['limit_period'], 'remaining' => $remaining];
    }

    /**
     * Exige el caso de uso activo para el usuario y con preguntas disponibles.
     *
     * @return array{available: bool, notice: string|null, question_limit: int|null, limit_period: string|null, remaining: int|null}
     */
    public function require(string $useCase, string $userId): array
    {
        $availability = $this->availability($useCase, $userId);
        if (! $availability['available']) {
            throw new AyniException('feature_not_enabled', 403, (string) trans('errors.feature_not_enabled'), [], ['feature' => AiUseCaseSettings::USE_CASES[$useCase] ?? $useCase]);
        }
        if ($availability['remaining'] === 0) {
            throw new AyniException('ai_question_limit_reached', 429, (string) trans('ai.help.limit_reached'));
        }

        return $availability;
    }
}
