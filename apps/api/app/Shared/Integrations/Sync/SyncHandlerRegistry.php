<?php

namespace App\Shared\Integrations\Sync;

/** INT-1 · Manejadores de sincronización por categoría de conector (se registran al iniciar cada módulo). */
final class SyncHandlerRegistry
{
    /** @var array<string, SyncHandler> */
    private array $handlers = [];

    public function register(SyncHandler $handler): void
    {
        foreach ($handler->categories() as $category) {
            $this->handlers[$category] = $handler;
        }
    }

    public function for(string $category): ?SyncHandler
    {
        return $this->handlers[$category] ?? null;
    }
}
