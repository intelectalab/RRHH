<?php

namespace App\Modules\Platform\Infrastructure\Web;

use App\Modules\Platform\Domain\Web\SiteKnowledge;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * WEB-10 · Pide al sitio (red interna, GET /api/knowledge) los fragmentos publicados más parecidos a la pregunta.
 * Si el sitio no responde, el chatbot sigue con el catálogo y deriva a ventas: nunca falla por esto.
 */
final class HttpSiteKnowledge implements SiteKnowledge
{
    public function __construct(private readonly string $baseUrl, private readonly int $timeout = 3) {}

    public function search(string $query, string $locale, int $limit = 5): array
    {
        try {
            $response = Http::timeout($this->timeout)->acceptJson()
                ->get(rtrim($this->baseUrl, '/').'/api/knowledge', ['q' => mb_substr($query, 0, 500), 'locale' => $locale, 'limit' => $limit]);
            if (! $response->successful()) {
                return [];
            }
            $out = [];
            foreach ((array) $response->json('data', []) as $item) {
                if (! is_array($item) || ! isset($item['id'], $item['title'], $item['body'])) {
                    continue;
                }
                $out[] = [
                    'id' => mb_substr((string) $item['id'], 0, 200), 'title' => mb_substr((string) $item['title'], 0, 300),
                    'body' => mb_substr((string) $item['body'], 0, 4000), 'url' => mb_substr((string) ($item['url'] ?? ''), 0, 500),
                ];
            }

            return array_slice($out, 0, $limit);
        } catch (Throwable) {
            return [];
        }
    }
}
