<?php

namespace App\Modules\Analytics\Application;

use App\Shared\Features\FeatureFlags;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\ModuleGate;
use Illuminate\Support\Facades\DB;

/**
 * ANA-2 · Catálogo de indicadores (metric_definitions): una definición única visible por indicador (RN-ANA-04).
 *  - Un indicador de un módulo no contratado no aparece (RN-ANA-07).
 *  - Un indicador sensible (costo laboral, distribución salarial, diversidad) exige su permiso; sin él no aparece (RN-ANA-02).
 *  - Los de diversidad, además, solo donde la bandera analytics_diversity está activa para el país (RN-ANA-06).
 */
final class MetricCatalog
{
    public const DIVERSITY_FLAG = 'analytics_diversity';

    public function __construct(private readonly ModuleGate $modules, private readonly FeatureFlags $flags) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function available(EffectivePermissions $permissions): array
    {
        $out = [];
        foreach ($this->all() as $m) {
            if ($this->allowed($m, $permissions)) {
                $out[] = $this->present($m);
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $code, EffectivePermissions $permissions): ?array
    {
        $m = $this->all()[$code] ?? null;

        return $m !== null && $this->allowed($m, $permissions) ? $this->present($m) : null;
    }

    /** El indicador existe en el catálogo (aunque el usuario no lo pueda usar). */
    public function exists(string $code): bool
    {
        return isset($this->all()[$code]);
    }

    /**
     * @return array<string, \stdClass>
     */
    private function all(): array
    {
        /** @var array<string, \stdClass> */
        return DB::table('metric_definitions')->orderBy('sort_order')->orderBy('code')->get()->keyBy('code')->all();
    }

    private function allowed(\stdClass $m, EffectivePermissions $permissions): bool
    {
        if ($m->module_code !== null && ! in_array((string) $m->module_code, ['base', 'core', 'analytics'], true) && ! $this->modules->isEnabled((string) $m->module_code)) {
            return false;
        }
        if ($m->required_permission_code !== null && ! $permissions->has((string) $m->required_permission_code)) {
            return false;
        }

        return $m->category !== 'diversity' || $this->flags->enabled(self::DIVERSITY_FLAG);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $m): array
    {
        return [
            'code' => (string) $m->code,
            'name' => (string) trans('analytics.metrics.'.$m->code.'.name') === 'analytics.metrics.'.$m->code.'.name' ? (string) $m->name : (string) trans('analytics.metrics.'.$m->code.'.name'),
            'formula' => (string) $m->formula_description,
            'source' => $m->source_description,
            'module_code' => $m->module_code,
            'unit' => (string) $m->unit,
            'category' => (string) $m->category,
            'is_sensitive' => (bool) $m->is_sensitive,
            'required_permission_code' => $m->required_permission_code,
            'drill_down' => ! (bool) $m->is_sensitive && ! in_array((string) $m->code, MetricEngine::NO_DRILL_DOWN, true),
        ];
    }
}
