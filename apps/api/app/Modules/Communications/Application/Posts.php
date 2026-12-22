<?php

namespace App\Modules\Communications\Application;

use App\Modules\Communications\Domain\PostStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CIN-1 · CIN-2 · CIN-3 · Publicaciones de comunicación interna.
 *
 *  - Borrador con revisión: si el autor tiene un rol de comunicaciones.roles_con_aprobacion y no puede publicar,
 *    la publicación no sale hasta que otra persona la aprueba (RN-CIN-05). Nadie aprueba lo propio.
 *  - Programación y vigencia: una publicación con fecha futura queda programada y sale sola en su fecha; al vencer
 *    pasa al archivo (tarea announcements:publish-due).
 *  - Segmento: se resuelve con los datos vigentes al consultar (RN-CIN-01, RN-CIN-03). El autor ve el tamaño antes
 *    de publicar y queda guardado el tamaño al publicar.
 *  - Lectura obligatoria: queda en pendientes del destinatario hasta que confirma; la confirmación guarda fecha, hora
 *    y medio (RN-CIN-02). Editar un comunicado publicado crea una versión nueva y se pide confirmar de nuevo (RN-CIN-06).
 */
final class Posts
{
    public const KINDS = ['news', 'announcement', 'event', 'policy'];

    private M $machine;

    public function __construct(
        private readonly Audience $audience,
        private readonly CompanyEvents $events,
        private readonly PermissionResolver $permissions,
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {
        $this->machine = new M;
    }

    public static function notFound(): AyniException
    {
        return new AyniException('not_found', 404, (string) trans('errors.not_found'));
    }

    public static function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }

    public function can(string $userId, string $permission): bool
    {
        return $this->permissions->for($userId)->has($permission);
    }

    // ── Consultas ────────────────────────────────────────────────────────────────────────────────

    /**
     * Listado de gestión: con permiso de editar, todas; si solo publica a su equipo, las propias; si no, lo publicado
     * de su segmento.
     *
     * @param  array<string, string>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function list(string $userId, array $filters, bool $teamOnly = false): array
    {
        $q = DB::table('posts')->whereNull('deleted_at')->where('is_automatic', false);
        if ($teamOnly) {
            $q->where('team_only', true)->where('author_user_id', $userId);
        } elseif (! $this->can($userId, 'engagement.announcements.update')) {
            if ($this->can($userId, 'engagement.announcements.create_for_team')) {
                $q->where(fn ($w) => $w->where('author_user_id', $userId)->orWhere(fn ($x) => $this->visible($x, $userId)));
            } else {
                $this->visible($q, $userId);
            }
        }
        foreach (['status', 'kind'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }
        if (isset($filters['q'])) {
            $q->where(fn ($w) => $w->where('title', 'ilike', '%'.$filters['q'].'%')->orWhere('body', 'ilike', '%'.$filters['q'].'%'));
        }

        return $q->orderByDesc('is_pinned')->orderByRaw('coalesce(published_at, publish_at, created_at) desc')->limit(200)->get()
            ->map(fn (\stdClass $p): array => $this->present($p, $userId, false))->all();
    }

    /**
     * Muro del colaborador: lo publicado y vigente de su segmento, los fijados primero (RN-CIN-01).
     *
     * @param  array<string, string>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function feed(string $userId, array $filters): array
    {
        $q = DB::table('posts')->whereNull('deleted_at');
        $this->visible($q, $userId);
        if (isset($filters['kind'])) {
            $q->where('kind', $filters['kind']);
        }
        if (($filters['pending'] ?? '') === '1') {
            $q->where('requires_read_confirmation', true)->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('post_reads as r')
                ->whereColumn('r.post_id', 'posts.id')->where('r.user_id', $userId)->whereNotNull('r.confirmed_at'));
        }

        return $q->orderByDesc('is_pinned')->orderByDesc('published_at')->limit(100)->get()
            ->map(fn (\stdClass $p): array => $this->present($p, $userId, false))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        return $this->present($this->readable($id, $userId), $userId, true);
    }

    /** Publicación que el usuario puede ver: la gestiona, es su autor o está publicada en su segmento. */
    public function readable(string $id, string $userId): \stdClass
    {
        $p = $this->find($id);
        if ($this->manages($p, $userId)) {
            return $p;
        }
        $q = DB::table('posts')->where('id', $p->id);
        $this->visible($q, $userId);
        if (! $q->exists()) {
            throw self::notFound();
        }

        return $p;
    }

    /** Lo publicado y vigente cuyo segmento incluye hoy al usuario. */
    public function visible(Builder $q, string $userId): Builder
    {
        return $q->where('status', 'published')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereIn('id', $this->audience->visiblePostIds($userId));
    }

