<?php

namespace App\Modules\Platform\Domain\Web;

/**
 * WEB-10 · Puerto del contenido público del sitio (preguntas frecuentes, páginas de producto, artículos y guías) con
 * el que responde el chatbot. Solo entrega lo que ya está publicado en el sitio; nunca datos de una organización.
 */
interface SiteKnowledge
{
    /**
     * Fragmentos publicados más parecidos a la pregunta, en el idioma pedido.
     *
     * @return list<array{id: string, title: string, body: string, url: string}>
     */
    public function search(string $query, string $locale, int $limit = 5): array;
}
