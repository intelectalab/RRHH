<?php

namespace App\Shared\Ai;

/**
 * WEB-10 · Contrato para responder con IA solo a partir de contenido público (sin organización ni datos de nadie).
 * Lo implementa el módulo de IA sobre su puerto de proveedor (IAR-1); lo usa el chatbot del sitio desde la
 * plataforma sin importar las capas internas de ese módulo.
 */
interface PublicContentAnswerer
{
    /**
     * @param  list<array{id: string, title: string, body: string}>  $sources
     * @return array{text: string, explanation: string, citations: list<string>, input_tokens: int, output_tokens: int, model: string}
     */
    public function answer(string $useCase, string $question, string $locale, array $sources): array;
}
