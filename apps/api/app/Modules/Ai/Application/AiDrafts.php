<?php

namespace App\Modules\Ai\Application;

use App\Modules\Ai\Domain\AiDraftStateMachine;
use App\Modules\Ai\Domain\AiPrompt;
use App\Modules\Ai\Domain\Ports\AiProvider;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * IAR-4 · Redacción asistida: descripción de puesto, comunicado, preguntas de entrevista y devolución.
 *  - El texto se genera solo con el contexto que el usuario ya puede ver: el perfil de puesto si tiene
 *    org.job_profiles.view; el nombre de la persona si está en su alcance de people.employments.view. Nada de sueldos,
 *    salud, denuncias ni sanciones (RN-IAR-07).
 *  - Todo texto queda como borrador de IA (ai_suggestions «proposed») hasta que una persona lo acepta, tal cual o
 *    editado; puede regenerarse (el anterior queda rechazado y enlazado) o descartarse. Aceptar no publica ni ejecuta
 *    nada (IAR-8): la persona lo usa en el flujo normal con su propio permiso.
 *  - Cada borrador es un uso en la bitácora de IA («redaccion»); aceptar y descartar quedan auditados.
 */
final class AiDrafts
{
    public const LOG_USE_CASE = 'redaccion';

    public const KINDS = ['job_description', 'announcement', 'interview_questions', 'feedback'];

