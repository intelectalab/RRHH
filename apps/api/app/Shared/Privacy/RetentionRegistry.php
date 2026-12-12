<?php

namespace App\Shared\Privacy;

/**
 * PRI-6 · Tipos de dato con política de retención que declaran los módulos (registro en el arranque de cada módulo).
 */
final class RetentionRegistry
{
    /** @var array<string, RetentionTarget> */
    private array $targets = [];

    public function register(RetentionTarget $target): void
    {
        $this->targets[$target->type()] = $target;
    }

    public function get(string $type): ?RetentionTarget
    {
        return $this->targets[$type] ?? null;
    }

    /** @return array<string, RetentionTarget> */
    public function all(): array
    {
        ksort($this->targets);

        return $this->targets;
    }
}
