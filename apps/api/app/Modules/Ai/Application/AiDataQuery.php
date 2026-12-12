<?php

namespace App\Modules\Ai\Application;

use App\Modules\Ai\Application\Tools\AiDataTools;
use App\Modules\Ai\Application\Tools\AiToolRegistry;
use App\Modules\Ai\Domain\AiCompletion;
use App\Modules\Ai\Domain\AiPrompt;
use App\Modules\Ai\Domain\Ports\AiProvider;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\EffectivePermissions;

/**
 * IAR-6 · Consulta en lenguaje natural. El proveedor solo elige una herramienta tipada del catálogo (nunca escribe SQL);
 * la herramienta corre con los permisos y el alcance del usuario (IAR-3) y la respuesta cita el indicador, su
 * definición y los filtros usados, con el enlace al detalle. Si la pregunta excede los permisos, lo dice sin revelar la
 * cifra (y el proveedor no recibe ningún dato).
 * IAR-7 · Explicación de métricas: compara el periodo actual con el anterior y el proveedor redacta la variación
 * citando esas cifras. La detección de anomalías vive en las alertas (ALE) como sugerencias de revisión.
 * Cada uso queda en la bitácora de IA, también los bloqueados (regla 13).
 */
final class AiDataQuery
{
    public const LOG_QUERY = 'consulta_datos';

    public const LOG_EXPLAIN = 'explicacion_metrica';

    public const EXPLAINABLE = ['headcount', 'joiners', 'leavers', 'turnover_rate'];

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
    public function ask(string $question, string $userId, EffectivePermissions $permissions, string $locale): array
    {
        $availability = $this->access->require(AiUseCaseSettings::DATA_QUERY, $userId);
        $call = $this->provider->selectTool($question, $this->registry->offered('query', $locale), $locale);
        if ($call === null || ($def = $this->registry->get($call->tool)) === null || $def['group'] !== 'query') {
            $id = $this->record($question, $userId, $permissions, null, null, [], 'no_tool');

            return $this->response($id, $question, false, null, (string) trans('ai.query.no_tool', ['indicators' => $this->indicatorNames($locale)], $locale), null, $availability);
        }
        $result = $this->tools->run($call->tool, $call->arguments, $userId, $permissions, $locale);
        if (! $result['allowed']) {
            $id = $this->record($question, $userId, $permissions, null, null, ['tool' => $call->tool], 'missing_permission');

            return $this->response($id, $question, false, null, (string) trans('ai.query.denied', ['indicator' => $result['indicator']], $locale),
                ['tool' => $result['tool'], 'indicator' => $result['indicator'], 'definition' => $result['definition'], 'missing_permission' => $result['missing_permission']], $availability);
        }
        $completion = $this->provider->answer(new AiPrompt(self::LOG_QUERY, $question, $locale, [[
            'id' => $result['tool'], 'title' => $result['indicator'],
            'body' => (string) trans('ai.query.fact', ['value' => $result['value'], 'unit' => $result['unit'], 'definition' => $result['definition'],
                'filters' => $this->filtersText($result['filters'])], $locale),
        ]]));
        $id = $this->record($question, $userId, $permissions, $completion->text, $completion, ['tool' => $call->tool, 'filters' => $result['filters']]);

        return $this->response($id, $question, true, $completion->text,
            (string) trans('ai.query.explanation', ['indicator' => $result['indicator'], 'filters' => $this->filtersText($result['filters'])], $locale),
            ['tool' => $result['tool'], 'indicator' => $result['indicator'], 'definition' => $result['definition'], 'value' => $result['value'], 'unit' => $result['unit'],
                'filters' => $result['filters'], 'detail_path' => $result['detail_path']], $availability);
    }

