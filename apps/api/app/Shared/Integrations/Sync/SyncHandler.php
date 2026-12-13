<?php

namespace App\Shared\Integrations\Sync;

/**
 * INT-1 · Sincronización de una categoría de conectores. Cada módulo dueño de los datos registra la suya en
 * SyncHandlerRegistry (Asistencia los relojes, Planilla los bancos y la contabilidad, Selección las evaluaciones,
 * Aprendizaje los cursos externos): el marco de integraciones no conoce los datos ni a los proveedores.
 */
interface SyncHandler
{
    /** @return list<string> categorías del catálogo que atiende */
    public function categories(): array;

    /** @return list<string> recursos que sincroniza, en el orden en que corren si no se pide uno */
    public function resources(): array;

    /** inbound u outbound */
    public function direction(string $resource): string;

    /**
     * @return array{total: int, failed: int, log: list<array<string, mixed>>}
     */
    public function run(SyncContext $context, string $resource): array;
}
