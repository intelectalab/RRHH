<?php

namespace App\Modules\Helpdesk\Application;

use App\Modules\Helpdesk\Infrastructure\Models\Ticket;
use App\Shared\Audit\AuditLogger;
use App\Shared\Help\OrgKnowledge;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * HSD-6 · Buscador de la base de conocimiento y artículos sugeridos.
 *
 * - Solo se buscan y sugieren artículos visibles para quien pregunta (el solicitante) con su audiencia (OrgKnowledge).
 * - Orden por coincidencia de términos: título (×3), categoría (×2) y texto (×1), sin acentos ni mayúsculas.
 * - Los artículos sugeridos al crear y los usados para responder quedan enlazados a la solicitud
 *   (ticket_article_links), lo que alimenta el reporte de «motivos sin artículo» (HSD-7).
 */
final class HelpdeskKnowledge
{
    private const STOP = ['el', 'la', 'los', 'las', 'un', 'una', 'de', 'del', 'en', 'y', 'o', 'a', 'que', 'mi', 'me', 'por', 'para', 'con', 'como', 'se', 'su', 'al', 'es', 'lo', 'no', 'si', 'the', 'and', 'of', 'to', 'my', 'how', 'do', 'e', 'o', 'da', 'do', 'na', 'no', 'em', 'um', 'uma'];

    public function __construct(
        private readonly OrgKnowledge $knowledge,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return list<array{id: string, title: string, excerpt: string, kind: string, category_id: ?string, category_name: ?string, score: int}>
     */
    public function search(string $userId, string $query, ?string $categoryId, int $limit): array
    {
        $terms = $this->terms($query);
        $out = [];
        foreach ($this->knowledge->visibleTo($userId) as $a) {
            if ($categoryId !== null && $a['category_id'] !== $categoryId) {
                continue;
            }
            $score = $terms === [] ? 1 : $this->score($terms, $a);
            if ($score === 0) {
                continue;
            }
            $out[] = [
                'id' => $a['id'], 'title' => $a['title'], 'excerpt' => mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($a['body']))), 0, 240),
                'kind' => $a['kind'], 'category_id' => $a['category_id'], 'category_name' => $a['category_name'], 'score' => $score,
            ];
        }
        usort($out, fn (array $x, array $y): int => [$y['score'], $x['title']] <=> [$x['score'], $y['title']]);

        return array_slice($out, 0, max(1, $limit));
    }

    /**
     * HSD-6 · Artículos relacionados al escribir el asunto de una solicitud (solo con coincidencias).
     *
     * @return list<array{id: string, title: string, excerpt: string, kind: string, category_id: ?string, category_name: ?string, score: int}>
     */
    public function suggest(string $userId, string $subject): array
    {
        if ($this->terms($subject) === []) {
            return [];
        }

        return $this->search($userId, $subject, null, 5);
    }

    /**
     * Enlaza un artículo a la solicitud. Al crearla se registran los sugeridos (visibles para el solicitante); un
     * agente puede enlazar uno como usado en la resolución.
     *
     * @param  list<string>  $articleIds
     */
    public function link(Ticket $t, array $articleIds, string $kind, ?string $actorId): void
    {
        $visible = array_column($this->knowledge->visibleTo($t->requester_user_id), 'id');
        $articleIds = array_values(array_unique($articleIds));
        $invalid = array_diff($articleIds, $visible);
        if ($invalid !== [] && $kind === 'used_in_resolution') {
            throw ValidationException::withMessages(['kb_article_id' => [(string) trans('helpdesk.article_not_visible')]]);
        }
        $tenant = TenancyScope::requireTenant();
        foreach (array_intersect($articleIds, $visible) as $id) {
            $current = DB::table('ticket_article_links')->where('ticket_id', $t->id)->where('kb_article_id', $id)->value('kind');
            if ($current === 'used_in_resolution') {
                continue;
            }
            DB::table('ticket_article_links')->updateOrInsert(
                ['tenant_id' => $tenant, 'ticket_id' => $t->id, 'kb_article_id' => $id],
                ['kind' => $kind, 'updated_at' => now(), 'created_at' => now()],
            );
        }
        if ($actorId !== null && $kind === 'used_in_resolution') {
            $this->audit->record('ticket.article_linked', 'ticket', $t->id, null, ['kb_article_ids' => $articleIds, 'kind' => $kind]);
        }
    }

    /** @return list<string> */
    private function terms(string $text): array
    {
        $words = preg_split('/[^a-z0-9ñ]+/u', $this->fold($text)) ?: [];

        return array_values(array_unique(array_filter($words, fn (string $w): bool => mb_strlen($w) >= 3 && ! in_array($w, self::STOP, true))));
    }

    /**
     * @param  list<string>  $terms
     * @param  array{title: string, body: string, category_name: ?string}  $a
     */
    private function score(array $terms, array $a): int
    {
        $title = $this->fold($a['title']);
        $body = $this->fold($a['body']);
        $category = $this->fold((string) $a['category_name']);
        $score = 0;
        foreach ($terms as $t) {
            $stem = mb_substr($t, 0, max(4, mb_strlen($t) - 2));
            $score += (str_contains($title, $stem) ? 3 : 0) + (str_contains($category, $stem) ? 2 : 0) + (str_contains($body, $stem) ? 1 : 0);
        }

        return $score;
    }

    private function fold(string $text): string
    {
        return strtr(mb_strtolower(trim($text)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'â' => 'a', 'ê' => 'e', 'ô' => 'o', 'ã' => 'a', 'õ' => 'o', 'ç' => 'c']);
    }
}
