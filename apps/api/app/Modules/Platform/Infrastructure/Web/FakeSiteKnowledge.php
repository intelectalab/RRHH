<?php

namespace App\Modules\Platform\Infrastructure\Web;

use App\Modules\Platform\Domain\Web\SiteKnowledge;

/**
 * WEB-10 · Contenido público fijo para desarrollo y pruebas: el chatbot responde igual sin el sitio levantado. La
 * búsqueda es por palabras en común (sin acentos ni mayúsculas), determinista.
 */
final class FakeSiteKnowledge implements SiteKnowledge
{
    /** @var list<array{id: string, locale: string, title: string, body: string, url: string}> */
    private array $entries = [
        ['id' => 'faq:prueba', 'locale' => 'es', 'title' => '¿Puedo probar GestiaHR antes de contratar?', 'body' => 'Sí. Puedes crear tu organización con una prueba gratis desde el registro, sin tarjeta.', 'url' => '/es/registro'],
        ['id' => 'faq:migracion', 'locale' => 'es', 'title' => '¿Cómo paso mis datos a GestiaHR?', 'body' => 'Importas tu planilla y tus trabajadores desde Excel con plantillas guiadas; el asistente de primeros pasos te acompaña.', 'url' => '/es/demo'],
        ['id' => 'page:planilla', 'locale' => 'es', 'title' => 'Planilla', 'body' => 'Calcula la planilla del régimen general y de la micro y pequeña empresa, emite boletas y genera los archivos para la declaración mensual.', 'url' => '/es/planilla'],
        ['id' => 'faq:trial', 'locale' => 'en', 'title' => 'Can I try GestiaHR first?', 'body' => 'Yes. Create your organization with a free trial from the sign-up page, no card required.', 'url' => '/en/registro'],
        ['id' => 'faq:trial', 'locale' => 'pt', 'title' => 'Posso testar o GestiaHR antes?', 'body' => 'Sim. Crie sua organização com um teste grátis na página de cadastro, sem cartão.', 'url' => '/pt/registro'],
    ];

    public function search(string $query, string $locale, int $limit = 5): array
    {
        $words = $this->words($query);
        $scored = [];
        foreach ($this->entries as $entry) {
            if ($entry['locale'] !== $locale) {
                continue;
            }
            $score = count(array_intersect($words, $this->words($entry['title'].' '.$entry['body'])));
            if ($score > 0) {
                $scored[] = [$score, $entry];
            }
        }
        usort($scored, fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return array_map(fn (array $s): array => [
            'id' => $s[1]['id'], 'title' => $s[1]['title'], 'body' => $s[1]['body'], 'url' => $s[1]['url'],
        ], array_slice($scored, 0, $limit));
    }

    /**
     * @return list<string>
     */
    private function words(string $text): array
    {
        $plain = mb_strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text));
        $parts = preg_split('/[^a-z0-9]+/', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($parts, fn (string $w): bool => strlen($w) > 3)));
    }
}
