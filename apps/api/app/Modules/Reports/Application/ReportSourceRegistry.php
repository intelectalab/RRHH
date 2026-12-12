<?php

namespace App\Modules\Reports\Application;

use App\Modules\Reports\Application\Sources\ReportSource;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\ModuleGate;

/**
 * RPT-2 · Registro de fuentes del constructor. Solo se ofrecen las de módulos contratados y con permiso (RN-RPT-01).
 */
final class ReportSourceRegistry
{
    /** @var array<string, ReportSource> */
    private array $sources = [];

    public function __construct(private readonly ModuleGate $modules) {}

    public function register(ReportSource $source): void
    {
        $this->sources[$source->key()] = $source;
    }

    public function get(string $key): ?ReportSource
    {
        return $this->sources[$key] ?? null;
    }

    public function usable(ReportSource $source, EffectivePermissions $permissions): bool
    {
        return (in_array($source->module(), ['base', 'core'], true) || $this->modules->isEnabled($source->module())) && $permissions->has($source->permission());
    }

    /**
     * @return array<int, ReportSource>
     */
    public function available(EffectivePermissions $permissions): array
    {
        return array_values(array_filter($this->sources, fn (ReportSource $s): bool => $this->usable($s, $permissions)));
    }
}
