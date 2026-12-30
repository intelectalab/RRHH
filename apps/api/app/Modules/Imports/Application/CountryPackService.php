<?php

namespace App\Modules\Imports\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Setup\CountryPackData;
use App\Shared\Setup\CountryPackInstaller;
use App\Shared\Setup\CountryPackManifest;
use App\Shared\Setup\CountryPackRegistry;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * IMP-4 · Paquetes de configuración inicial del país (packages/country-xx/data/paquete.php).
 *
 * - El paquete declara sus partes; cada parte la siembra su módulo dueño (CountryPackComponent) y dice qué
 *   crea y cuánto de eso ya existe en la organización.
 * - Aplicar es idempotente: solo crea lo que falta, no pisa lo que la organización editó y deja todo
 *   editable en la pantalla real del módulo. Una parte de un módulo no contratado no se aplica.
 * - Queda registrada la versión instalada (tenant_country_packs), con auditoría y el evento
 *   country_pack.applied en la misma transacción.
 */
final class CountryPackService implements CountryPackInstaller
{
    public function __construct(
        private readonly CountryPackRegistry $registry,
        private readonly ModuleGate $modules,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * Paquetes disponibles para el país de la organización, con su contenido y lo instalado.
     *
     * @return list<array<string, mixed>>
     */
    public function available(): array
    {
        $country = $this->country();
        $manifest = self::manifest($country);

        return $manifest === null ? [] : [$this->present($country, $manifest)];
    }

    /**
     * @return array{pack: array<string, mixed>, created: array<string, int>}
     */
    public function apply(string $code, ?string $userId): array
    {
        $country = $this->country();
        $manifest = self::manifest($country);
        if ($manifest === null || $manifest['code'] !== $code) {
            throw new AyniException('not_found', 404);
        }

        $created = DB::transaction(function () use ($country, $manifest, $userId): array {
            $before = DB::table('tenant_country_packs')->where('country_pack_code', $manifest['code'])->whereNull('legal_entity_id')->first();
            $created = [];
            foreach ($manifest['components'] as $part) {
                $component = $this->registry->get($part);
                if ($component === null || ! $this->modules->isEnabled($component->moduleCode())) {
                    continue;
                }
                $was = $component->present($country);
                $component->apply($country, $userId);
                $created[$part] = max(0, $component->present($country) - $was);
            }
            $values = ['installed_version' => $manifest['version'], 'installed_at' => now(), 'status' => 'active', 'updated_at' => now()];
            if ($before instanceof \stdClass) {
                DB::table('tenant_country_packs')->where('id', $before->id)->update($values);
                $id = (string) $before->id;
            } else {
                $id = (string) DB::table('tenant_country_packs')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
                    'country_pack_code' => $manifest['code'], 'legal_entity_id' => null] + $values);
            }
            $this->audit->record('country_pack.applied', 'tenant_country_pack', $id,
                $before instanceof \stdClass ? ['installed_version' => $before->installed_version] : null,
                ['country_pack_code' => $manifest['code'], 'installed_version' => $manifest['version'], 'created' => $created]);
            $this->outbox->record(DomainEventTypes::COUNTRY_PACK_APPLIED, 'tenant_country_pack', $id,
                ['country_pack_code' => $manifest['code'], 'version' => $manifest['version'], 'created' => $created]);

            return $created;
        });

