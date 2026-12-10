<?php

namespace App\Modules\HelpCenter\Infrastructure\Help;

use App\Modules\HelpCenter\Application\OrgArticles;
use App\Shared\Help\OrgKnowledge;
use App\Shared\Permissions\PermissionResolver;
use Illuminate\Support\Facades\DB;

/**
 * HSD-5 · HSD-6 · La mesa de ayuda lee los artículos de la organización (AYU-4) con la audiencia del usuario
 * (RN-AYU-03): lo que un solicitante no puede abrir en el centro de ayuda tampoco se le sugiere ni se le envía.
 */
final class OrgKnowledgeBase implements OrgKnowledge
{
    public function __construct(
        private readonly OrgArticles $articles,
        private readonly PermissionResolver $permissions,
    ) {}

    public function visibleTo(string $userId): array
    {
        $locale = (string) (DB::table('users')->where('id', $userId)->value('locale') ?? app()->getLocale());
        $out = [];
        foreach ($this->articles->visibleFor($userId, $this->permissions->for($userId), $locale) as $a) {
            $out[] = [
                'id' => (string) $a['id'], 'title' => (string) $a['title'], 'body' => (string) $a['body'],
                'kind' => (string) ($a['kb_kind'] ?? 'article'),
                'category_id' => isset($a['category_id']) ? (string) $a['category_id'] : null,
                'category_name' => isset($a['category_name']) ? (string) $a['category_name'] : null,
                'review_due' => (bool) ($a['review_due'] ?? false),
            ];
        }

        return $out;
    }
}
