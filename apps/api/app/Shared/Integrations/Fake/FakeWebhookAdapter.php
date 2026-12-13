<?php

namespace App\Shared\Integrations\Fake;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\WebhookPort;

/**
 * Receptor de webhooks falso para desarrollo y pruebas: guarda cada envío (dirección, cuerpo y cabeceras) y responde
 * el estado que se le programe con respond() (200 por defecto; null simula un receptor caído).
 */
final class FakeWebhookAdapter implements WebhookPort
{
    /** @var list<array{url: string, body: string, headers: array<string, string>}> */
    public array $sent = [];

    /** @var list<int|null> */
    private array $queue = [];

    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    public function post(string $url, string $body, array $headers, int $timeoutSeconds): array
    {
        $this->sent[] = ['url' => $url, 'body' => $body, 'headers' => $headers];
        $status = $this->queue === [] ? 200 : array_shift($this->queue);
        $this->recorder?->record('fake_webhook', 'post', 0.0, $status !== null && $status < 300 ? 'success' : 'failed', null, []);

        return ['status' => $status, 'body' => $status === null ? '' : '{"ok":'.($status < 300 ? 'true' : 'false').'}', 'duration_ms' => 1, 'error' => $status === null ? 'connection_refused' : null];
    }

    /** Programa las respuestas de los próximos envíos (null = sin conexión). */
    public function respond(?int ...$statuses): void
    {
        $this->queue = array_values($statuses);
    }

    public function providerName(): string
    {
        return 'fake';
    }

    public function isFake(): bool
    {
        return true;
    }
}
