<?php

namespace App\Modules\Platform\Application\Web;

use App\Modules\Platform\Application\Console\ConsoleAudit;
use App\Modules\Platform\Domain\Web\WebCommentStateMachine;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use App\Shared\Exceptions\AyniException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WEB-8 · Comentarios de los artículos del blog. Llegan pendientes (con el mismo antiabuso que los formularios) y
 * solo se muestran después de que la consola los aprueba. El sitio nunca recibe el correo de quien comenta.
 */
final class ArticleComments
{
    public function __construct(
        private readonly PublicFormGuard $guard,
        private readonly WebCommentStateMachine $machine,
        private readonly ConsoleAudit $audit,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function approved(string $slug): array
    {
        $rows = DB::table('web_comments')->where('article_slug', $slug)->where('status', 'approved')->orderBy('created_at')->limit(200)
            ->get(['id', 'author_name', 'body', 'locale', 'created_at']);

        return array_values($rows->map(fn ($r): array => [
            'id' => (string) $r->id, 'author_name' => (string) $r->author_name, 'body' => (string) $r->body,
            'locale' => $r->locale, 'created_at' => (string) $r->created_at,
        ])->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{id: string, status: string}
     */
    public function submit(string $slug, array $input, ?string $ip): array
    {
        $this->guard->check($input, $ip);
        $id = (string) Str::uuid();
        DB::table('web_comments')->insert([
            'id' => $id, 'article_slug' => $slug, 'locale' => $input['locale'] ?? null,
            'author_name' => trim((string) $input['author_name']), 'author_email' => mb_strtolower(trim((string) $input['author_email'])),
            'body' => trim((string) $input['body']), 'consent_at' => now(),
        ]);

        return ['id' => $id, 'status' => 'pending'];
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function list(?string $status, ?string $slug, int $page, int $perPage): array
    {
        $query = DB::table('web_comments AS c')->leftJoin('platform_users AS u', 'u.id', '=', 'c.moderated_by_platform_user_id')
            ->when($status !== null && $status !== '', fn ($q) => $q->where('c.status', $status))
            ->when($slug !== null && $slug !== '', fn ($q) => $q->where('c.article_slug', $slug));
        $total = (clone $query)->count();
        $rows = $query->orderByRaw("CASE c.status WHEN 'pending' THEN 0 ELSE 1 END")->orderByDesc('c.created_at')->forPage($page, $perPage)
            ->get(['c.*', 'u.full_name AS moderator_name']);

        return ['data' => array_values($rows->map(fn ($r): array => $this->present($r))->all()), 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total]];
    }

    /**
     * @return array<string, mixed>
     */
    public function moderate(string $id, string $action, PlatformUser $actor): array
    {
        $row = Str::isUuid($id) ? DB::table('web_comments')->where('id', $id)->first() : null;
        if (! $row instanceof \stdClass) {
            throw new AyniException('not_found', 404);
        }
        $next = $this->machine->getNextState((string) $row->status, $action);
        DB::transaction(function () use ($row, $next, $action, $actor): void {
            DB::table('web_comments')->where('id', $row->id)->update(['status' => $next, 'moderated_by_platform_user_id' => $actor->id, 'moderated_at' => now()]);
            $this->audit->record('web_comment.'.$action, $actor, 'web_comment', (string) $row->id, ['status' => $row->status], ['status' => $next]);
        });
        $fresh = DB::table('web_comments AS c')->leftJoin('platform_users AS u', 'u.id', '=', 'c.moderated_by_platform_user_id')
            ->where('c.id', $row->id)->first(['c.*', 'u.full_name AS moderator_name']);

        return $this->present($fresh instanceof \stdClass ? $fresh : $row);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r): array
    {
        return [
            'id' => (string) $r->id, 'article_slug' => (string) $r->article_slug, 'locale' => $r->locale,
            'author_name' => (string) $r->author_name, 'author_email' => (string) $r->author_email, 'body' => (string) $r->body,
            'status' => (string) $r->status, 'moderator_name' => $r->moderator_name ?? null, 'moderated_at' => $r->moderated_at,
            'allowed_actions' => $this->machine->allowedActions((string) $r->status), 'created_at' => (string) $r->created_at,
        ];
    }
}
