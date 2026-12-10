<?php

namespace App\Modules\Recognitions\Application;

use App\Modules\Recognitions\Domain\RecognitionModerationStateMachine as Moderation;
use App\Shared\Audit\AuditLogger;
use App\Shared\Labor\MasterData;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * REC-2 · REC-3 · Reconocer a un compañero y muro de reconocimientos.
 *
 *  - RN-REC-01: nadie se reconoce a sí mismo.
 *  - RN-REC-03: ocultar por moderación conserva el reconocimiento con el motivo y avisa al autor.
 *  - RN-REC-04: con el muro desactivado, solo lo ven emisor, receptores y sus jefes.
 *  - RN-REC-05: si todos los receptores cesaron, deja de mostrarse en el muro activo (queda en el historial de la ficha).
 *  - Segmentación por empresa del muro (parámetro reconocimientos.muro_por_empresa).
 */
final class Wall
{
    private Moderation $moderation;

    public function __construct(
        private readonly RecognitionsAccess $access,
        private readonly MasterData $master,
        private readonly ParameterResolver $parameters,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
    ) {
        $this->moderation = new Moderation;
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function give(array $in, string $userId): array
    {
        $ids = $in['recipient_employment_ids'] ?? null;
        if (! is_array($ids) || $ids === []) {
            throw RecognitionsAccess::invalid('recipient_employment_ids', (string) trans('recognitions.wall.recipients_required'));
        }
        $recipients = [];
        foreach ($ids as $id) {
            $e = is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1
                ? DB::table('employments')->where('id', $id)->whereNull('deleted_at')->whereIn('status', ['active', 'suspended', 'terminating'])->first(['id', 'legal_entity_id']) : null;
            if ($e === null) {
                throw RecognitionsAccess::invalid('recipient_employment_ids', (string) trans('recognitions.wall.recipient_invalid'));
            }
            $recipients[(string) $e->id] = (string) $e->legal_entity_id;
        }
        $own = $this->access->ownEmployments($userId);
        // RN-REC-01 · Nadie se reconoce a sí mismo.
        if (array_intersect(array_keys($recipients), $own) !== []) {
            throw RecognitionsAccess::invalid('recipient_employment_ids', (string) trans('recognitions.wall.self_recognition'), 'self_recognition');
        }
        $value = is_string($in['company_value_id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $in['company_value_id']) === 1
            ? DB::table('company_values')->where('id', $in['company_value_id'])->whereNull('deleted_at')->where('status', 'active')->first() : null;
        if ($value === null) {
            throw RecognitionsAccess::invalid('company_value_id', (string) trans('recognitions.wall.value_required'));
        }
        $badgeId = null;
        if (($in['recognition_badge_id'] ?? null) !== null) {
            $badge = is_string($in['recognition_badge_id']) && preg_match('/^[0-9a-f-]{36}$/i', $in['recognition_badge_id']) === 1
                ? DB::table('recognition_badges')->where('id', $in['recognition_badge_id'])->whereNull('deleted_at')->where('status', 'active')->first() : null;
            if ($badge === null || (string) $badge->company_value_id !== (string) $value->id) {
                throw RecognitionsAccess::invalid('recognition_badge_id', (string) trans('recognitions.wall.badge_invalid'));
            }
            $badgeId = (string) $badge->id;
        }
        $message = is_string($in['message'] ?? null) ? trim($in['message']) : '';
        if ($message === '') {
            throw RecognitionsAccess::invalid('message', (string) trans('recognitions.wall.message_required'));
        }
        $visibility = $in['visibility'] ?? 'public';
        if (! in_array($visibility, ['public', 'team', 'private'], true)) {
            throw RecognitionsAccess::invalid('visibility', (string) trans('recognitions.wall.visibility_invalid'));
        }
        $giverEmployment = $own[0] ?? null;
        $entity = $giverEmployment !== null ? (string) DB::table('employments')->where('id', $giverEmployment)->value('legal_entity_id') : (string) reset($recipients);
        $today = CarbonImmutable::now()->toDateString();

        $id = DB::transaction(function () use ($userId, $giverEmployment, $value, $badgeId, $message, $visibility, $entity, $recipients, $today): string {
            $id = (string) DB::table('recognitions')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'giver_user_id' => $userId, 'giver_employment_id' => $giverEmployment,
                'company_value_id' => (string) $value->id, 'recognition_badge_id' => $badgeId, 'message' => $message,
                'visibility' => $visibility, 'legal_entity_id' => $entity,
            ]);
            $notify = [];
            foreach (array_keys($recipients) as $employmentId) {
                $assignment = $this->master->at($employmentId, $today);
                DB::table('recognition_recipients')->insert([
                    'tenant_id' => TenancyScope::requireTenant(), 'recognition_id' => $id, 'employment_id' => $employmentId,
                    'org_unit_id' => $assignment['org_unit_id'] ?? null,
                ]);
                $notify = array_merge($notify, $this->access->usersOf($employmentId));
                // REC-2 · Aviso también al jefe del reconocido.
                $manager = $assignment['manager_employment_id'] ?? null;
                if (is_string($manager)) {
                    $notify = array_merge($notify, $this->access->usersOf($manager));
                }
            }
            $this->audit->record('recognition.created', 'recognition', $id, null, ['company_value_id' => (string) $value->id, 'recognition_badge_id' => $badgeId,
                'visibility' => $visibility, 'recipient_employment_ids' => array_keys($recipients)]);
            $this->outbox->record(DomainEventTypes::RECOGNITION_GIVEN, 'recognition', $id, ['recognition_id' => $id,
                'recipient_employment_ids' => array_keys($recipients), 'visibility' => $visibility, 'company_value_id' => (string) $value->id]);
            $names = array_map(fn (string $e): string => (string) $this->access->personName($e), array_keys($recipients));
            $notify = array_values(array_diff(array_unique($notify), [$userId]));
            if ($notify !== []) {
                $this->notifier->notify('recognition.received', $notify, ['giver' => (string) DB::table('users')->where('id', $userId)->value('display_name'),
                    'recipients' => implode(', ', $names), 'value' => (string) $value->name], 'recognition', $id);
            }

            return $id;
        });

        return $this->present($this->row($id), $userId);
    }

    /**
     * Muro: lo visible para el usuario, del más reciente al más antiguo.
     *
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function wall(string $userId, array $filters): array
    {
        $q = DB::table('recognitions as r')->whereNull('r.deleted_at');
        $moderator = $this->access->has($userId, 'engagement.recognitions.hide');
        if (($filters['status'] ?? null) === 'hidden' && $moderator) {
            $q->whereNotNull('r.hidden_at')->where('r.visibility', '<>', 'private');
        } else {
            $this->visible($q, $userId, true);
        }
        if (isset($filters['company_value_id'])) {
            $q->where('r.company_value_id', $filters['company_value_id']);
        }
        if (isset($filters['org_unit_id'])) {
            $q->whereExists(fn (Builder $s) => $s->from('recognition_recipients as rr')->whereColumn('rr.recognition_id', 'r.id')->where('rr.org_unit_id', $filters['org_unit_id']));
        }
        if (isset($filters['legal_entity_id'])) {
            $q->where('r.legal_entity_id', $filters['legal_entity_id']);
        }

        return array_values($q->orderByDesc('r.created_at')->limit(100)->get(['r.*'])->map(fn (\stdClass $r): array => $this->present($r, $userId))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        return $this->present($this->visibleRow($id, $userId), $userId);
    }

    /**
     * Reconocimientos recibidos y dados de una relación laboral (pestaña de la ficha). Se conservan aunque el
     * receptor haya cesado (RN-REC-05); lo privado solo se muestra a los involucrados y a quien modera.
     *
     * @return array{received: list<array<string, mixed>>, given: list<array<string, mixed>>}
     */
    public function ofEmployment(string $employmentId, string $userId): array
    {
        if (! preg_match('/^[0-9a-f-]{36}$/i', $employmentId) || ! $this->access->reaches($userId, 'engagement.recognitions.view', $employmentId)) {
            throw RecognitionsAccess::notFound();
        }
        $received = DB::table('recognitions as r')->whereNull('r.deleted_at')
            ->whereExists(fn (Builder $s) => $s->from('recognition_recipients as rr')->whereColumn('rr.recognition_id', 'r.id')->where('rr.employment_id', $employmentId));
        $this->visible($received, $userId, false);
        $given = DB::table('recognitions as r')->whereNull('r.deleted_at')->where('r.giver_employment_id', $employmentId);
        $this->visible($given, $userId, false);

        return [
            'received' => array_values($received->orderByDesc('r.created_at')->get(['r.*'])->map(fn (\stdClass $r): array => $this->present($r, $userId))->all()),
            'given' => array_values($given->orderByDesc('r.created_at')->get(['r.*'])->map(fn (\stdClass $r): array => $this->present($r, $userId))->all()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function react(string $id, string $userId, string $kind): array
    {
        $r = $this->visibleRow($id, $userId);
        $this->assertNotHidden($r);
        if (! in_array($kind, ['like', 'applause', 'heart'], true)) {
            throw RecognitionsAccess::invalid('kind', (string) trans('recognitions.wall.reaction_invalid'));
        }
        DB::table('recognition_reactions')->insertOrIgnore(['tenant_id' => TenancyScope::requireTenant(), 'recognition_id' => $id, 'user_id' => $userId, 'kind' => $kind]);

        return $this->present($this->row($id), $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function unreact(string $id, string $userId, string $kind): array
    {
        $this->visibleRow($id, $userId);
        DB::table('recognition_reactions')->where('recognition_id', $id)->where('user_id', $userId)->where('kind', $kind)->delete();

        return $this->present($this->row($id), $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function comment(string $id, string $userId, mixed $body): array
    {
        $r = $this->visibleRow($id, $userId);
        $this->assertNotHidden($r);
        $text = is_string($body) ? trim($body) : '';
        if ($text === '') {
            throw RecognitionsAccess::invalid('body', (string) trans('recognitions.wall.comment_required'));
        }
        $commentId = (string) DB::table('recognition_comments')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'recognition_id' => $id, 'user_id' => $userId, 'body' => $text]);
        $this->audit->record('recognition_comment.created', 'recognition_comment', $commentId, null, ['recognition_id' => $id]);

        return $this->present($this->row($id), $userId);
    }

    /**
     * RN-REC-03 · Moderación: deja de verse en el muro, se conserva con el motivo y se avisa al autor.
     *
     * @return array<string, mixed>
     */
    public function hide(string $id, string $userId, ?string $reason): array
    {
        $r = $this->row($id);
        $to = $this->moderation->getNextState($r->hidden_at === null ? 'visible' : 'hidden', Moderation::HIDE);
        if ($reason === null) {
            throw RecognitionsAccess::invalid('reason', (string) trans('recognitions.wall.reason_required'));
        }
        DB::transaction(function () use ($r, $id, $userId, $reason, $to): void {
            DB::table('recognitions')->where('id', $id)->update(['hidden_at' => CarbonImmutable::now(), 'hidden_by_user_id' => $userId, 'hidden_reason' => $reason]);
            $this->audit->record('recognition.hidden', 'recognition', $id, ['status' => 'visible'], ['status' => $to, 'reason' => $reason]);
            $this->outbox->record(DomainEventTypes::RECOGNITION_HIDDEN, 'recognition', $id, ['recognition_id' => $id, 'reason' => $reason]);
            $this->notifier->notify('recognition.hidden', [(string) $r->giver_user_id], ['reason' => $reason], 'recognition', $id);
        });

        return $this->present($this->row($id), $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function hideComment(string $commentId, string $userId, ?string $reason): array
    {
        $c = preg_match('/^[0-9a-f-]{36}$/i', $commentId) === 1 ? DB::table('recognition_comments')->where('id', $commentId)->whereNull('deleted_at')->first() : null;
        if ($c === null) {
            throw RecognitionsAccess::notFound();
        }
        $this->moderation->getNextState($c->hidden_at === null ? 'visible' : 'hidden', Moderation::HIDE);
        if ($reason === null) {
            throw RecognitionsAccess::invalid('reason', (string) trans('recognitions.wall.reason_required'));
        }
        DB::transaction(function () use ($c, $commentId, $userId, $reason): void {
            DB::table('recognition_comments')->where('id', $commentId)->update(['hidden_at' => CarbonImmutable::now(), 'hidden_by_user_id' => $userId, 'hidden_reason' => $reason]);
            $this->audit->record('recognition_comment.hidden', 'recognition_comment', $commentId, ['status' => 'visible'], ['status' => 'hidden', 'reason' => $reason]);
            $this->notifier->notify('recognition.hidden', [(string) $c->user_id], ['reason' => $reason], 'recognition', (string) $c->recognition_id);
        });

        return $this->present($this->row((string) $c->recognition_id), $userId);
    }

    /**
     * Condición de visibilidad para el usuario. En el muro ($wallOnly) lo público exige muro activo y algún receptor
     * vigente (RN-REC-05); en la ficha se conserva el historial.
     */
    private function visible(Builder $q, string $userId, bool $wallOnly): void
    {
        $today = CarbonImmutable::now()->toDateString();
        $own = $this->access->ownEmployments($userId);
        $involvedEmployments = array_values(array_unique(array_merge($own, $this->access->teamEmployments($userId, $today))));
        $moderator = $this->access->has($userId, 'engagement.recognitions.hide');
        $wallActive = $this->parameters->value('reconocimientos.muro_activo') !== false;
        $byEntity = $this->parameters->value('reconocimientos.muro_por_empresa') === true;
        $entities = $own === [] ? [] : array_values(DB::table('employments')->whereIn('id', $own)->distinct()->pluck('legal_entity_id')->map(fn ($v): string => (string) $v)->all());
        $units = $own === [] ? [] : array_values(DB::table('employment_assignments')->whereIn('employment_id', $own)->whereNull('deleted_at')
            ->where('valid_from', '<=', $today)->where(fn ($s) => $s->whereNull('valid_to')->orWhere('valid_to', '>=', $today))
            ->distinct()->pluck('org_unit_id')->map(fn ($v): string => (string) $v)->all());

        $q->where(function (Builder $w) use ($userId, $involvedEmployments, $moderator, $wallActive, $byEntity, $entities, $units, $wallOnly): void {
            // Involucrados: emisor, receptores y sus jefes (RN-REC-04). El autor ve lo oculto con el motivo.
            $w->where('r.giver_user_id', $userId);
            if ($involvedEmployments !== []) {
                $w->orWhere(fn (Builder $i) => $i->whereNull('r.hidden_at')->whereExists(fn (Builder $s) => $s->from('recognition_recipients as rr')
                    ->whereColumn('rr.recognition_id', 'r.id')->whereIn('rr.employment_id', $involvedEmployments)));
            }
            if (! $wallActive) {
                return;
            }
            $w->orWhere(function (Builder $p) use ($moderator, $byEntity, $entities, $units, $wallOnly): void {
                if (! $moderator) {
                    $p->whereNull('r.hidden_at');
                }
                if ($byEntity && ! $moderator) {
                    $p->whereIn('r.legal_entity_id', $entities);
                }
                if ($wallOnly) {
                    $p->whereExists(fn (Builder $s) => $s->from('recognition_recipients as rr')->join('employments as e', 'e.id', '=', 'rr.employment_id')
                        ->whereColumn('rr.recognition_id', 'r.id')->whereIn('e.status', ['active', 'suspended', 'terminating']));
                }
                $p->where(function (Builder $v) use ($units): void {
                    $v->where('r.visibility', 'public');
                    if ($units !== []) {
                        $v->orWhere(fn (Builder $t) => $t->where('r.visibility', 'team')->whereExists(fn (Builder $s) => $s->from('recognition_recipients as rr')
                            ->whereColumn('rr.recognition_id', 'r.id')->whereIn('rr.org_unit_id', $units)));
                    }
                });
            });
        });
    }

    private function visibleRow(string $id, string $userId): \stdClass
    {
        if (preg_match('/^[0-9a-f-]{36}$/i', $id) !== 1) {
            throw RecognitionsAccess::notFound();
        }
        $q = DB::table('recognitions as r')->whereNull('r.deleted_at')->where('r.id', $id);
        $this->visible($q, $userId, false);
        $r = $q->first(['r.*']);
        if ($r === null) {
            throw RecognitionsAccess::notFound();
        }

        return $r;
    }

    private function row(string $id): \stdClass
    {
        $r = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('recognitions')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($r === null) {
            throw RecognitionsAccess::notFound();
        }

        return $r;
    }

    private function assertNotHidden(\stdClass $r): void
    {
        if ($r->hidden_at !== null) {
            throw RecognitionsAccess::conflict('recognition_hidden', (string) trans('recognitions.wall.hidden'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $r, string $userId): array
    {
        $moderator = $this->access->has($userId, 'engagement.recognitions.hide');
        $isAuthor = (string) $r->giver_user_id === $userId;
        $value = $r->company_value_id === null ? null : DB::table('company_values')->where('id', $r->company_value_id)->first(['id', 'name', 'icon']);
        $badge = $r->recognition_badge_id === null ? null : DB::table('recognition_badges')->where('id', $r->recognition_badge_id)->first(['id', 'name', 'icon']);
        $recipients = DB::table('recognition_recipients as rr')->leftJoin('org_units as u', 'u.id', '=', 'rr.org_unit_id')
            ->where('rr.recognition_id', $r->id)->get(['rr.employment_id', 'rr.org_unit_id', 'u.name as org_unit_name']);
        $reactions = DB::table('recognition_reactions')->where('recognition_id', $r->id)->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind');
        $mine = DB::table('recognition_reactions')->where('recognition_id', $r->id)->where('user_id', $userId)->pluck('kind');
        $comments = DB::table('recognition_comments as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')->where('c.recognition_id', $r->id)->whereNull('c.deleted_at')
            ->when(! $moderator, fn ($q) => $q->where(fn ($w) => $w->whereNull('c.hidden_at')->orWhere('c.user_id', $userId)))
            ->orderBy('c.created_at')->get(['c.id', 'c.user_id', 'u.display_name', 'c.body', 'c.hidden_at', 'c.hidden_reason', 'c.created_at']);
        $hidden = $r->hidden_at !== null;

        return [
            'id' => (string) $r->id,
            'giver_user_id' => (string) $r->giver_user_id,
            'giver_name' => DB::table('users')->where('id', $r->giver_user_id)->value('display_name'),
            'giver_employment_id' => $r->giver_employment_id === null ? null : (string) $r->giver_employment_id,
            'company_value_id' => $value === null ? null : (string) $value->id,
            'company_value' => $value === null ? null : ['id' => (string) $value->id, 'name' => (string) $value->name, 'icon' => $value->icon],
            'recognition_badge_id' => $badge === null ? null : (string) $badge->id,
            'badge' => $badge === null ? null : ['id' => (string) $badge->id, 'name' => (string) $badge->name, 'icon' => $badge->icon],
            'message' => (string) $r->message,
            'visibility' => (string) $r->visibility,
            'legal_entity_id' => $r->legal_entity_id === null ? null : (string) $r->legal_entity_id,
            'recipients' => array_values($recipients->map(fn (\stdClass $x): array => ['employment_id' => (string) $x->employment_id,
                'name' => $this->access->personName((string) $x->employment_id), 'org_unit_id' => $x->org_unit_id === null ? null : (string) $x->org_unit_id,
                'org_unit_name' => $x->org_unit_name])->all()),
            'reactions' => array_map(fn ($n): int => (int) $n, $reactions->all()),
            'my_reactions' => array_values($mine->map(fn ($k): string => (string) $k)->all()),
            'comments' => array_values($comments->map(fn (\stdClass $c): array => ['id' => (string) $c->id, 'user_id' => (string) $c->user_id, 'user_name' => $c->display_name,
                'body' => (string) $c->body, 'hidden' => $c->hidden_at !== null, 'hidden_reason' => $c->hidden_at !== null ? $c->hidden_reason : null,
                'allowed_actions' => $moderator && $c->hidden_at === null ? [Moderation::HIDE] : [], 'created_at' => $c->created_at])->all()),
            'status' => $hidden ? 'hidden' : 'visible',
            'hidden_at' => $hidden && ($moderator || $isAuthor) ? $r->hidden_at : null,
            'hidden_reason' => $hidden && ($moderator || $isAuthor) ? $r->hidden_reason : null,
            'allowed_actions' => $moderator ? $this->moderation->allowedActions($hidden ? 'hidden' : 'visible') : [],
            'created_at' => $r->created_at,
        ];
    }
}