    /**
     * @return array<string, mixed>
     */
    public function explainMetric(string $metric, string $period, string $userId, EffectivePermissions $permissions, string $locale): array
    {
        $availability = $this->access->require(AiUseCaseSettings::DATA_QUERY, $userId);
        if (! in_array($metric, self::EXPLAINABLE, true)) {
            throw new AyniException('validation_failed', 422, (string) trans('errors.validation_failed'), [['field' => 'metric', 'rule' => 'in', 'message' => (string) trans('ai.query.unknown_metric')]]);
        }
        $current = $this->tools->run($metric, ['period' => $period], $userId, $permissions, $locale);
        if (! $current['allowed']) {
            $id = $this->record("{$metric}:{$period}", $userId, $permissions, null, null, ['tool' => $metric], 'missing_permission', self::LOG_EXPLAIN);

            return ['id' => $id, 'answered' => false, 'explanation' => (string) trans('ai.query.denied', ['indicator' => $current['indicator']], $locale),
                'metric' => ['tool' => $metric, 'indicator' => $current['indicator'], 'missing_permission' => $current['missing_permission']], 'provider_is_fake' => $this->provider->isFake(),
                'remaining' => $availability['remaining']];
        }
        [$from, $to] = $this->tools->period($period, 1);
        $previous = $this->tools->run($metric, ['period' => $period, 'from' => $from, 'to' => $to], $userId, $permissions, $locale);
        $previousValue = (string) $previous['value'];
        $cur = (float) ($current['value'] ?? 0);
        $prev = (float) $previousValue;
        $variation = $prev == 0.0 ? null : round(($cur - $prev) * 100 / $prev, 1);
        $facts = [
            ['id' => 'current', 'title' => (string) trans('ai.query.current_period', [], $locale),
                'body' => (string) trans('ai.query.fact', ['value' => $current['value'], 'unit' => $current['unit'], 'definition' => $current['definition'], 'filters' => $this->filtersText($current['filters'])], $locale)],
            ['id' => 'previous', 'title' => (string) trans('ai.query.previous_period', [], $locale),
                'body' => (string) trans('ai.query.fact', ['value' => $previousValue, 'unit' => $current['unit'], 'definition' => $current['definition'], 'filters' => $from.' – '.$to], $locale)],
        ];
        $completion = $this->provider->answer(new AiPrompt(self::LOG_EXPLAIN, (string) trans('ai.query.explain_question', ['indicator' => $current['indicator']], $locale), $locale, $facts));
        $id = $this->record("{$metric}:{$period}", $userId, $permissions, $completion->text, $completion, ['tool' => $metric, 'filters' => $current['filters']], null, self::LOG_EXPLAIN);

        return [
            'id' => $id,
            'answered' => true,
            'answer' => $completion->text,
            'explanation' => (string) trans('ai.query.variation', ['indicator' => $current['indicator'], 'current' => $current['value'], 'previous' => $previousValue,
                'variation' => $variation === null ? '—' : (string) $variation], $locale),
            'metric' => ['tool' => $metric, 'indicator' => $current['indicator'], 'definition' => $current['definition'], 'unit' => $current['unit'],
                'current' => $current['value'], 'previous' => $previousValue, 'variation_pct' => $variation, 'filters' => $current['filters'],
                'previous_filters' => ['from' => $from, 'to' => $to], 'detail_path' => $current['detail_path']],
            'citations' => array_values(array_filter($completion->citations, fn (string $c): bool => in_array($c, ['current', 'previous'], true))),
            'provider_is_fake' => $this->provider->isFake(),
            'remaining' => $availability['remaining'] === null ? null : $availability['remaining'] - 1,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function availableTools(EffectivePermissions $permissions, string $locale): array
    {
        $out = [];
        foreach (AiToolRegistry::TOOLS as $name => $t) {
            $out[] = ['name' => $name, 'group' => $t['group'], 'indicator' => (string) trans("ai.tools.{$name}.name", [], $locale),
                'definition' => (string) trans("ai.tools.{$name}.definition", [], $locale), 'read_only' => $t['read_only'],
                'allowed' => $permissions->has($t['permission']) && ($t['field_permission'] === null || $permissions->has($t['field_permission']))];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filtersText(array $filters): string
    {
        $parts = [];
        foreach ($filters as $k => $v) {
            if (is_scalar($v)) {
                $parts[] = $k.'='.(is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
            }
        }

        return implode(', ', $parts);
    }

    private function indicatorNames(string $locale): string
    {
        return implode(', ', array_map(fn (array $t): string => (string) trans("ai.tools.{$t['name']}.name", [], $locale), $this->registry->offered('query', $locale)));
    }

    /**
     * @param  array<string, mixed>  $references
     */
    private function record(string $question, string $userId, EffectivePermissions $permissions, ?string $response, ?AiCompletion $completion,
        array $references, ?string $block = null, string $useCase = self::LOG_QUERY): string
    {
        return $this->log->record(
            useCase: $useCase, userId: $userId, question: $question, response: $response, dataScopes: ['metrics'],
            permissions: array_values(array_filter(['ai.conversations.query_data', 'analytics.metrics.view', 'people.employments.salary.view'], fn (string $p): bool => $permissions->has($p))),
            citations: [], provider: $this->provider->name(), model: $completion?->model, inputTokens: $completion->inputTokens ?? 0,
            outputTokens: $completion->outputTokens ?? 0, blockReason: $block, references: ['ai_tools' => $references],
        );
    }

    /**
     * @param  array<string, mixed>|null  $metric
     * @param  array{remaining: int|null}  $availability
     * @return array<string, mixed>
     */
    private function response(string $id, string $question, bool $answered, ?string $answer, string $explanation, ?array $metric, array $availability): array
    {
        return ['id' => $id, 'question' => $question, 'answered' => $answered, 'answer' => $answer, 'explanation' => $explanation, 'metric' => $metric,
            'provider_is_fake' => $this->provider->isFake(), 'remaining' => $availability['remaining'] === null ? null : max(0, $availability['remaining'] - 1)];
    }
}
