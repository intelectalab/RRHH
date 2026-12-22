<?php

namespace App\Modules\Ai\Infrastructure;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** IAR-1 · Claude, de Anthropic (AI_PROVIDER=anthropic), por la API de mensajes. */
final class AnthropicAiProvider extends HttpAiProvider
{
    public function name(): string
    {
        return 'anthropic';
    }

    protected function request(string $system, string $user): Response
    {
        return Http::withHeaders(['x-api-key' => $this->apiKey, 'anthropic-version' => '2023-06-01'])->acceptJson()->connectTimeout(5)->timeout($this->timeout)
            ->post(rtrim($this->baseUrl, '/').'/v1/messages', [
                'model' => $this->model, 'max_tokens' => $this->maxTokens, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $user]],
            ]);
    }

    protected function read(Response $response): array
    {
        $text = '';
        foreach ((array) $response->json('content') as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return ['text' => $text, 'input' => (int) $response->json('usage.input_tokens'), 'output' => (int) $response->json('usage.output_tokens')];
    }
}