    // ── Redacción ────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId, bool $teamOnly): array
    {
        $data = $this->validated($input, $userId, $teamOnly, null);
        $id = DB::transaction(function () use ($data, $input, $userId, $teamOnly): string {
            $id = (string) DB::table('posts')->insertGetId($data['post'] + [
                'tenant_id' => TenancyScope::requireTenant(), 'author_user_id' => $userId, 'status' => 'draft', 'team_only' => $teamOnly,
            ]);
            $this->saveAudience($id, $data['all'], $data['rows']);
            if ($data['post']['kind'] === 'event') {
                $this->events->saveForPost($id, (array) ($input['event'] ?? []), $userId, true);
            }
            $this->audit->record('announcement.created', 'post', $id, null, $data['post']);

            return $id;
        });

        return $this->show($id, $userId);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input, string $userId, bool $teamOnly): array
    {
        $p = $this->find($id);
        if ($teamOnly && ((string) $p->author_user_id !== $userId || ! $p->team_only)) {
            throw self::notFound();
        }
        $this->machine->getNextState((string) $p->status, M::UPDATE);
        $data = $this->validated($input + $this->current($p), $userId, (bool) $p->team_only, $p);
        DB::transaction(function () use ($p, $data, $input, $userId): void {
            DB::table('posts')->where('id', $p->id)->update($data['post'] + ['updated_at' => now()]);
            if (array_key_exists('audience', $input) || array_key_exists('audience_all', $input)) {
                DB::table('post_audiences')->where('post_id', $p->id)->delete();
                $this->saveAudience((string) $p->id, $data['all'], $data['rows']);
            }
            if ($data['post']['kind'] === 'event' && array_key_exists('event', $input)) {
                $this->events->saveForPost((string) $p->id, (array) $input['event'], $userId, false);
            }
            $this->audit->record('announcement.updated', 'post', (string) $p->id, (array) $p, $data['post']);
        });

        return $this->show($id, $userId);
    }