    public function __construct(
        private readonly AiAccess $access,
        private readonly AiProvider $provider,
        private readonly AiUsageLog $log,
        private readonly AiDraftStateMachine $machine,
        private readonly DataScope $scope,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{kind: string, instructions: string, subject_type?: string|null, subject_id?: string|null}  $input
     * @return array<string, mixed>
     */
    public function create(array $input, string $userId, EffectivePermissions $permissions, string $locale): array
    {
        $this->access->require(AiUseCaseSettings::DRAFTING, $userId);
        $context = $this->context($input['subject_type'] ?? null, $input['subject_id'] ?? null, $userId, $permissions);

        return $this->generate($input['kind'], $input['instructions'], $input['subject_type'] ?? null, $input['subject_id'] ?? null, $context, 0, null, $userId, $permissions, $locale);
    }

    /**
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(string $userId, ?string $status): array
    {
        $q = DB::table('ai_suggestions')->where('created_by_user_id', $userId)->whereIn('kind', self::KINDS);
        if ($status !== null) {
            $q->where('status', $status);
        }
        $rows = $q->orderByDesc('created_at')->limit(100)->get()->all();

        return ['data' => array_values(array_map(fn (\stdClass $r): array => $this->present($r), $rows)), 'total' => count($rows)];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId): array
    {
        return $this->present($this->row($id, $userId));
    }

    /**
     * @return array<string, mixed>
     */
    public function regenerate(string $id, string $userId, EffectivePermissions $permissions, string $locale): array
    {
        $row = $this->row($id, $userId);
        $this->machine->getNextState((string) $row->status, AiDraftStateMachine::REGENERATE);
        $this->access->require(AiUseCaseSettings::DRAFTING, $userId);
        $content = $this->content($row);
        $context = $this->context($row->subject_type, $row->subject_id, $userId, $permissions);
        $variant = (int) ($content['variant'] ?? 0) + 1;

        return DB::transaction(function () use ($row, $content, $context, $variant, $userId, $permissions, $locale): array {
            DB::table('ai_suggestions')->where('id', $row->id)->update(['status' => 'rejected', 'decided_by_user_id' => $userId, 'decided_at' => now(),
                'decision_reason' => 'regenerated', 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);

            return $this->generate((string) $row->kind, (string) ($content['instructions'] ?? ''), $row->subject_type, $row->subject_id, $context, $variant, (string) $row->id,
                $userId, $permissions, $locale);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function accept(string $id, ?string $finalText, string $userId): array
    {
        $row = $this->row($id, $userId);
        $content = $this->content($row);
        $edited = $finalText !== null && trim($finalText) !== trim((string) ($content['text'] ?? ''));
        $next = $this->machine->getNextState((string) $row->status, $edited ? AiDraftStateMachine::ACCEPT_EDITED : AiDraftStateMachine::ACCEPT);
        $before = $this->present($row);
        DB::table('ai_suggestions')->where('id', $id)->update(['status' => $next, 'decided_by_user_id' => $userId, 'decided_at' => now(),
            'final_content' => json_encode(['text' => $edited ? trim((string) $finalText) : (string) ($content['text'] ?? '')]),
            'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
        $after = $this->show($id, $userId);
        $this->audit->record('ai.drafts.accept', 'ai_suggestion', $id, ['status' => $before['status']], ['status' => $after['status'], 'edited' => $edited]);

        return $after;
    }

    /**
     * @return array<string, mixed>
     */
    public function discard(string $id, ?string $reason, string $userId): array
    {
        $row = $this->row($id, $userId);
        $next = $this->machine->getNextState((string) $row->status, AiDraftStateMachine::DISCARD);
        DB::table('ai_suggestions')->where('id', $id)->update(['status' => $next, 'decided_by_user_id' => $userId, 'decided_at' => now(),
            'decision_reason' => $reason ?? 'discarded', 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
        $after = $this->show($id, $userId);
        $this->audit->record('ai.drafts.discard', 'ai_suggestion', $id, ['status' => (string) $row->status], ['status' => $after['status']], $reason);

        return $after;
    }

    /**
     * @param  list<array{id: string, title: string, body: string}>  $context
     * @return array<string, mixed>
     */
    private function generate(string $kind, string $instructions, ?string $subjectType, ?string $subjectId, array $context, int $variant, ?string $previousId,
        string $userId, EffectivePermissions $permissions, string $locale): array
    {
        $completion = $this->provider->draft(new AiPrompt($kind, $instructions, $locale, $context, $variant));
        $interaction = $this->log->record(
            useCase: self::LOG_USE_CASE, userId: $userId, question: $kind.': '.$instructions, response: $completion->text,
            dataScopes: array_values(array_unique(array_map(fn (array $c): string => explode(':', $c['id'])[0], $context))) ?: ['none'],
            permissions: array_values(array_filter(['ai.drafts.create', 'org.job_profiles.view', 'people.employments.view'], fn (string $p): bool => $permissions->has($p))),
            citations: [], provider: $this->provider->name(), model: $completion->model, inputTokens: $completion->inputTokens, outputTokens: $completion->outputTokens,
            references: ['draft' => ['kind' => $kind, 'context' => array_map(fn (array $c): string => $c['id'], $context)]],
        );
        $id = (string) DB::table('ai_suggestions')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'ai_interaction_id' => $interaction, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'kind' => $kind, 'content' => json_encode(['text' => $completion->text, 'instructions' => $instructions, 'variant' => $variant, 'explanation' => $completion->explanation,
                'context' => array_map(fn (array $c): array => ['id' => $c['id'], 'title' => $c['title']], $context)]),
            'status' => 'proposed', 'created_by_user_id' => $userId, 'previous_suggestion_id' => $previousId,
        ], 'id');

        return $this->show($id, $userId);
    }

    /**
     * Contexto visible para el usuario (o 404 si pide un sujeto que no puede ver).
     *
     * @return list<array{id: string, title: string, body: string}>
     */
    private function context(?string $type, ?string $id, string $userId, EffectivePermissions $permissions): array
    {
        if ($type === null || $id === null) {
            return [];
        }
        $notFound = new AyniException('not_found', 404, (string) trans('errors.not_found'));
        if (! Str::isUuid($id)) {
            throw $notFound;
        }
        if ($type === 'job_profile') {
            $p = $permissions->has('org.job_profiles.view') ? DB::table('job_profiles')->where('id', $id)->whereNull('deleted_at')->first(['id', 'name', 'mission', 'functions', 'requirements']) : null;
            if ($p === null) {
                throw $notFound;
            }

            return [['id' => 'job_profile:'.$p->id, 'title' => (string) $p->name, 'body' => trim(implode("\n", array_filter([(string) $p->mission, (string) $p->functions, (string) $p->requirements])))]];
        }
        if ($type === 'employment') {
            $scope = $permissions->has('people.employments.view') ? $this->scope->employmentScope($userId, 'people.employments.view') : ['SELECT NULL::uuid WHERE false', []];
            $q = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $id)->whereNull('e.deleted_at');
            if ($scope !== null) {
                $q->whereRaw("e.id IN ({$scope[0]})", $scope[1]);
            }
            $e = $q->first(['e.id', DB::raw('coalesce(p.preferred_name, p.first_names) AS name')]);
            if ($e === null) {
                throw $notFound;
            }

            return [['id' => 'employment:'.$e->id, 'title' => (string) $e->name, 'body' => (string) $e->name]];
        }

        throw $notFound;
    }

    private function row(string $id, string $userId): \stdClass
    {
        $row = Str::isUuid($id) ? DB::table('ai_suggestions')->where('id', $id)->where('created_by_user_id', $userId)->whereIn('kind', self::KINDS)->first() : null;
        if (! $row instanceof \stdClass) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function content(\stdClass $row): array
    {
        $c = is_string($row->content) ? json_decode($row->content, true) : null;

        return is_array($c) ? $c : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r): array
    {
        $content = $this->content($r);
        $final = is_string($r->final_content) ? json_decode($r->final_content, true) : null;
        $status = (string) $r->status;

        return [
            'id' => (string) $r->id,
            'kind' => (string) $r->kind,
            'status' => $status,
            'is_ai_draft' => $status === 'proposed',
            'text' => (string) ($content['text'] ?? ''),
            'final_text' => is_array($final) ? ($final['text'] ?? null) : null,
            'instructions' => (string) ($content['instructions'] ?? ''),
            'explanation' => (string) ($content['explanation'] ?? ''),
            'context' => is_array($content['context'] ?? null) ? $content['context'] : [],
            'subject_type' => $r->subject_type,
            'subject_id' => $r->subject_id,
            'previous_suggestion_id' => $r->previous_suggestion_id,
            'interaction_id' => (string) $r->ai_interaction_id,
            'provider_is_fake' => $this->provider->isFake(),
            'created_at' => now()->parse((string) $r->created_at)->toIso8601String(),
            'decided_at' => $r->decided_at === null ? null : now()->parse((string) $r->decided_at)->toIso8601String(),
            'allowed_actions' => $this->machine->userActions($status),
        ];
    }
}