        return ['pack' => $this->present($country, $manifest), 'created' => $created];
    }

    /**
     * PAI-1 · Todos los paquetes de país del producto con su manifiesto validado contra el contrato y las empresas
     * de la organización donde está activo cada uno.
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        $out = [];
        foreach (CountryPackData::countries() as $country) {
            $manifest = CountryPackManifest::forCountry($country);
            if ($manifest !== null) {
                $out[] = $this->presentContract($country, $manifest);
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function contract(string $code): array
    {
        foreach (CountryPackData::countries() as $country) {
            $manifest = CountryPackManifest::forCountry($country);
            if ($manifest !== null && ($manifest['code'] ?? null) === $code) {
                return $this->presentContract($country, $manifest) + ['changelog' => $manifest['changelog'], 'pending_validation' => $manifest['por_validar']];
            }
        }
        throw new AyniException('not_found', 404);
    }

    /**
     * PAI-1 · RN-PAI-02 · Activa el paquete para una empresa de su mismo país: instala lo que falta (sin pisar lo que
     * la organización editó, RN-PAI-04) con los datos de ese país y registra la versión por empresa.
     *
     * @return array<string, mixed>
     */
    public function activate(string $code, string $legalEntityId, ?string $userId): array
    {
        $pack = $this->contract($code);
        $country = (string) $pack['country_code'];
        $manifest = CountryPackManifest::forCountry($country) ?? [];
        if ($pack['contract_errors'] !== []) {
            throw new AyniException('country_pack_invalid', 422, (string) trans('imports.packs.invalid', ['errors' => implode(', ', $pack['contract_errors'])]));
        }
        $entity = DB::table('legal_entities')->where('id', $legalEntityId)->whereNull('deleted_at')->first(['id', 'country_code']);
        if ($entity === null) {
            throw new AyniException('validation_failed', 422, (string) trans('imports.packs.unknown_entity'),
                [['field' => 'legal_entity_id', 'rule' => 'exists', 'message' => (string) trans('imports.packs.unknown_entity')]]);
        }
        if (strtoupper((string) $entity->country_code) !== $country) {
            throw new AyniException('country_mismatch', 422, (string) trans('imports.packs.country_mismatch'),
                [['field' => 'legal_entity_id', 'rule' => 'country', 'message' => (string) trans('imports.packs.country_mismatch')]]);
        }

        DB::transaction(function () use ($manifest, $country, $legalEntityId, $userId, $code): void {
            $created = [];
            foreach ((array) $manifest['components'] as $part) {
                $component = $this->registry->get((string) $part);
                if ($component === null || ! $this->modules->isEnabled($component->moduleCode())) {
                    continue;
                }
                $was = $component->present($country);
                $component->apply($country, $userId);
                $created[(string) $part] = max(0, $component->present($country) - $was);
            }
            $before = DB::table('tenant_country_packs')->where('country_pack_code', $code)->where('legal_entity_id', $legalEntityId)->first();
            $values = ['installed_version' => (string) $manifest['version'], 'installed_at' => now(), 'status' => 'active', 'updated_at' => now()];
            if ($before instanceof \stdClass) {
                DB::table('tenant_country_packs')->where('id', $before->id)->update($values);
                $id = (string) $before->id;
            } else {
                $id = (string) DB::table('tenant_country_packs')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
                    'country_pack_code' => $code, 'legal_entity_id' => $legalEntityId] + $values);
            }
            $this->audit->record('country_pack.activated', 'tenant_country_pack', $id,
                $before instanceof \stdClass ? ['installed_version' => $before->installed_version] : null,
                ['country_pack_code' => $code, 'legal_entity_id' => $legalEntityId, 'installed_version' => $manifest['version'], 'created' => $created]);
            $this->outbox->record(DomainEventTypes::COUNTRY_PACK_ACTIVATED, 'tenant_country_pack', $id,
                ['country_pack_code' => $code, 'version' => (string) $manifest['version'], 'legal_entity_id' => $legalEntityId]);
        });

        return $this->contract($code);
    }

    /**
     * @param  array<mixed>  $manifest
     * @return array<string, mixed>
     */
    private function presentContract(string $country, array $manifest): array
    {
        $code = (string) ($manifest['code'] ?? '');
        $active = DB::table('tenant_country_packs as t')->leftJoin('legal_entities as e', 'e.id', '=', 't.legal_entity_id')
            ->where('t.country_pack_code', $code)->where('t.status', 'active')
            ->get(['t.legal_entity_id', 'e.legal_name', 't.installed_version', 't.installed_at'])
            ->map(fn ($r): array => ['legal_entity_id' => $r->legal_entity_id, 'legal_name' => $r->legal_name, 'installed_version' => (string) $r->installed_version,
                'installed_at' => (string) $r->installed_at])->values()->all();

        return [
            'code' => $code, 'country_code' => $country, 'name' => (string) trans('imports.packs.names.'.$code),
            'version' => (string) ($manifest['version'] ?? ''), 'released_on' => (string) ($manifest['released_on'] ?? ''),
            'components' => array_values((array) ($manifest['components'] ?? [])), 'payroll_available' => ($manifest['payroll'] ?? false) === true,
            'norms' => (array) ($manifest['norms'] ?? []), 'pending_validation_count' => count((array) ($manifest['por_validar'] ?? [])),
            'contract_errors' => CountryPackManifest::errors($manifest, $country), 'active_in' => $active,
            'status' => $active === [] ? 'available' : 'active',
        ];
    }

    public function applyDefault(?string $userId): ?array
    {
        $manifest = self::manifest($this->country());
        if ($manifest === null) {
            return null;
        }
        $this->apply($manifest['code'], $userId);

        return ['code' => $manifest['code'], 'version' => $manifest['version']];
    }

    /**
     * @return array{code: string, version: string, released_on: string, components: list<string>, changelog: array<string, string>, por_validar: list<string>}|null
     */
    public static function manifest(string $country): ?array
    {
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            return null;
        }
        $file = base_path('packages/country-'.strtolower($country).'/data/paquete.php');
        if (! is_file($file)) {
            return null;
        }

        /** @var array{code: string, version: string, released_on: string, components: list<string>, changelog: array<string, string>, por_validar: list<string>} */
        return require $file;
    }

    /**
     * @param  array{code: string, version: string, released_on: string, components: list<string>, changelog: array<string, string>, por_validar: list<string>}  $manifest
     * @return array<string, mixed>
     */
    private function present(string $country, array $manifest): array
    {
        $installed = DB::table('tenant_country_packs')->where('country_pack_code', $manifest['code'])->whereNull('legal_entity_id')->first();
        $components = [];
        foreach ($manifest['components'] as $part) {
            $component = $this->registry->get($part);
            if ($component === null) {
                continue;
            }
            $items = $component->items($country);
            $components[] = [
                'code' => $part,
                'name' => (string) trans('imports.packs.components.'.$part),
                'module_code' => $component->moduleCode(),
                'module_enabled' => $this->modules->isEnabled($component->moduleCode()),
                'items' => $items,
                'total' => count($items),
                'present' => $component->present($country),
                'link' => $component->link(),
            ];
        }

        return [
            'code' => $manifest['code'],
            'name' => (string) trans('imports.packs.names.'.$manifest['code']),
            'country_code' => $country,
            'version' => $manifest['version'],
            'released_on' => $manifest['released_on'],
            'changelog' => $manifest['changelog'],
            'pending_validation' => $manifest['por_validar'],
            'installed_version' => $installed instanceof \stdClass ? (string) $installed->installed_version : null,
            'installed_at' => $installed instanceof \stdClass ? (string) $installed->installed_at : null,
            'update_available' => $installed instanceof \stdClass && version_compare((string) $installed->installed_version, $manifest['version'], '<'),
            'components' => $components,
        ];
    }

    /** P-22 · Las plantillas del país están aplicadas y en su última versión (una versión nueva reabre el paso). */
    public function upToDate(): bool
    {
        $packs = $this->available();

        return $packs !== [] && array_filter($packs, fn (array $p): bool => $p['installed_version'] === null || $p['update_available'] === true) === [];
    }

    private function country(): string
    {
        return (string) (DB::table('current_tenant')->value('country_code') ?? '');
    }
}
