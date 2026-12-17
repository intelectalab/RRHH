<?php

namespace App\Modules\Payroll\Infrastructure\Integrations;

use App\Shared\Integrations\Sync\SyncContext;
use App\Shared\Integrations\Sync\SyncHandler;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * INT-2 · Sincronización con el ERP o sistema contable: trae el plan de cuentas (crea las cuentas que falten en la
 * empresa de la integración) y relaciona los centros de costo por código. Un centro de costo del ERP que no existe en
 * GestiaHR se informa como fallido: no se crea solo, porque su jerarquía y vigencia se administran aquí. Los asientos
 * salen por la exportación contable (AccountingExports::deliver).
 */
final class AccountingSyncHandler implements SyncHandler
{
    private const KINDS = ['expense', 'liability', 'asset', 'other'];

    public function categories(): array
    {
        return ['erp', 'accounting'];
    }

    public function resources(): array
    {
        return ['accounts', 'cost_centers'];
    }

    public function direction(string $resource): string
    {
        return 'inbound';
    }

    public function run(SyncContext $context, string $resource): array
    {
        $records = $context->pull($resource)['records'];
        $failed = 0;
        $log = [];
        foreach ($records as $r) {
            $code = trim((string) ($r['code'] ?? ''));
            if ($code === '') {
                $failed++;
                $log[] = ['message' => (string) trans('integrations.sync.no_code')];

                continue;
            }
            $external = (string) ($r['external_id'] ?? $code);
            if ($resource === 'accounts') {
                $id = DB::table('accounting_accounts')->where('code', $code)->whereNull('deleted_at')
                    ->where(fn ($q) => $context->legalEntityId === null ? $q->whereNull('legal_entity_id') : $q->where('legal_entity_id', $context->legalEntityId))->value('id');
                if ($id === null) {
                    $id = DB::table('accounting_accounts')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $context->legalEntityId, 'code' => $code,
                        'name' => mb_substr((string) ($r['name'] ?? $code), 0, 200), 'kind' => in_array($r['kind'] ?? null, self::KINDS, true) ? $r['kind'] : 'other']);
                }
                $context->map('accounting_account', (string) $id, $external, ['code' => $code]);
            } else {
                $id = DB::table('cost_centers')->where('code', $code)->whereNull('deleted_at')
                    ->when($context->legalEntityId !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('legal_entity_id')->orWhere('legal_entity_id', $context->legalEntityId)))->value('id');
                if ($id === null) {
                    $failed++;
                    $log[] = ['key' => $code, 'message' => (string) trans('integrations.sync.cost_center_unknown')];

                    continue;
                }
                $context->map('cost_center', (string) $id, $external, ['code' => $code]);
            }
        }

        return ['total' => count($records), 'failed' => $failed, 'log' => $log];
    }
}
