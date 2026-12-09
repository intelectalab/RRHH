<?php

namespace App\Modules\Onboarding;

use App\Modules\Onboarding\Infrastructure\Inbox\OnboardingTaskInboxSource;
use App\Modules\Onboarding\Infrastructure\Labor\FutureHiresAdapter;
use App\Modules\Onboarding\Infrastructure\Subscribers\SendPreboardingMessages;
use App\Modules\Onboarding\Infrastructure\Subscribers\SyncOnboardingWithEmployment;
use App\Shared\Inbox\InboxRegistry;
use App\Shared\Labor\FutureHires;
use App\Shared\Outbox\OutboxService;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo ONB · Pre-ingreso y onboarding (kit/docs/modulos/M-ONB.md). Módulo comercial onboarding.
 * ONB-1 portal de pre-ingreso; ONB-2 validación y alta; ONB-3 plantillas versionadas; ONB-4 ejecución del proceso
 * con tareas en la bandeja de cada responsable. El alta y la ficha se piden a Core HR por App\Shared\Labor\NewHires.
 */
final class OnboardingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ENT-6 · Reclutamiento abre el pre-ingreso del candidato contratado por este puerto.
        $this->app->bind(FutureHires::class, FutureHiresAdapter::class);
    }

    public function boot(): void
    {
        $outbox = $this->app->make(OutboxService::class);
        $outbox->subscribe($this->app->make(SyncOnboardingWithEmployment::class));
        $outbox->subscribe($this->app->make(SendPreboardingMessages::class));
        $this->app->make(InboxRegistry::class)->register($this->app->make(OnboardingTaskInboxSource::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
