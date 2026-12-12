<?php

namespace App\Modules\Ai\Application;

use App\Modules\Ai\Domain\AiPrompt;
use App\Modules\Ai\Domain\Ports\AiProvider;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Settings\ParameterResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * IAR-5 · Resúmenes asistidos.
 *  - CV de un candidato: se resume el texto del CV dividido en párrafos y el resumen cita los párrafos en que se basa.
 *    No puntúa, no descarta ni ordena candidatos (RN-IAR-04): no devuelve puntaje ni posición, y no escribe en la
 *    postulación. Solo viaja el texto del CV: ni documento de identidad ni ajustes razonables (RN-IAR-07).
 *  - Comentarios abiertos de una encuesta: solo si las respuestas con comentario alcanzan el umbral de anonimato
 *    (el de la encuesta o encuestas.umbral_anonimato); si no, 409 below_anonymity_threshold sin llamar al proveedor.
 *    Al proveedor solo viajan los textos, sin respuesta, segmento ni fecha; el resumen cita comentarios por número.
 * Ambos exigen el permiso de lectura del dato original y quedan en la bitácora de IA (también si se bloquean).
 */
final class AiSummaries
{
    public const LOG_CV = 'resumen_cv';

    public const LOG_SURVEY = 'resumen_encuesta';

    private const MAX_PARTS = 40;

