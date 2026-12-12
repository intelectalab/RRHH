<?php

namespace App\Shared\Features;

use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * WLB-4 · Funcionalidades del plan contratado por la organización activa (plan_features del plan de su suscripción y
 * complementos de tipo funcionalidad vigentes). La aplicación no ve los planes: los lee por current_plan_features().
 *
 * Una organización sin suscripción (alta manual o contrato fuera de la facturación de la plataforma) no tiene límites
 * de plan: lo contratado se controla solo con sus módulos activos. Con suscripción, una funcionalidad que el plan no
 * trae está apagada; la configuración que dependa de ella se conserva y deja de aplicarse. Se consulta en cada uso
 * (sin caché): un cambio de plan rige desde la siguiente petición.
 */
final class PlanFeatures
{
    public function enabled(string $code): bool
    {
        $state = $this->state();

        return ! $state['billed'] || in_array($code, $state['codes'], true);
    }

    /** @return array{billed: bool, codes: list<string>} */
    public function state(): array
    {
        if (TenancyScope::current() === null) {
            return ['billed' => false, 'codes' => []];
        }
        $billing = DB::selectOne('SELECT current_tenant_billing()::text AS j');
        $decoded = json_decode((string) ($billing->j ?? '{}'), true);
        $billed = is_array($decoded) && is_array($decoded['subscription'] ?? null)
            && ! in_array($decoded['subscription']['status'] ?? '', ['cancelled', 'expired'], true);
        $codes = $billed ? array_values(array_map(fn ($r): string => (string) $r->feature_code, DB::select('SELECT feature_code FROM current_plan_features()'))) : [];

        return ['billed' => $billed, 'codes' => $codes];
    }
}
