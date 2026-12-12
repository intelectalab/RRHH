<?php

namespace App\Modules\Ai\Domain\Ports;

use App\Modules\Ai\Domain\AiCompletion;
use App\Modules\Ai\Domain\AiPrompt;
use App\Modules\Ai\Domain\AiToolCall;

/**
 * IAR-1 · Puerto del proveedor de IA. El dominio y los casos de uso solo conocen esta interfaz: ningún SDK ni
 * cliente HTTP de un proveedor entra en Domain/ ni en Application/ (regla 8). El proveedor recibe únicamente las
 * fuentes que el caso de uso ya filtró con los permisos del usuario y debe citar solo esas fuentes; el caso de
 * uso descarta cualquier cita fuera de la lista (regla 13: la IA asiste, no decide, y no ve más que el usuario).
 *  - answer(): responde o resume citando las fuentes (ayuda, resúmenes, explicación de métricas).
 *  - draft(): redacta un borrador editable que una persona revisa (IAR-4).
 *  - selectTool(): elige una herramienta tipada de lectura entre las ofrecidas, o ninguna (IAR-6).
 *
 * Decisión A-09 (qué proveedor real se usa) abierta: por ahora solo existe el adaptador falso determinista.
 */
interface AiProvider
{
    public function answer(AiPrompt $prompt): AiCompletion;

    public function draft(AiPrompt $prompt): AiCompletion;

    /**
     * @param  list<array{name: string, description: string, keywords: list<string>}>  $tools
     */
    public function selectTool(string $question, array $tools, string $locale): ?AiToolCall;

    public function name(): string;

    public function isFake(): bool;
}