    public function __construct(
        private readonly AiAccess $access,
        private readonly AiProvider $provider,
        private readonly AiUsageLog $log,
        private readonly ParameterResolver $parameters,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function candidate(string $candidateId, string $userId, EffectivePermissions $permissions, string $locale): array
    {
        $this->assertPermission($permissions, 'recruiting.candidates.view');
        $c = Str::isUuid($candidateId) ? DB::table('candidates')->where('id', $candidateId)->whereNull('deleted_at')->whereNull('anonymized_at')->first(['id', 'cv_text']) : null;
        if ($c === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $this->access->require(AiUseCaseSettings::SUMMARIES, $userId);
        $paragraphs = $this->split((string) ($c->cv_text ?? ''));
        if ($paragraphs === []) {
            throw new AyniException('validation_failed', 422, (string) trans('errors.validation_failed'), [['field' => 'cv_text', 'rule' => 'required', 'message' => (string) trans('ai.summaries.no_cv_text')]]);
        }
        $sources = [];
        foreach ($paragraphs as $i => $p) {
            $sources[] = ['id' => 'p'.($i + 1), 'title' => (string) trans('ai.summaries.paragraph', ['n' => $i + 1], $locale), 'body' => $p];
        }
        $completion = $this->provider->answer(new AiPrompt(self::LOG_CV, (string) trans('ai.summaries.cv_question', [], $locale), $locale, $sources));
        $byId = array_column($sources, null, 'id');
        $citations = array_values(array_unique(array_filter($completion->citations, fn (string $id): bool => isset($byId[$id]))));
        $id = $this->log->record(useCase: self::LOG_CV, userId: $userId, question: 'candidate:'.$candidateId, response: $completion->text, dataScopes: ['candidate_cv'],
            permissions: ['ai.summaries.create', 'recruiting.candidates.view'], citations: [], provider: $this->provider->name(), model: $completion->model,
            inputTokens: $completion->inputTokens, outputTokens: $completion->outputTokens, references: ['candidate_id' => $candidateId, 'paragraphs' => $citations]);

        return [
            'id' => $id,
            'subject_type' => 'candidate',
            'subject_id' => $candidateId,
            'summary' => $completion->text,
            'explanation' => (string) trans('ai.summaries.cv_explanation', ['count' => count($citations)], $locale),
            'citations' => array_map(fn (string $cid): array => ['id' => $cid, 'label' => $byId[$cid]['title'], 'excerpt' => mb_substr($byId[$cid]['body'], 0, 240)], $citations),
            'ranks_candidates' => false,
            'is_ai_draft' => true,
            'provider_is_fake' => $this->provider->isFake(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function surveyComments(string $surveyId, string $userId, EffectivePermissions $permissions, string $locale): array
    {
        $this->assertPermission($permissions, 'engagement.surveys.comments.view');
        $survey = Str::isUuid($surveyId) ? DB::table('surveys')->where('id', $surveyId)->whereNull('deleted_at')->first(['id', 'min_responses_per_segment']) : null;
        if ($survey === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }
        $this->access->require(AiUseCaseSettings::SUMMARIES, $userId);
        $threshold = max(1, (int) ($survey->min_responses_per_segment ?? $this->parameters->value('encuestas.umbral_anonimato') ?? 1));
        $texts = DB::table('survey_answers as a')->join('survey_responses as r', 'r.id', '=', 'a.survey_response_id')
            ->where('r.survey_id', $surveyId)->whereNotNull('a.value_text')->whereRaw("btrim(a.value_text) <> ''")
            ->orderBy('a.id')->limit(500)->get(['a.value_text', 'a.survey_response_id']);
        $respondents = $texts->pluck('survey_response_id')->unique()->count();
        if ($respondents < $threshold) {
            $this->log->record(useCase: self::LOG_SURVEY, userId: $userId, question: 'survey:'.$surveyId, response: null, dataScopes: ['survey_comments'],
                permissions: ['ai.summaries.create', 'engagement.surveys.comments.view'], citations: [], provider: $this->provider->name(), model: null,
                inputTokens: 0, outputTokens: 0, blockReason: 'below_anonymity_threshold', references: ['survey_id' => $surveyId]);
            throw new AyniException('below_anonymity_threshold', 409, (string) trans('ai.summaries.below_threshold', ['min' => $threshold], $locale), [], ['min_responses' => $threshold]);
        }
        // Orden estable pero sin vínculo con la respuesta: los comentarios se numeran después de ordenarlos por texto.
        $comments = $texts->pluck('value_text')->map(fn (mixed $t): string => trim((string) $t))->sort()->values()->take(self::MAX_PARTS)->all();
        $sources = [];
        foreach ($comments as $i => $t) {
            $sources[] = ['id' => 'c'.($i + 1), 'title' => (string) trans('ai.summaries.comment', ['n' => $i + 1], $locale), 'body' => $t];
        }
        $completion = $this->provider->answer(new AiPrompt(self::LOG_SURVEY, (string) trans('ai.summaries.survey_question', [], $locale), $locale, $sources));
        $byId = array_column($sources, null, 'id');
        $citations = array_values(array_unique(array_filter($completion->citations, fn (string $id): bool => isset($byId[$id]))));
        $id = $this->log->record(useCase: self::LOG_SURVEY, userId: $userId, question: 'survey:'.$surveyId, response: $completion->text, dataScopes: ['survey_comments'],
            permissions: ['ai.summaries.create', 'engagement.surveys.comments.view'], citations: [], provider: $this->provider->name(), model: $completion->model,
            inputTokens: $completion->inputTokens, outputTokens: $completion->outputTokens, references: ['survey_id' => $surveyId, 'comments' => count($sources)]);

        return [
            'id' => $id,
            'subject_type' => 'survey',
            'subject_id' => $surveyId,
            'summary' => $completion->text,
            'explanation' => (string) trans('ai.summaries.survey_explanation', ['count' => count($sources), 'min' => $threshold], $locale),
            'citations' => array_map(fn (string $cid): array => ['id' => $cid, 'label' => $byId[$cid]['title'], 'excerpt' => mb_substr($byId[$cid]['body'], 0, 240)], $citations),
            'comments_considered' => count($sources),
            'is_ai_draft' => true,
            'provider_is_fake' => $this->provider->isFake(),
        ];
    }

    private function assertPermission(EffectivePermissions $permissions, string $permission): void
    {
        if (! $permissions->has($permission)) {
            throw new AyniException('forbidden', 403, (string) trans('errors.forbidden'), [], ['permission' => $permission]);
        }
    }

    /**
     * @return list<string>
     */
    private function split(string $text): array
    {
        $parts = preg_split('/\n\s*\n|\r\n\s*\r\n/', trim($text)) ?: [];

        return array_slice(array_values(array_filter(array_map('trim', $parts), fn (string $p): bool => $p !== '')), 0, self::MAX_PARTS);
    }
}
