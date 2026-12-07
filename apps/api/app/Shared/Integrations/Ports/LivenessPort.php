<?php

namespace App\Shared\Integrations\Ports;

/**
 * ASI-3 · ADR 0036 (D-16) · Detección de vida en la selfie de marcación: el proveedor indica si la foto es de una
 * persona presente (no una foto de una foto). No compara rostros ni guarda plantillas: el reconocimiento facial
 * completo queda fuera mientras no haya un ADR que lo reemplace.
 */
interface LivenessPort
{
    /**
     * @return array{score: float, reference: string}
     */
    public function check(string $imageBytes, string $mimeType): array;

    public function providerName(): string;

    public function isFake(): bool;
}
