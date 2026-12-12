<?php

namespace App\Modules\WhiteLabel\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Branding\BrandingResolver as Resolver;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Features\PlanFeatures;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WLB-2 · Dominio propio. La tabla de dominios es de la plataforma: la organización la ve y la cambia solo por las
 * funciones SECURITY DEFINER que nunca tocan dominios ajenos.
 *
 * - Un dominio nuevo nace sin verificar y no resuelve la organización (RN-WLB-03); se verifica con un registro TXT
 *   «_gestiahr-verification.<dominio>» que contiene el código de la organización (puerto DNS, falso fuera de producción).
 * - El principal es el que se usa; los demás dominios de la organización siguen funcionando y redirigen al principal.
 * - Sin la funcionalidad del plan, el dominio propio queda guardado pero no se usa: el canónico vuelve al subdominio.
 */
final class Domains
{
    public const TXT_PREFIX = '_gestiahr-verification.';

    public function __construct(
        private readonly PlanFeatures $features,
        private readonly IntegrationManager $integrations,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return array_map(fn (\stdClass $d): array => $this->present($d), $this->rows());
    }

    /** @return array<string, mixed> */
    public function add(mixed $domain): array
    {
        $this->requireFeature();
        $domain = is_string($domain) ? mb_strtolower(trim($domain)) : '';
        if (! preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) {
            throw Branding::invalid('domain', (string) trans('white_label.errors.domain_format'));
        }
        $token = Str::lower(Str::random(32));
        try {
            $id = DB::transaction(function () use ($domain, $token): string {
                $id = (string) DB::selectOne('SELECT add_current_tenant_domain(?, ?) AS id', [$domain, $token])->id;
                $this->audit->record('branding.domain_added', 'TenantDomain', $id, null, ['domain' => $domain]);

                return $id;
            });
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'uq_tenant_domains_domain')) {
                throw new AyniException('domain_taken', 409, (string) trans('white_label.errors.domain_taken'));
            }
            throw $e;
        }

        return $this->present($this->find($id));
    }

    /** @return array<string, mixed> */
    public function verify(string $id): array
    {
        $this->requireFeature();
        $d = $this->find($id);
        if ($d->kind !== 'custom' || $d->verified_at !== null) {
            throw new InvalidTransitionException('verified', [], (string) trans('white_label.errors.already_verified'));
        }
        $records = $this->integrations->dns()->txtRecords(self::TXT_PREFIX.$d->domain);
        $ok = in_array((string) $d->verification_token, array_map('trim', $records), true);
        DB::transaction(function () use ($id, $ok, $d): void {
            DB::statement('SELECT check_current_tenant_domain(?, ?)', [$id, $ok]);
            $this->audit->record('branding.domain_checked', 'TenantDomain', $id, null, ['domain' => $d->domain, 'verified' => $ok]);
            if ($ok) {
                $this->outbox->record(DomainEventTypes::DOMAIN_VERIFIED, 'tenant_domain', $id, ['domain_id' => $id, 'domain' => (string) $d->domain]);
            }
        });
        if (! $ok) {
            throw new AyniException('verification_failed', 422, (string) trans('white_label.errors.verification_failed', ['name' => self::TXT_PREFIX.$d->domain]),
                [['field' => 'domain', 'rule' => 'dns', 'message' => (string) trans('white_label.errors.verification_failed', ['name' => self::TXT_PREFIX.$d->domain])]]);
        }

        return $this->present($this->find($id));
    }

    /** @return array<string, mixed> */
    public function makePrimary(string $id): array
    {
        $d = $this->find($id);
        if ($d->kind === 'custom') {
            $this->requireFeature();
        }
        if ($d->is_primary) {
            throw new InvalidTransitionException('primary', [], (string) trans('white_label.errors.already_primary'));
        }
        if ($d->kind === 'custom' && $d->verified_at === null) {
            throw new InvalidTransitionException('unverified', ['verify'], (string) trans('white_label.errors.not_verified'));
        }
        DB::transaction(function () use ($id, $d): void {
            DB::statement('SELECT set_current_tenant_primary_domain(?)', [$id]);
            $this->audit->record('branding.domain_primary', 'TenantDomain', $id, null, ['domain' => $d->domain]);
        });

        return $this->present($this->find($id));
    }

    /** @return array<string, mixed> */
    public function remove(string $id): array
    {
        $d = $this->find($id);
        if ($d->kind !== 'custom' || $d->is_primary) {
            throw new AyniException('domain_in_use', 409, (string) trans('white_label.errors.domain_in_use'));
        }
        DB::transaction(function () use ($id, $d): void {
            DB::statement('SELECT remove_current_tenant_domain(?)', [$id]);
            $this->audit->record('branding.domain_removed', 'TenantDomain', $id, ['domain' => $d->domain], null);
        });

        return ['id' => $id, 'domain' => $d->domain, 'removed' => true];
    }

    /**
     * Host por el que debe entrar la organización: el principal; si es un dominio propio y el plan ya no lo trae, el
     * subdominio de la plataforma.
     */
    public function canonicalHost(): ?string
    {
        $rows = $this->rows();
        $primary = collect($rows)->first(fn (\stdClass $d): bool => (bool) $d->is_primary);
        if ($primary !== null && ($primary->kind === 'subdomain' || ($primary->verified_at !== null && $this->features->enabled(Resolver::FEATURE_DOMAIN)))) {
            return (string) $primary->domain;
        }
        $sub = collect($rows)->first(fn (\stdClass $d): bool => $d->kind === 'subdomain');

        return $sub === null ? null : (string) $sub->domain;
    }

    public function isOwnDomain(string $host): bool
    {
        return collect($this->rows())->contains(fn (\stdClass $d): bool => (string) $d->domain === $host);
    }

    // ---------- Internos ----------

    private function requireFeature(): void
    {
        if (! $this->features->enabled(Resolver::FEATURE_DOMAIN)) {
            throw new AyniException('plan_feature_required', 403, (string) trans('white_label.errors.plan_feature', ['feature' => (string) trans('white_label.features.'.str_replace('.', '_', Resolver::FEATURE_DOMAIN))]),
                [], ['feature' => Resolver::FEATURE_DOMAIN]);
        }
    }

    /** @return list<\stdClass> */
    private function rows(): array
    {
        /** @var list<\stdClass> */
        return DB::select('SELECT * FROM current_tenant_domains()');
    }

    private function find(string $id): \stdClass
    {
        $d = collect($this->rows())->first(fn (\stdClass $d): bool => (string) $d->id === $id);
        if ($d === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $d;
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $d): array
    {
        $custom = $d->kind === 'custom';
        $actions = [];
        if ($custom && $d->verified_at === null) {
            $actions[] = 'verify';
        }
        if (! $d->is_primary && (! $custom || $d->verified_at !== null)) {
            $actions[] = 'make-primary';
        }
        if ($custom && ! $d->is_primary) {
            $actions[] = 'remove';
        }

        return ['id' => (string) $d->id, 'domain' => $d->domain, 'kind' => $d->kind, 'is_primary' => (bool) $d->is_primary,
            'verified' => ! $custom || $d->verified_at !== null,
            'verified_at' => $d->verified_at === null ? null : CarbonImmutable::parse((string) $d->verified_at)->toIso8601String(),
            'last_checked_at' => $d->last_checked_at === null ? null : CarbonImmutable::parse((string) $d->last_checked_at)->toIso8601String(),
            'verification' => $custom && $d->verified_at === null ? ['type' => 'TXT', 'name' => self::TXT_PREFIX.$d->domain, 'value' => $d->verification_token] : null,
            'active' => ! $custom || ($d->verified_at !== null && $this->features->enabled(Resolver::FEATURE_DOMAIN)),
            'allowed_actions' => $actions];
    }
}
