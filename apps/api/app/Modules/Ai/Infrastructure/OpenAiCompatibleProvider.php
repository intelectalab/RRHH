<?php

namespace App\Modules\Ai\Infrastructure;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * IAR-1 · OpenAI y cualquier servicio con su misma API de conversación (AI_PROVIDER=openai): por ejemplo un modelo
 * propio o un intermediario, cambiando AI_BASE_URL.
 */
final class OpenAiCompatibleProvider extends HttpAiProvider
{
    public function name(): string
    {
        return 'openai';
    }

    protected function request(string $system, string $user): Response
    {
        // La API de OpenAI cambió el nombre del límite; los servicios compatibles suelen conservar el anterior.
        $limit = str_contains($this->baseUrl, 'api.openai.com') ? 'max_completion_tokens' : 'max_tokens';

        return Http::withToken($this->apiKey)->acceptJson()->connectTimeout(5)->timeout($this->timeout)
            ->post(rtrim($this->baseUrl, '/').'/chat/completions', [
                'model' => $this->model, $limit => $this->maxTokens,
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            ]);
    }

    protected function read(Response $response): array
    {
        $text = $response->json('choices.0.message.content');

        return ['text' => is_string($text) ? $text : '', 'input' => (int) $response->json('usage.prompt_tokens'), 'output' => (int) $response->json('usage.completion_tokens')];
    }
}
