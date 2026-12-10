<?php

namespace App\Shared\Help;

/**
 * HSD-5 · HSD-6 · Contrato de la base de conocimiento de la organización (artículos y preguntas frecuentes de AYU-4,
 * un solo repositorio) para la mesa de ayuda: los artículos publicados que un usuario puede ver según su audiencia.
 * Lo implementa el módulo HelpCenter.
 */
interface OrgKnowledge
{
    /**
     * Artículos publicados (o por revisar) visibles para el usuario, con su última versión.
     *
     * @return list<array{id: string, title: string, body: string, kind: string, category_id: ?string, category_name: ?string, review_due: bool}>
     */
    public function visibleTo(string $userId): array;
}
