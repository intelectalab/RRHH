<?php

namespace App\Modules\Partners\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * EST-1 · La organización con el módulo «Estudio contable» es la consola del estudio: su ficha de estudio (nombre,
 * RUC de su empresa principal, límite de clientes del parámetro estudio.max_clientes) se mantiene al día en la
 * plataforma y desde ella se lee la lista de organizaciones que lo autorizaron. Todo pasa por funciones de base de
 * datos que solo exponen lo de la organización activa.
 */
final class PartnerFirms
{
    public function __construct(private readonly ParameterResolver $parameters) {}

    public function ensureFirm(): string
    {
        TenancyScope::requireTenant();
        $tenant = DB::table('current_tenant')->first(['name', 'country_code']);
        $email = DB::table('users')->whereNull('deleted_at')->whereNotNull('email')->orderBy('created_at')->value('email');
        $entity = DB::table('legal_entities')->whereNull('deleted_at')->orderBy('created_at')->first(['legal_name', 'tax_id', 'country_code']);
        $max = $this->parameters->value('estudio.max_clientes');

        return (string) DB::selectOne('SELECT partner_firm_sync(?, ?, ?, ?, ?) AS id', [
            (string) ($entity->legal_name ?? $tenant->name ?? ''), $entity?->tax_id, $entity->country_code ?? $tenant?->country_code,
            is_string($email) ? $email : null, is_numeric($max) ? (int) $max : null,
        ])->id;
    }

    /**
     * Organizaciones vinculadas al estudio (activas y revocadas), con su vigencia.
     *
     * @return list<array{tenant_id: string, slug: string, name: string, status: string, since: string|null, ended_on: string|null, created_by_firm: bool}>
     */
    public function links(): array
    {
        $this->ensureFirm();

        return array_values(array_map(fn ($r): array => [
            'tenant_id' => (string) $r->tenant_id, 'slug' => (string) $r->slug, 'name' => (string) $r->name, 'status' => (string) $r->status,
            'since' => $r->since === null ? null : (string) $r->since, 'ended_on' => $r->ended_on === null ? null : (string) $r->ended_on,
            'created_by_firm' => (bool) $r->created_by_firm,
        ], DB::select('SELECT * FROM partner_firm_clients()')));
    }

    /**
     * Vínculo activo con esa organización; 404 si el estudio no la tiene autorizada (RN-EST-01).
     *
     * @return array{tenant_id: string, slug: string, name: string, status: string, since: string|null, ended_on: string|null, created_by_firm: bool}
     */
    public function activeLink(string $tenantId): array
    {
        foreach ($this->links() as $link) {
            if ($link['tenant_id'] === $tenantId && $link['status'] === 'active') {
                return $link;
            }
        }
        throw new AyniException('not_found', 404);
    }
}