    /** RN-CIN-05 · ¿El autor necesita que otra persona apruebe su publicación? */
    public function requiresReview(string $authorUserId): bool
    {
        if ($this->can($authorUserId, 'engagement.announcements.publish')) {
            return false;
        }
        $roles = (array) ($this->parameters->value('comunicaciones.roles_con_aprobacion') ?? []);
        if ($roles === []) {
            return false;
        }

        return DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('ur.user_id', $authorUserId)
            ->where(fn ($w) => $w->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', LocalDate::string()))
            ->whereIn('r.system_role_code', array_map('strval', $roles))->exists();
    }

    // ── Acciones ─────────────────────────────────────────────────────────────────────────────────

    /**
     * El autor envía su borrador. Si su rol requiere aprobación, queda en revisión; si no (publicación al equipo de un
     * jefe sin revisión), se publica o programa en el acto.
     *
     * @return array<string, mixed>
     */
    public function submit(string $id, string $userId): array
    {
        $p = $this->find($id);
        if ((string) $p->author_user_id !== $userId) {
            throw self::notFound();
        }
        $this->machine->getNextState((string) $p->status, M::SUBMIT);
        $this->assertPublishable($p);
        if ($this->requiresReview($userId) || ! $p->team_only) {
            DB::transaction(function () use ($p): void {
                DB::table('posts')->where('id', $p->id)->update(['status' => 'in_review', 'submitted_at' => now(), 'review_comment' => null, 'updated_at' => now()]);
                $this->audit->record('announcement.submitted', 'post', (string) $p->id, ['status' => $p->status], ['status' => 'in_review']);
            });

            return $this->show($id, $userId);
        }
        DB::transaction(fn () => $this->goLive($p, 'draft'));

        return $this->show($id, $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function approve(string $id, string $userId, ?string $comment): array
    {
        $p = $this->find($id);
        $this->machine->getNextState((string) $p->status, M::APPROVE);
        if ((string) $p->author_user_id === $userId) {
            throw new AyniException('self_approval_not_allowed', 403, (string) trans('communications.posts.self_approval'));
        }
        $this->assertPublishable($p);
        DB::transaction(function () use ($p, $userId, $comment): void {
            DB::table('posts')->where('id', $p->id)->update(['reviewed_by_user_id' => $userId, 'reviewed_at' => now(), 'review_comment' => $comment, 'updated_at' => now()]);
            $this->goLive($p, 'in_review');
        });

        return $this->show($id, $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function returnToAuthor(string $id, string $userId, string $reason): array
    {
        $p = $this->find($id);
        $to = $this->machine->getNextState((string) $p->status, M::RETURN);
        if (trim($reason) === '') {
            throw self::invalid('reason', (string) trans('communications.posts.reason_required'));
        }
        if ((string) $p->author_user_id === $userId) {
            throw new AyniException('self_approval_not_allowed', 403, (string) trans('communications.posts.self_approval'));
        }
        DB::transaction(function () use ($p, $to, $userId, $reason): void {
            DB::table('posts')->where('id', $p->id)->update(['status' => $to, 'reviewed_by_user_id' => $userId, 'reviewed_at' => now(), 'review_comment' => $reason, 'updated_at' => now()]);
            $this->audit->record('announcement.returned', 'post', (string) $p->id, ['status' => $p->status], ['status' => $to], $reason);
        });

        return $this->show($id, $userId);
    }

    /**
     * Publicación directa de quien tiene el permiso: sale ya o queda programada para su fecha.
     *
     * @return array<string, mixed>
     */
    public function publish(string $id, string $userId): array
    {
        $p = $this->find($id);
        $this->machine->getNextState((string) $p->status, M::PUBLISH);
        if ($this->requiresReview((string) $p->author_user_id) && (string) $p->author_user_id === $userId) {
            throw new AyniException('review_required', 409, (string) trans('communications.posts.review_required'));
        }
        $this->assertPublishable($p);
        DB::transaction(fn () => $this->goLive($p, (string) $p->status));

        return $this->show($id, $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function archive(string $id, string $userId, ?string $reason): array
    {
        $p = $this->find($id);
        $to = $this->machine->getNextState((string) $p->status, M::ARCHIVE);
        DB::transaction(function () use ($p, $to, $reason): void {
            DB::table('posts')->where('id', $p->id)->update(['status' => $to, 'archived_at' => now(), 'updated_at' => now()]);
            $this->audit->record('announcement.archived', 'post', (string) $p->id, ['status' => $p->status], ['status' => $to], $reason);
        });

        return $this->show($id, $userId);
    }

    /**
     * RN-CIN-06 · Nueva versión en borrador de una publicación publicada; la vigente sigue hasta publicar la nueva.
     *
     * @return array<string, mixed>
     */
    public function revise(string $id, string $userId): array
    {
        $p = $this->find($id);
        $this->machine->getNextState((string) $p->status, M::REVISE);
        if (DB::table('posts')->where('previous_post_id', $p->id)->whereNull('deleted_at')->whereIn('status', ['draft', 'in_review', 'scheduled'])->exists()) {
            throw new AyniException('revision_in_progress', 409, (string) trans('communications.posts.revision_in_progress'));
        }
        $newId = DB::transaction(function () use ($p, $userId): string {
            $copy = (array) $p;
            foreach (['id', 'created_at', 'updated_at', 'deleted_at', 'lock_version', 'submitted_at', 'reviewed_by_user_id', 'reviewed_at', 'review_comment',
                'published_at', 'archived_at', 'audience_size', 'celebration_key'] as $k) {
                unset($copy[$k]);
            }
            $copy['status'] = 'draft';
            $copy['version'] = (int) $p->version + 1;
            $copy['previous_post_id'] = $p->id;
            $copy['author_user_id'] = $userId;
            $copy['publish_at'] = null;
            $newId = (string) DB::table('posts')->insertGetId($copy);
            foreach (DB::table('post_audiences')->where('post_id', $p->id)->get() as $a) {
                $row = (array) $a;
                unset($row['id'], $row['created_at'], $row['updated_at']);
                DB::table('post_audiences')->insert(['post_id' => $newId] + $row);
            }
            $this->events->copyForRevision((string) $p->id, $newId);
            $this->audit->record('announcement.revised', 'post', $newId, ['post_id' => (string) $p->id, 'version' => (int) $p->version], ['version' => (int) $p->version + 1]);

            return $newId;
        });

        return $this->show($newId, $userId);
    }

    /**
     * CIN-3 · Lectura (una sola vez).
     *
     * @return array<string, mixed>
     */
    public function read(string $id, string $userId): array
    {
        $p = $this->readable($id, $userId);
        if ($p->status !== 'published') {
            throw self::notFound();
        }
        DB::transaction(function () use ($p, $userId): void {
            $inserted = DB::table('post_reads')->insertOrIgnore([
                'tenant_id' => TenancyScope::requireTenant(), 'post_id' => $p->id, 'user_id' => $userId, 'read_at' => now(),
                'employment_id' => $this->audience->ownEmployments($userId)[0] ?? null,
            ]);
            if ($inserted > 0) {
                $this->outbox->record(DomainEventTypes::ANNOUNCEMENT_READ, 'post', (string) $p->id, ['post_id' => (string) $p->id, 'user_id' => $userId]);
            }
        });

        return $this->show($id, $userId);
    }

    /**
     * CIN-3 · RN-CIN-02 · Confirmación de lectura del propio destinatario.
     *
     * @return array<string, mixed>
     */
    public function acknowledge(string $id, string $userId, string $via): array
    {
        $p = $this->find($id);
        $q = DB::table('posts')->where('id', $p->id);
        $this->visible($q, $userId);
        if (! $q->exists()) {
            throw self::notFound();
        }
        $this->machine->getNextState((string) $p->status, M::ACKNOWLEDGE);
        if (! $p->requires_read_confirmation) {
            throw new AyniException('acknowledgement_not_required', 409, (string) trans('communications.posts.ack_not_required'));
        }
        $via = in_array($via, ['web', 'mobile'], true) ? $via : 'web';
        $this->confirm($p, $userId, $this->audience->ownEmployments($userId)[0] ?? null, $via, null);

        return $this->show($id, $userId);
    }

    /**
     * CIN-3 · Confirmación hecha en kiosko o en físico con cargo, que RRHH registra a nombre del destinatario.
     *
     * @return array<string, mixed>
     */
    public function registerAcknowledgement(string $id, string $employmentId, string $via, string $userId): array
    {
        $p = $this->find($id);
        if ($p->status !== 'published' || ! $p->requires_read_confirmation) {
            throw new AyniException('acknowledgement_not_required', 409, (string) trans('communications.posts.ack_not_required'));
        }
        if (! in_array($via, ['kiosk', 'paper'], true)) {
            throw self::invalid('via', (string) trans('communications.posts.via_invalid'));
        }
        if (! Str::isUuid($employmentId) || ! $this->audience->forPost($p)->where('e.id', $employmentId)->exists()) {
            throw self::invalid('employment_id', (string) trans('communications.posts.not_in_audience'));
        }
        $recipient = DB::table('users')->join('employments as e', 'e.person_id', '=', 'users.person_id')->where('e.id', $employmentId)
            ->whereNull('users.deleted_at')->value('users.id');
        if ($recipient === null) {
            throw self::invalid('employment_id', (string) trans('communications.posts.no_user'));
        }
        if (DB::table('post_reads')->where('post_id', $p->id)->where('user_id', $recipient)->whereNotNull('confirmed_at')->exists()) {
            throw new AyniException('already_acknowledged', 409, (string) trans('communications.posts.already_acknowledged'));
        }
        $this->confirm($p, (string) $recipient, $employmentId, $via, $userId);

        return ['post_id' => (string) $p->id, 'employment_id' => $employmentId, 'via' => $via, 'confirmed_at' => now()->toIso8601String()];
    }

    private function confirm(\stdClass $p, string $recipient, ?string $employmentId, string $via, ?string $registeredBy): void
    {
        DB::transaction(function () use ($p, $recipient, $employmentId, $via, $registeredBy): void {
            $row = DB::table('post_reads')->where('post_id', $p->id)->where('user_id', $recipient)->lockForUpdate()->first();
            if ($row !== null && $row->confirmed_at !== null) {
                return;
            }
            if ($row === null) {
                DB::table('post_reads')->insert(['tenant_id' => TenancyScope::requireTenant(), 'post_id' => $p->id, 'user_id' => $recipient,
                    'read_at' => now(), 'confirmed_at' => now(), 'employment_id' => $employmentId, 'confirmed_via' => $via, 'registered_by_user_id' => $registeredBy]);
            } else {
                DB::table('post_reads')->where('id', $row->id)->update(['confirmed_at' => now(), 'confirmed_via' => $via,
                    'employment_id' => $row->employment_id ?? $employmentId, 'registered_by_user_id' => $registeredBy, 'updated_at' => now()]);
            }
            $this->audit->record('announcement.acknowledged', 'post', (string) $p->id, null, ['user_id' => $recipient, 'via' => $via, 'registered_by_user_id' => $registeredBy]);
            $this->outbox->record(DomainEventTypes::ANNOUNCEMENT_ACKNOWLEDGED, 'post', (string) $p->id, ['post_id' => (string) $p->id, 'user_id' => $recipient, 'via' => $via]);
        });
    }

    // ── Seguimiento de lectura (CIN-3) ───────────────────────────────────────────────────────────

    /**
     * Destinatarios vigentes y quienes leyeron o confirmaron aunque ya no estén en el segmento.
     *
     * @return array{summary: array<string, int>, items: list<array<string, mixed>>}
     */
    public function reads(string $id, ?string $state): array
    {
        $p = $this->find($id);
        $recipients = collect($this->audience->recipients($p))->keyBy('user_id');
        $reads = DB::table('post_reads')->where('post_id', $p->id)->get()->keyBy('user_id');
        $userIds = $recipients->keys()->merge($reads->keys())->unique()->all();
        $people = DB::table('users as u')->leftJoin('people as pe', 'pe.id', '=', 'u.person_id')->whereIn('u.id', $userIds)
            ->get(['u.id', 'u.display_name', 'pe.first_names', 'pe.paternal_surname', 'pe.maternal_surname'])->keyBy('id');
        $employments = DB::table('employments')->whereIn('id', $recipients->pluck('employment_id')->merge($reads->pluck('employment_id'))->filter()->unique()->all())
            ->get(['id', 'employee_code'])->keyBy('id');
        $items = [];
        foreach ($userIds as $uid) {
            $r = $reads->get($uid);
            $emp = $recipients->get($uid)['employment_id'] ?? ($r->employment_id ?? null);
            $person = $people->get($uid);
            $name = $person === null ? '' : trim(($person->first_names ?? '').' '.($person->paternal_surname ?? '').' '.($person->maternal_surname ?? ''));
            $st = $r === null ? 'pending' : ($r->confirmed_at !== null ? 'confirmed' : ($p->requires_read_confirmation ? 'read_unconfirmed' : 'read'));
            $items[] = [
                'user_id' => (string) $uid, 'employment_id' => $emp, 'employee_code' => $emp === null ? null : ($employments->get($emp)->employee_code ?? null),
                'name' => $name !== '' ? $name : (string) ($person->display_name ?? ''), 'state' => $st,
                'read_at' => $r?->read_at === null ? null : CarbonImmutable::parse((string) $r->read_at)->toIso8601String(),
                'confirmed_at' => $r?->confirmed_at === null ? null : CarbonImmutable::parse((string) $r->confirmed_at)->toIso8601String(),
                'via' => $r->confirmed_via ?? null, 'in_audience' => $recipients->has($uid),
            ];
        }
        usort($items, fn (array $a, array $b): int => [$a['state'] === 'confirmed' || $a['state'] === 'read', $a['name']] <=> [$b['state'] === 'confirmed' || $b['state'] === 'read', $b['name']]);
        $summary = ['recipients' => $recipients->count(), 'read' => $reads->count(), 'confirmed' => $reads->whereNotNull('confirmed_at')->count(),
            'pending' => count(array_filter($items, fn (array $i): bool => $i['in_audience'] && ($i['state'] === 'pending' || $i['state'] === 'read_unconfirmed')))];
        if ($state !== null) {
            $items = array_values(array_filter($items, fn (array $i): bool => match ($state) {
                'pending' => in_array($i['state'], ['pending', 'read_unconfirmed'], true),
                'confirmed' => $i['state'] === 'confirmed',
                'read' => $i['state'] !== 'pending',
                default => true,
            }));
        }

        return ['summary' => $summary, 'items' => $items];
    }

    /**
     * Usuarios del segmento que aún no confirman un comunicado obligatorio.
     *
     * @return list<array{user_id: string, employment_id: string}>
     */
    public function pendingUsers(\stdClass $p): array
    {
        $confirmed = DB::table('post_reads')->where('post_id', $p->id)->whereNotNull('confirmed_at')->pluck('user_id')->map(fn ($v): string => (string) $v)->all();

        return array_values(array_filter($this->audience->recipients($p), fn (array $r): bool => ! in_array($r['user_id'], $confirmed, true)));
    }

    /** Recordatorio manual a quienes faltan. */
    public function remind(string $id, string $userId): int
    {
        $p = $this->find($id);
        if ($p->status !== 'published' || ! $p->requires_read_confirmation) {
            throw new AyniException('acknowledgement_not_required', 409, (string) trans('communications.posts.ack_not_required'));
        }
        $users = array_column($this->pendingUsers($p), 'user_id');
        $sent = $users === [] ? 0 : app(Notifier::class)->notify('announcements.ack_reminder', $users, ['title' => (string) $p->title], 'post', (string) $p->id);
        $this->audit->record('announcement.reminded', 'post', (string) $p->id, null, ['recipients' => count($users), 'by' => $userId]);

        return $sent;
    }

    // ── Publicación y vencimiento ───────────────────────────────────────────────────────────────

    /** Publica (o programa si la fecha es futura). Se llama dentro de una transacción. */
    private function goLive(\stdClass $p, string $from): void
    {
        $future = $p->publish_at !== null && CarbonImmutable::parse((string) $p->publish_at)->isFuture();
        if ($future) {
            DB::table('posts')->where('id', $p->id)->update(['status' => 'scheduled', 'updated_at' => now()]);
            $this->audit->record('announcement.scheduled', 'post', (string) $p->id, ['status' => $from], ['status' => 'scheduled', 'publish_at' => (string) $p->publish_at]);

            return;
        }
        $this->release($p, $from);
    }

    /** Sale al aire: tamaño del segmento, versión anterior al archivo y aviso al segmento. */
    public function release(\stdClass $p, string $from): void
    {
        $size = $this->audience->forPost($p)->distinct()->count('e.person_id');
        DB::table('posts')->where('id', $p->id)->update(['status' => 'published', 'published_at' => now(), 'audience_size' => $size, 'updated_at' => now()]);
        if ($p->previous_post_id !== null) {
            DB::table('posts')->where('id', $p->previous_post_id)->where('status', 'published')->update(['status' => 'archived', 'archived_at' => now(), 'updated_at' => now()]);
        }
        $this->audit->record('announcement.published', 'post', (string) $p->id, ['status' => $from], ['status' => 'published', 'audience_size' => $size]);
        $this->outbox->record(DomainEventTypes::ANNOUNCEMENT_PUBLISHED, 'post', (string) $p->id, ['post_id' => (string) $p->id, 'kind' => (string) $p->kind,
            'version' => (int) $p->version, 'requires_read_confirmation' => (bool) $p->requires_read_confirmation, 'audience_size' => $size]);
        if ($p->kind === 'policy' && $p->requires_read_confirmation) {
            $this->outbox->record(DomainEventTypes::POLICY_PUBLISHED, 'post', (string) $p->id, ['post_id' => (string) $p->id, 'version' => (int) $p->version]);
        }
        if ($p->kind === 'event') {
            $this->events->announce((string) $p->id);
        }
    }

    /**
     * Tarea periódica: las programadas cuya fecha llegó salen solas y las vencidas pasan al archivo.
     *
     * @return array{published: int, archived: int}
     */
    public function publishDue(): array
    {
        $published = 0;
        foreach (DB::table('posts')->whereNull('deleted_at')->where('status', 'scheduled')->where('publish_at', '<=', now())->get() as $p) {
            DB::transaction(function () use ($p): void {
                $this->machine->getNextState('scheduled', M::RELEASE);
                $this->release($p, 'scheduled');
            });
            $published++;
        }
        $archived = 0;
        foreach (DB::table('posts')->whereNull('deleted_at')->where('status', 'published')->whereNotNull('expires_at')->where('expires_at', '<=', now())->get() as $p) {
            DB::transaction(function () use ($p): void {
                DB::table('posts')->where('id', $p->id)->update(['status' => 'archived', 'archived_at' => now(), 'updated_at' => now()]);
                $this->audit->record('announcement.expired', 'post', (string) $p->id, ['status' => 'published'], ['status' => 'archived']);
            });
            $archived++;
        }

        return ['published' => $published, 'archived' => $archived];
    }

    /**
     * RN-CIN-07 · Recordatorio al destinatario cumplido el plazo y luego aviso a su jefe. Una sola vez por etapa.
     */
    public function remindDue(): int
    {
        $sent = 0;
        $notifier = app(Notifier::class);
        $posts = DB::table('posts')->whereNull('deleted_at')->where('status', 'published')->where('requires_read_confirmation', true)->get();
        foreach ($posts as $p) {
            $days = (int) ($this->parameters->value('comunicaciones.plazo_confirmacion_dias') ?? 5);
            $escalate = (int) ($this->parameters->value('comunicaciones.escalar_jefe_dias') ?? 3);
            if ($p->published_at === null || CarbonImmutable::parse((string) $p->published_at)->addDays($days)->isFuture()) {
                continue;
            }
            foreach ($this->pendingUsers($p) as $r) {
                $first = DB::table('post_ack_reminders')->where('post_id', $p->id)->where('user_id', $r['user_id'])->where('stage', 'recipient')->value('sent_at');
                if ($first === null) {
                    DB::table('post_ack_reminders')->insertOrIgnore(['tenant_id' => TenancyScope::requireTenant(), 'post_id' => $p->id, 'user_id' => $r['user_id'], 'stage' => 'recipient', 'sent_at' => now()]);
                    $sent += $notifier->notify('announcements.ack_reminder', [$r['user_id']], ['title' => (string) $p->title], 'post', (string) $p->id) > 0 ? 1 : 0;

                    continue;
                }
                if (CarbonImmutable::parse((string) $first)->addDays($escalate)->isFuture()
                    || DB::table('post_ack_reminders')->where('post_id', $p->id)->where('user_id', $r['user_id'])->where('stage', 'manager')->exists()) {
                    continue;
                }
                $manager = $this->managerUser($r['employment_id']);
                DB::table('post_ack_reminders')->insertOrIgnore(['tenant_id' => TenancyScope::requireTenant(), 'post_id' => $p->id, 'user_id' => $r['user_id'], 'stage' => 'manager', 'sent_at' => now()]);
                if ($manager !== null) {
                    $name = (string) DB::table('users')->where('id', $r['user_id'])->value('display_name');
                    $sent += $notifier->notify('announcements.ack_escalated', [$manager], ['title' => (string) $p->title, 'employee' => $name], 'post', (string) $p->id) > 0 ? 1 : 0;
                }
            }
        }

        return $sent;
    }

    private function managerUser(string $employmentId): ?string
    {
        $date = LocalDate::string();
        $manager = DB::table('employment_assignments')->where('employment_id', $employmentId)->whereNull('deleted_at')->where('valid_from', '<=', $date)
            ->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $date))->value('manager_employment_id');
        if ($manager === null) {
            return null;
        }
        $id = DB::table('users')->join('employments as e', 'e.person_id', '=', 'users.person_id')->where('e.id', $manager)
            ->whereNull('users.deleted_at')->where('users.status', 'active')->value('users.id');

        return $id === null ? null : (string) $id;
    }

    // ── Apoyo ────────────────────────────────────────────────────────────────────────────────────

    public function find(string $id): \stdClass
    {
        if (! Str::isUuid($id)) {
            throw self::notFound();
        }
        $p = DB::table('posts')->where('id', $id)->whereNull('deleted_at')->first();
        if ($p === null) {
            throw self::notFound();
        }

        return $p;
    }

    /** ¿El usuario gestiona la publicación (edita todas, o es su autor)? */
    public function manages(\stdClass $p, string $userId): bool
    {
        return (string) $p->author_user_id === $userId || $this->can($userId, 'engagement.announcements.update') || $this->can($userId, 'engagement.announcements.publish');
    }

    private function assertPublishable(\stdClass $p): void
    {
        if (trim((string) $p->title) === '' || trim((string) $p->body) === '') {
            throw self::invalid('body', (string) trans('communications.posts.body_required'));
        }
        if (! DB::table('post_audiences')->where('post_id', $p->id)->exists()) {
            throw self::invalid('audience', (string) trans('communications.posts.audience_required'));
        }
        if ($p->expires_at !== null && CarbonImmutable::parse((string) $p->expires_at)->isPast()) {
            throw self::invalid('expires_at', (string) trans('communications.posts.expired'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function current(\stdClass $p): array
    {
        return ['title' => $p->title, 'body' => $p->body, 'kind' => $p->kind, 'requires_read_confirmation' => (bool) $p->requires_read_confirmation,
            'is_pinned' => (bool) $p->is_pinned, 'allow_comments' => (bool) $p->allow_comments, 'publish_at' => $p->publish_at, 'expires_at' => $p->expires_at,
            'channels' => json_decode((string) $p->channels, true), 'attachment_file_ids' => json_decode((string) $p->attachment_file_ids, true), 'cover_file_id' => $p->cover_file_id,
            '__keep_audience' => true];
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{post: array<string, mixed>, all: bool, rows: list<array<string, mixed>>}
     */
    private function validated(array $in, string $userId, bool $teamOnly, ?\stdClass $existing): array
    {
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            throw self::invalid('title', (string) trans('communications.posts.title_required'));
        }
        $kind = (string) ($in['kind'] ?? 'news');
        if (! in_array($kind, self::KINDS, true)) {
            throw self::invalid('kind', (string) trans('communications.posts.kind_invalid'));
        }
        if ($kind === 'event' && ! $this->can($userId, 'engagement.announcements.manage_events')) {
            throw new AyniException('forbidden', 403, (string) trans('communications.events.forbidden'), [], ['permission' => 'engagement.announcements.manage_events']);
        }
        if ($existing !== null && $existing->kind !== $kind && ($existing->kind === 'event' || $kind === 'event')) {
            throw self::invalid('kind', (string) trans('communications.posts.kind_locked'));
        }
        $publishAt = $this->date($in['publish_at'] ?? null, 'publish_at');
        $expiresAt = $this->date($in['expires_at'] ?? null, 'expires_at');
        if ($publishAt !== null && $expiresAt !== null && $expiresAt->lte($publishAt)) {
            throw self::invalid('expires_at', (string) trans('communications.posts.expires_before'));
        }
        $channels = array_values(array_unique(array_filter((array) ($in['channels'] ?? ['in_app']), fn ($c): bool => in_array($c, ['in_app', 'email', 'whatsapp'], true))));
        $files = array_values(array_filter((array) ($in['attachment_file_ids'] ?? []), fn ($f): bool => is_string($f) && Str::isUuid($f)));
        foreach (array_merge($files, isset($in['cover_file_id']) && is_string($in['cover_file_id']) ? [$in['cover_file_id']] : []) as $f) {
            if (! Str::isUuid((string) $f) || ! DB::table('stored_files')->where('id', $f)->exists()) {
                throw self::invalid('attachment_file_ids', (string) trans('communications.posts.file_invalid'));
            }
        }
        if ($teamOnly) {
            $boss = $this->audience->ownEmployments($userId);
            if ($boss === []) {
                throw self::invalid('audience', (string) trans('communications.posts.no_team'));
            }
            $all = false;
            $rows = array_map(fn (string $e): array => ['manager_employment_id' => $e, 'include_subunits' => true], $boss);
        } elseif (! empty($in['__keep_audience']) && ! array_key_exists('audience', $in) && ! array_key_exists('audience_all', $in) && $existing !== null) {
            $all = false;
            $rows = [];
        } else {
            $all = filter_var($in['audience_all'] ?? false, FILTER_VALIDATE_BOOL);
            $rows = $this->audience->normalize($in['audience'] ?? []);
            $this->assertAudienceExists($rows);
        }

        return ['post' => [
            'title' => $title, 'body' => isset($in['body']) ? (string) $in['body'] : null, 'kind' => $kind,
            'requires_read_confirmation' => filter_var($in['requires_read_confirmation'] ?? false, FILTER_VALIDATE_BOOL),
            'is_pinned' => filter_var($in['is_pinned'] ?? false, FILTER_VALIDATE_BOOL),
            'allow_comments' => filter_var($in['allow_comments'] ?? true, FILTER_VALIDATE_BOOL),
            'publish_at' => $publishAt?->toIso8601String(), 'expires_at' => $expiresAt?->toIso8601String(),
            'channels' => json_encode($channels === [] ? ['in_app'] : $channels), 'attachment_file_ids' => json_encode($files),
            'cover_file_id' => isset($in['cover_file_id']) && is_string($in['cover_file_id']) && Str::isUuid($in['cover_file_id']) ? $in['cover_file_id'] : null,
        ], 'all' => $all, 'rows' => $rows];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function assertAudienceExists(array $rows): void
    {
        $tables = ['legal_entity_id' => 'legal_entities', 'site_id' => 'sites', 'org_unit_id' => 'org_units', 'job_profile_id' => 'job_profiles',
            'manager_employment_id' => 'employments', 'employment_id' => 'employments'];
        foreach ($rows as $row) {
            foreach ($tables as $f => $t) {
                if (isset($row[$f]) && ! DB::table($t)->where('id', $row[$f])->exists()) {
                    throw self::invalid('audience', (string) trans('communications.posts.audience_invalid'));
                }
            }
        }
    }

    private function date(mixed $v, string $field): ?CarbonImmutable
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $v);
        } catch (\Throwable) {
            throw self::invalid($field, (string) trans('communications.posts.date_invalid'));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function saveAudience(string $postId, bool $all, array $rows): void
    {
        $tenant = TenancyScope::requireTenant();
        if ($all) {
            DB::table('post_audiences')->insert(['tenant_id' => $tenant, 'post_id' => $postId, 'include_all' => true]);

            return;
        }
        foreach ($rows as $r) {
            DB::table('post_audiences')->insert(['tenant_id' => $tenant, 'post_id' => $postId, 'include_all' => false] + $r);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $p, string $userId, bool $detail): array
    {
        $audience = DB::table('post_audiences')->where('post_id', $p->id)->get();
        $read = DB::table('post_reads')->where('post_id', $p->id)->where('user_id', $userId)->first();
        $manages = $this->manages($p, $userId);
        $actions = [];
        foreach ($this->machine->allowedActions((string) $p->status) as $a) {
            $ok = match ($a) {
                M::UPDATE => (string) $p->author_user_id === $userId || $this->can($userId, 'engagement.announcements.update'),
                M::SUBMIT => (string) $p->author_user_id === $userId,
                M::APPROVE, M::RETURN => $this->can($userId, 'engagement.announcements.publish') && (string) $p->author_user_id !== $userId,
                M::PUBLISH => $this->can($userId, 'engagement.announcements.publish') && ! ((string) $p->author_user_id === $userId && $this->requiresReview($userId)),
                M::ARCHIVE => $this->can($userId, 'engagement.announcements.archive'),
                M::REVISE => $this->can($userId, 'engagement.announcements.update') && ! $p->is_automatic,
                M::ACKNOWLEDGE => $p->requires_read_confirmation && ($read === null || $read->confirmed_at === null) && $this->can($userId, 'engagement.announcements.acknowledge'),
                M::READ => $read === null,
                default => false,
            };
            if ($ok) {
                $actions[] = $a;
            }
        }
        $author = $p->author_user_id === null ? null : DB::table('users')->where('id', $p->author_user_id)->value('display_name');
        $iso = fn ($v): ?string => $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
        $out = [
            'id' => (string) $p->id, 'title' => (string) $p->title, 'body' => $p->body, 'kind' => (string) $p->kind, 'status' => (string) $p->status,
            'requires_read_confirmation' => (bool) $p->requires_read_confirmation, 'is_pinned' => (bool) $p->is_pinned, 'allow_comments' => (bool) $p->allow_comments,
            'publish_at' => $iso($p->publish_at), 'expires_at' => $iso($p->expires_at), 'published_at' => $iso($p->published_at), 'archived_at' => $iso($p->archived_at),
            'version' => (int) $p->version, 'previous_post_id' => $p->previous_post_id, 'author_user_id' => $p->author_user_id, 'author_name' => $author,
            'team_only' => (bool) $p->team_only, 'channels' => json_decode((string) $p->channels, true) ?: ['in_app'],
            'attachment_file_ids' => json_decode((string) $p->attachment_file_ids, true) ?: [], 'cover_file_id' => $p->cover_file_id,
            'audience_all' => $audience->contains(fn ($a): bool => (bool) $a->include_all),
            'audience' => $manages ? $audience->reject(fn ($a): bool => (bool) $a->include_all)->map(fn ($a): array => [
                'legal_entity_id' => $a->legal_entity_id, 'site_id' => $a->site_id, 'org_unit_id' => $a->org_unit_id, 'include_subunits' => (bool) $a->include_subunits,
                'job_profile_id' => $a->job_profile_id, 'manager_employment_id' => $a->manager_employment_id, 'employment_id' => $a->employment_id,
            ])->values()->all() : [],
            'audience_size' => $p->audience_size === null ? null : (int) $p->audience_size,
            'review_comment' => $manages ? $p->review_comment : null, 'is_automatic' => (bool) $p->is_automatic,
            'event' => $p->kind === 'event' ? $this->events->forPost((string) $p->id, $userId) : null,
            'my_read_at' => $iso($read?->read_at), 'my_confirmed_at' => $iso($read?->confirmed_at),
            'allowed_actions' => $actions,
            'created_at' => $iso($p->created_at), 'updated_at' => $iso($p->updated_at),
        ];
        if ($detail && $p->requires_read_confirmation && $p->status === 'published' && $this->can($userId, 'engagement.announcements.view_reads')) {
            $out['reads'] = $this->reads((string) $p->id, null)['summary'];
        }

        return $out;
    }
}
