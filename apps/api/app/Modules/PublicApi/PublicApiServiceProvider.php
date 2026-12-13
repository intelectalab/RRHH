<?php

namespace App\Modules\PublicApi;

use App\Modules\PublicApi\Console\DeliverWebhooks;
use App\Modules\PublicApi\Domain\WebhookEndpointStateMachine;
use App\Modules\PublicApi\Http\Middleware\AnnounceApiVersion;
use App\Modules\PublicApi\Http\Middleware\RecordApiTokenCall;
use App\Modules\PublicApi\Infrastructure\Subscribers\FanOutWebhooks;
use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\WebhookPort;
use App\Shared\Integrations\Webhooks\WebhookAdapterFactory;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo API · API pública con tokens y alcances (API-1), portal de desarrolladores (API-2), límites de uso y
 * versionado (API-3), webhooks firmados que salen del outbox (API-4) y servidor MCP de solo consulta (API-5).
 */
final class PublicApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WebhookEndpointStateMachine::class);
        // Adaptador de envío: el real solo cuando se configura (WEBHOOKS_DRIVER=http, por defecto en producción);
        // en desarrollo y pruebas, el falso que guarda lo enviado.
        $this->app->singleton(WebhookPort::class, fn ($app): WebhookPort => WebhookAdapterFactory::make(
            is_string(config('public_api.webhooks_driver')) ? (string) config('public_api.webhooks_driver') : null,
            $app->isProduction(),
            $app->bound(IntegrationCallRecorder::class) ? $app->make(IntegrationCallRecorder::class) : null,
        ));
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        // Por el kernel (no por el router): el kernel vuelve a sincronizar sus grupos con el router.
        $kernel = $this->app->make(HttpKernelContract::class);
        $kernel->prependMiddlewareToGroup('api', RecordApiTokenCall::class);
        $kernel->appendMiddlewareToGroup('api', AnnounceApiVersion::class);
        $this->app->make(OutboxService::class)->subscribe($this->app->make(FanOutWebhooks::class));

        if ($this->app->runningInConsole()) {
            $this->commands([DeliverWebhooks::class]);
            $this->app->booted(function (): void {
                $this->app->make(Schedule::class)->command('webhooks:deliver')->everyMinute()->withoutOverlapping();
            });
        }
    }
}
