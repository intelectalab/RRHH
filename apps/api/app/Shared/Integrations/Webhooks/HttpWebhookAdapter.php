<?php

namespace App\Shared\Integrations\Webhooks;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\WebhookPort;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * API-4 · Envío real de webhooks por HTTPS (cliente HTTP de Laravel, sin SDK). No sigue redirecciones y corta la
 * respuesta guardada a 2 000 caracteres.
 */
final class HttpWebhookAdapter implements WebhookPort
{
    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    public function post(string $url, string $body, array $headers, int $timeoutSeconds): array
    {
        $start = hrtime(true);
        try {
            $response = Http::withHeaders($headers)->withBody($body, 'application/json')
                ->withOptions(['allow_redirects' => false])->timeout($timeoutSeconds)->connectTimeout(min(5, $timeoutSeconds))
                ->post($url);
            $ms = (int) round((hrtime(true) - $start) / 1e6);
            $this->recorder?->record('http_webhook', 'post', $ms, $response->successful() ? 'success' : 'failed', null, []);

            return ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 2000), 'duration_ms' => $ms, 'error' => null];
        } catch (Throwable $e) {
            $ms = (int) round((hrtime(true) - $start) / 1e6);
            $this->recorder?->record('http_webhook', 'post', $ms, 'failed', null, []);

            return ['status' => null, 'body' => '', 'duration_ms' => $ms, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    public function providerName(): string
    {
        return 'http';
    }

    public function isFake(): bool
    {
        return false;
    }
}
