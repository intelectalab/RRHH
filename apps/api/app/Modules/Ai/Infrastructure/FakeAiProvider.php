<?php

namespace App\Modules\Ai\Infrastructure;

use App\Modules\Ai\Domain\AiCompletion;
use App\Modules\Ai\Domain\AiPrompt;
use App\Modules\Ai\Domain\AiToolCall;
use App\Modules\Ai\Domain\Ports\AiProvider;

/**
 * IAR-1 · Proveedor de IA falso y determinista, para desarrollo, pruebas y la evaluación de calidad en CI
 * (IAR-11). Arma la respuesta con el primer párrafo de las fuentes recibidas, en el orden en que llegan, y cita
 * exactamente esas fuentes: la misma entrada da siempre la misma salida. Los tokens se estiman por palabras.
 * IAR-4 · El borrador es una plantilla por tipo con las indicaciones y el contexto recibidos (la variante cambia
 * la redacción al regenerar). IAR-6 · Elige la herramienta por palabras clave y el periodo por términos de tiempo.
 */
final class FakeAiProvider implements AiProvider
{
    private const MAX_SOURCES = 3;

    /** @var (callable(AiPrompt): AiCompletion)|null */
    private $override = null;

    /**
     * Solo pruebas: sustituye la respuesta (por ejemplo, para simular una cita fuera de las fuentes).
     *
     * @param  (callable(AiPrompt): AiCompletion)|null  $fn
     */
    public function respondWith(?callable $fn): void
    {
        $this->override = $fn;
    }

    public function name(): string
    {
        return 'fake_ai';
    }

    public function isFake(): bool
    {
        return true;
    }

    public function answer(AiPrompt $prompt): AiCompletion
    {
        if ($this->override !== null) {
            return ($this->override)($prompt);
        }
        $sources = array_slice($prompt->sources, 0, self::MAX_SOURCES);
        $parts = [];
        foreach ($sources as $s) {
            $blocks = preg_split('/\n\s*\n/', trim($s['body'])) ?: [''];
            $parts[] = $s['title'].': '.mb_substr(trim($blocks[0]), 0, 400);
        }
        $text = implode("\n\n", $parts);
        $in = $this->words($prompt->question);
        foreach ($prompt->sources as $s) {
            $in += $this->words($s['title'].' '.$s['body']);
        }

        return new AiCompletion(
            text: $text,
            explanation: (string) trans('ai.help.explanation', ['count' => count($sources)], $prompt->locale),
            citations: array_map(fn (array $s): string => $s['id'], $sources),
            inputTokens: $in,
            outputTokens: $this->words($text),
            model: 'fake-deterministic-1',
        );
    }

    public function draft(AiPrompt $prompt): AiCompletion
    {
        if ($this->override !== null) {
            return ($this->override)($prompt);
        }
        $context = array_map(fn (array $s): string => $s['title'].': '.mb_substr(trim($s['body']), 0, 300), $prompt->sources);
        $text = (string) trans('ai.drafts.fake.'.$prompt->useCase, [
            'instructions' => trim($prompt->question),
            'context' => $context === [] ? '—' : implode('; ', $context),
        ], $prompt->locale);
        if ($prompt->variant > 0) {
            $text = (string) trans('ai.drafts.fake.variant', ['n' => $prompt->variant + 1], $prompt->locale)."\n\n".$text;
        }

        return new AiCompletion(
            text: $text,
            explanation: (string) trans('ai.drafts.explanation', ['count' => count($prompt->sources)], $prompt->locale),
            citations: array_map(fn (array $s): string => $s['id'], $prompt->sources),
            inputTokens: $this->words($prompt->question) + array_sum(array_map(fn (array $s): int => $this->words($s['body']), $prompt->sources)),
            outputTokens: $this->words($text),
            model: 'fake-deterministic-1',
        );
    }

    public function selectTool(string $question, array $tools, string $locale): ?AiToolCall
    {
        $q = $this->fold($question);
        $best = null;
        $bestScore = 0;
        foreach ($tools as $tool) {
            $score = 0;
            foreach ($tool['keywords'] as $k) {
                if ($k !== '' && str_contains($q, $this->fold($k))) {
                    $score += mb_strlen($k);
                }
            }
            if ($score > $bestScore) {
                [$best, $bestScore] = [$tool['name'], $score];
            }
        }
        if ($best === null) {
            return null;
        }
        $period = match (true) {
            (bool) preg_match('/\b(mes|month|mês)\b/u', $q) => 'month',
            (bool) preg_match('/\b(ano|año|year)\b/u', $q) => 'year',
            default => 'quarter',
        };

        return new AiToolCall($best, ['period' => $period]);
    }

    private function fold(string $text): string
    {
        return strtr(mb_strtolower($text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'ã' => 'a', 'õ' => 'o', 'ç' => 'c', 'â' => 'a', 'ê' => 'e', 'ô' => 'o']);
    }

    private function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }
}
