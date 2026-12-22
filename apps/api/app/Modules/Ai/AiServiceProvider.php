<?php

namespace App\Modules\Ai;

use App\Modules\Ai\Application\ChannelAssistantService;
use App\Modules\Ai\Console\PurgeAiInteractions;
use App\Modules\Ai\Domain\Ports\AiProvider;
use App\Modules\Ai\Infrastructure\AnthropicAiProvider;
use App\Modules\Ai\Infrastructure\FakeAiProvider;
use App\Modules\Ai\Infrastructure\OpenAiCompatibleProvider;
use App\Modules\Ai\Infrastructure\PublicContentAnswererAdapter;
use App\Shared\Ai\PublicContentAnswerer;
use App\Shared\Help\ChannelAssistant;
use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo IAR · Asistente de IA (MVP: asistente de ayuda documental). El proveedor se elige con AI_PROVIDER
 * (anthropic u openai, este último para cualquier servicio compatible). Sin él responde el adaptador de prueba, que en
 * producción deja la IA como no disponible (AiAccess).
 */
final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FakeAiProvider::class);
        $this->app->singleton(AiProvider::class, function (Application $app): AiProvider {
            $c = (array) config('integrations.ai');
            $class = ['anthropic' => AnthropicAiProvider::class, 'openai' => OpenAiCompatibleProvider::class][(string) ($c['provider'] ?? '')] ?? null;
            if ($class === null || ($c['key'] ?? '') === '' || ($c['model'] ?? '') === '') {
                return $app->make(FakeAiProvider::class);
            }
            $url = (string) ($c['url'] ?? '');

            return new $class(
                $app->make(IntegrationCallRecorder::class), (string) $c['model'], (string) $c['key'],
                $url !== '' ? $url : ($class === AnthropicAiProvider::class ? 'https://api.anthropic.com' : 'https://api.openai.com/v1'),
                max(5, (int) $c['timeout']), max(256, (int) $c['max_tokens']),
            );
        });
        $this->app->bind(ChannelAssistant::class, ChannelAssistantService::class);
        // WEB-10 · Respuestas con contenido público para el chatbot del sitio.
        $this->app->bind(PublicContentAnswerer::class, PublicContentAnswererAdapter::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->loadRoutesFrom(__DIR__.'/Http/mcp_routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([PurgeAiInteractions::class]);
            $this->app->booted(function (): void {
                $this->app->make(Schedule::class)->command('ai:purge-interactions')->dailyAt('03:20')->withoutOverlapping();
            });
        }
    }
}
