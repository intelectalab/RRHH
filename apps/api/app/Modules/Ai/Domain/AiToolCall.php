<?php

namespace App\Modules\Ai\Domain;

/**
 * IAR-6 · Herramienta tipada que el proveedor eligió para una pregunta en lenguaje natural, con sus argumentos.
 * El proveedor solo elige entre las herramientas que se le ofrecen; nunca escribe SQL ni ejecuta nada: la
 * herramienta la ejecuta el caso de uso con los permisos del usuario (RN-IAR-01).
 */
final readonly class AiToolCall
{
    /**
     * @param  array<string, string>  $arguments
     */
    public function __construct(
        public string $tool,
        public array $arguments,
    ) {}
}
