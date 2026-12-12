<?php

namespace App\Modules\Ai\Application;

use App\Modules\Ai\Application\Tools\AiDataTools;
use App\Modules\Ai\Application\Tools\AiToolRegistry;
use App\Modules\Ai\Domain\AiCompletion;
use App\Modules\Ai\Domain\AiPrompt;
use App\Modules\Ai\Domain\Ports\AiProvider;
use App\Shared\Permissions\EffectivePermissions;

/**
 * IAR-12 · Asistente de ayuda con los datos del propio usuario (saldo de vacaciones, última boleta publicada).
 *  - Es un caso de uso aparte del asistente documental (help_assistant_personal) que el administrador activa por
 *    separado, y exige ai.help_assistant.use_personal_data.
 *  - Solo usa herramientas personales tipadas que leen relaciones de la propia persona; una relación ajena da 404
 *    (como en la API) y nunca se responde con datos de otra persona.
 *  - Si no hay herramienta que aplique, lo dice y enlaza a la pantalla donde está el dato (RN-IAR-16).
 * Cada uso queda en la bitácora de IA con caso de uso «ayuda_datos».
 */
final class PersonalHelpAssistant
{
    public const LOG_USE_CASE = 'ayuda_datos';

    public function __construct(
        private readonly AiAccess $access,
        private readonly AiProvider $provider,
        private readonly AiToolRegistry $registry,
        private readonly AiDataTools $tools,
        private readonly AiUsageLog $log,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function ask(string $question, ?string $employmentId, string $userId, EffectivePermissions $permissions, string $locale): array
    {
        $availability = $this->access->require(AiUseCaseSettings::HELP_ASSISTANT_PERSONAL, $userId);
        $call = $this->provider->selectTool($question, $this->registry->offered('personal', $locale), $locale);
        $def = $call === null ? null : $this->registry->get($call->tool);
        if ($call === null || $def === null || $def['group'] !== 'personal') {
            $id = $this->record($question, $userId, $permissions, null, null, [], 'no_tool');

            return ['id' => $id, 'question' => $question, 'answered' => false, 'answer' => null,
                'explanation' => (string) trans('ai.personal.no_tool', [], $locale), 'data' => null, 'screens' => ['/mi-espacio/vacaciones', '/mi-espacio/boletas'],
                'provider_is_fake' => $this->provider->isFake(), 'remaining' => $availability['remaining']];
        }
        $result = $this->tools->run($call->tool, array_filter(['employment_id' => $employmentId]), $userId, $permissions, $locale);
        $completion = $this->provider->answer(new AiPrompt(self::LOG_USE_CASE, $question, $locale, [[
            'id' => $result['tool'], 'title' => $result['indicator'],
            'body' => (string) trans('ai.personal.fact', ['value' => (string) $result['value'], 'definition' => $result['definition']], $locale),
        ]]));
        $id = $this->record($question, $userId, $permissions, $completion->text, $completion, ['tool' => $call->tool, 'own' => true]);

        return [
            'id' => $id,
            'question' => $question,
            'answered' => $result['allowed'] && $result['value'] !== '—',
            'answer' => $completion->text,
            'explanation' => (string) trans('ai.personal.explanation', ['indicator' => $result['indicator']], $locale),
            'data' => ['tool' => $result['tool'], 'indicator' => $result['indicator'], 'value' => $result['value'], 'unit' => $result['unit'], 'detail_path' => $result['detail_path']],
            'screens' => $result['detail_path'] === null ? [] : [$result['detail_path']],
            'provider_is_fake' => $this->provider->isFake(),
            'remaining' => $availability['remaining'] === null ? null : max(0, $availability['remaining'] - 1),
        ];
    }

    /**
     * @param  array<string, mixed>  $references
     */
    private function record(string $question, string $userId, EffectivePermissions $permissions, ?string $response, ?AiCompletion $completion,
        array $references, ?string $block = null): string
    {
        return $this->log->record(
            useCase: self::LOG_USE_CASE, userId: $userId, question: $question, response: $response, dataScopes: ['own_data'],
            permissions: $permissions->has('ai.help_assistant.use_personal_data') ? ['ai.help_assistant.use_personal_data'] : [],
            citations: [], provider: $this->provider->name(), model: $completion?->model, inputTokens: $completion->inputTokens ?? 0,
            outputTokens: $completion->outputTokens ?? 0, blockReason: $block, references: ['ai_tools' => $references],
        );
    }
}
