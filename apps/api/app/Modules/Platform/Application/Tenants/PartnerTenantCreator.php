<?php

namespace App\Modules\Platform\Application\Tenants;

use App\Shared\Exceptions\AyniException;
use App\Shared\Tenancy\Provisioning\TenantCreator;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Auth\RequestGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * EST-2 · Un estudio contable crea a su organización cliente. La organización se crea igual que desde la consola
 * (TenantAdministration::create, sin actor de plataforma), con la moneda, el idioma y la zona horaria del estudio, marcada como
 * administrada por un estudio y con el vínculo estudio–cliente vigente desde hoy. Las tablas de la plataforma solo
 * se tocan aquí, fuera del contexto de cualquier organización (regla 1).
 */
final class PartnerTenantCreator implements TenantCreator
{
    public function __construct(private readonly TenantAdministration $tenants) {}

    public function createForPartner(string $partnerFirmId, string $countryCode, array $input): array
    {
        $firmTenant = TenancyScope::requireTenant();

        // La organización nueva no conoce al usuario del estudio: se crea como desde la consola, sin actor de organización.
        $guard = Auth::guard('ayni');
        $previous = $guard->user();
        if ($guard instanceof RequestGuard) {
            $guard->forgetUser();
        }
        try {
            return $this->create($partnerFirmId, $countryCode, $input, $firmTenant);
        } finally {
            if ($previous !== null) {
                $guard->setUser($previous);
            }
        }
    }

    /**
     * @param  array{slug: string, name: string, legal_name: string, tax_id: string, admin_name: string, admin_email: string, payroll_regime?: string|null, module_codes: list<string>}  $input
     * @return array{tenant_id: string, slug: string}
     */
    private function create(string $partnerFirmId, string $countryCode, array $input, string $firmTenant): array
    {
        return TenancyScope::runWithoutTenant(function () use ($partnerFirmId, $countryCode, $input, $firmTenant): array {
            $firm = DB::table('partner_firms')->where('id', $partnerFirmId)->where('owner_tenant_id', $firmTenant)
                ->whereNull('deleted_at')->where('status', 'active')->first(['id', 'max_clients']);
            if ($firm === null) {
                throw new AyniException('not_found', 404);
            }
            $active = DB::table('partner_firm_tenants')->where('partner_firm_id', $firm->id)->where('status', 'active')->count();
            if ($firm->max_clients !== null && $active >= (int) $firm->max_clients) {
                throw new AyniException('partner_client_limit', 409, (string) trans('partners.client_limit'));
            }
            $home = DB::table('tenants')->where('id', $firmTenant)->first(['default_currency', 'default_locale', 'timezone']);
            $regime = $input['payroll_regime'] ?? DB::table('labor_regimes')->where('country_code', $countryCode)->where('kind', 'general')->orderBy('code')->value('code');

            return DB::transaction(function () use ($firm, $countryCode, $input, $home, $regime): array {
                $created = $this->tenants->create([
                    'slug' => $input['slug'], 'name' => $input['name'], 'country' => $countryCode,
                    'currency' => $home?->default_currency, 'locale' => $home?->default_locale, 'timezone' => $home?->timezone,
                    'admin_name' => $input['admin_name'], 'admin_email' => $input['admin_email'],
                    'legal_name' => $input['legal_name'], 'tax_id' => $input['tax_id'], 'payroll_regime' => (string) $regime,
                    'module_codes' => $input['module_codes'],
                    'contact_name' => $input['admin_name'], 'contact_email' => $input['admin_email'],
                ], null);
                $tenantId = (string) $created['id'];
                DB::table('tenants')->where('id', $tenantId)->update(['is_partner_managed' => true]);
                DB::table('partner_firm_tenants')->insert([
                    'partner_firm_id' => $firm->id, 'tenant_id' => $tenantId, 'status' => 'active',
                    'since' => LocalDate::string(), 'created_by_firm' => true,
                ]);

                return ['tenant_id' => $tenantId, 'slug' => (string) $input['slug']];
            });
        });
    }
}
