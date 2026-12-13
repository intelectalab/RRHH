<?php

namespace App\Shared\Integrations\Webhooks;

use App\Shared\Integrations\Fake\FakeWebhookAdapter;
use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\WebhookPort;

/**
 * API-4 · Elige el adaptador de envío de webhooks: el real (HTTP) cuando se configura WEBHOOKS_DRIVER=http o, sin
 * configurar, en producción; en desarrollo, pruebas y demás entornos, el falso que guarda lo enviado.
 */
final class WebhookAdapterFactory
{
    public static function make(?string $driver, bool $production, ?IntegrationCallRecorder $recorder): WebhookPort
    {
        $driver ??= $production ? 'http' : 'fake';

        return $driver === 'http' ? new HttpWebhookAdapter($recorder) : new FakeWebhookAdapter($recorder);
    }
}
