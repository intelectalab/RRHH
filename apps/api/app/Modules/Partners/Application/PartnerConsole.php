<?php

namespace App\Modules\Partners\Application;

use App\Modules\Partners\Infrastructure\ClientSnapshot;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Setup\CountryPackInstaller;
use App\Shared\Tenancy\Provisioning\TenantCreator;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * EST-1 · EST-2 · Consola del estudio contable: cartera de clientes con su estado (solo estados y fechas, RN-EST-05),
 * cambio rápido de cliente con un enlace de un solo uso hacia la organización cliente, y alta de clientes nuevos con
 * las plantillas del país y la delegación al estudio ya registrada.
 */
final class PartnerConsole
{
    /** Rol de sistema con el que el estudio opera a los clientes que él mismo crea. */
    private const CREATED_CLIENT_ROLE = 'payroll';

    public function __construct(
        private readonly PartnerFirms $firms,
        private readonly ClientWorkspace $workspace,
        private readonly ClientSnapshot $snapshot,
        private readonly TenantCreator $creator,
        private readonly CountryPackInstaller $packs,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function clients(): array
    {
        $firm = $this->firms->ensureFirm();
        $out = [];
        foreach ($this->firms->links() as $link) {
            $out[] = $this->present($firm, $link);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $tenantId): array
    {
        $firm = $this->firms->ensureFirm();

        return $this->present($firm, $this->firms->activeLink($tenantId));
    }

    /**
     * Enlace de un solo uso para entrar al cliente con la cuenta delegada (vence en estudio.ingreso_minutos).
     *
     * @param  array{id: string, name: string, email: string|null}  $firmUser
     * @return array{tenant_id: string, entry_url: string, expires_at: string}
     */
    public function enter(string $tenantId, array $firmUser, Request $request): array
    {
        $firm = $this->firms->ensureFirm();
        $link = $this->firms->activeLink($tenantId);
        $minutes = (int) ($this->parameters->value('estudio.ingreso_minutos') ?? 10);
        $token = Str::random(64);
        $expires = now()->addMinutes(max(1, $minutes));
        $this->workspace->asDelegate($tenantId, $firm, $firmUser, function (string $userId, \stdClass $grant) use ($token, $expires, $firmUser): void {
            DB::transaction(function () use ($userId, $grant, $token, $expires, $firmUser): void {
                DB::table('partner_sessions')->insert([
                    'tenant_id' => TenancyScope::requireTenant(), 'partner_access_grant_id' => $grant->id, 'user_id' => $userId,
                    'firm_user_id' => $firmUser['id'], 'entry_token_hash' => hash('sha256', $token), 'expires_at' => $expires,
                ]);
                $this->audit->record('partner.entry_link_issued', 'partner_access_grant', (string) $grant->id, null, ['user_id' => $userId, 'expires_at' => $expires->toIso8601String()]);
            });
        });
        $this->audit->record('partner.client_entered', 'partner_client', $tenantId, null, ['tenant' => $link['name']]);

        return ['tenant_id' => $tenantId, 'entry_url' => $this->entryUrl($link['slug'], $token, $request), 'expires_at' => $expires->toIso8601String()];
    }

    /**
     * EST-2 · Alta de un cliente por el estudio: organización nueva con las plantillas de su país (paquete de país),
     * delegación al estudio con el rol de planilla y vínculo vigente desde hoy. RN-EST-07: no pasa del límite.
     *
     * @param  array{slug: string, name: string, legal_name: string, tax_id: string, admin_name: string, admin_email: string, payroll_regime?: string|null}  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId): array
    {
        $firm = $this->firms->ensureFirm();
        $firmName = (string) (DB::table('legal_entities')->whereNull('deleted_at')->orderBy('created_at')->value('legal_name') ?? DB::table('current_tenant')->value('name'));
        $country = (string) DB::table('current_tenant')->value('country_code');
        $modules = array_values(DB::table('modules')->whereIn('code', ['core', 'payroll'])->pluck('code')->map(fn ($c): string => (string) $c)->all());
        $created = $this->creator->createForPartner($firm, $country, $input + ['module_codes' => $modules]);

        TenancyScope::runAs($created['tenant_id'], function () use ($firm, $firmName): void {
            // El primer administrador lo creó el alta de la organización (queda invitado con su correo).
            $admin = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->join('users as u', 'u.id', '=', 'ur.user_id')
                ->where('r.system_role_code', 'admin_empresa')->whereNull('u.deleted_at')->orderBy('u.created_at')->value('u.id');
            $role = DB::table('roles')->where('system_role_code', self::CREATED_CLIENT_ROLE)->whereNull('deleted_at')->value('id');
            if ($admin === null || $role === null) {
                throw new AyniException('partner_client_setup_failed', 422, (string) trans('partners.client_setup_failed'));
            }
            // Régimen general del país salvo que el estudio indique otro al crear al cliente.
            $this->packs->applyDefault(null);
            $grant = (string) DB::table('partner_access_grants')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'partner_firm_id' => $firm, 'role_id' => $role, 'granted_by_user_id' => $admin,
                'granted_at' => now(), 'firm_name' => mb_substr($firmName, 0, 200),
            ]);
            $this->audit->record('partner.access_granted', 'partner_access_grant', $grant, null, ['partner_firm_id' => $firm, 'role_id' => $role, 'created_by_firm' => true]);
            $this->outbox->record(DomainEventTypes::PARTNER_CLIENT_LINKED, 'partner_access_grant', $grant, ['partner_firm_id' => $firm, 'grant_id' => $grant, 'role_id' => $role]);
        });
        $this->audit->record('partner.client_created', 'partner_client', $created['tenant_id'], null, ['name' => $input['name'], 'slug' => $created['slug']]);

        return $this->show($created['tenant_id']);
    }

    /**
     * @param  array{tenant_id: string, slug: string, name: string, status: string, since: string|null, ended_on: string|null, created_by_firm: bool}  $link
     * @return array<string, mixed>
     */
    private function present(string $firm, array $link): array
    {
        $summary = $link['status'] === 'active' ? $this->workspace->read($link['tenant_id'], $firm, fn (): array => $this->snapshot->summary()) : null;

        return $link + [
            'access' => $summary === null ? 'revoked' : 'active',
            'headcount' => $summary['headcount'] ?? null,
            'payroll_period' => $summary['payroll_period'] ?? null,
            'payroll_status' => $summary['payroll_status'] ?? null,
            'pending_filings' => $summary['pending_filings'] ?? null,
            'next_deadline' => $summary['next_deadline'] ?? null,
            'compliance' => $summary['compliance'] ?? null,
        ];
    }

    /** Host de la organización cliente con el token en el fragmento (no viaja a los registros del servidor). */
    private function entryUrl(string $slug, string $token, Request $request): string
    {
        $origin = (string) ($request->headers->get('Origin') ?: $request->getSchemeAndHttpHost());
        $parts = parse_url($origin) ?: [];
        $scheme = (string) ($parts['scheme'] ?? 'https');
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$slug.'.'.config('tenancy.base_domain').$port.'/estudio/entrar#t='.$token;
    }
}
