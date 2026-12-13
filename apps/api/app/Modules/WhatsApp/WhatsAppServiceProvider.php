<?php

namespace App\Modules\WhatsApp;

use App\Modules\WhatsApp\Infrastructure\Subscribers\NotifyApproverByWhatsApp;
use App\Modules\WhatsApp\Infrastructure\Subscribers\RevokeWhatsAppOnTermination;
use App\Modules\WhatsApp\Infrastructure\Subscribers\SendWhatsAppReply;
use App\Shared\Outbox\OutboxService;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo WHA · Autoservicio por WhatsApp (kit/docs/modulos/M-WHA.md). Módulo comercial whatsapp.
 *
 * Vinculación del número con documento y código (WHA-1), menú guiado con consultas (WHA-2), boletas y constancias por
 * enlace de un solo uso (WHA-3), solicitud y aprobación de vacaciones (WHA-4) y marcación con ubicación (WHA-5). Los
 * trámites usan los servicios de cada módulo por sus contratos de app/Shared; el proveedor va tras el adaptador de
 * mensajería y las respuestas salen por el outbox.
 */
final class WhatsAppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $outbox = $this->app->make(OutboxService::class);
        $outbox->subscribe($this->app->make(SendWhatsAppReply::class));
        $outbox->subscribe($this->app->make(RevokeWhatsAppOnTermination::class));
        $outbox->subscribe($this->app->make(NotifyApproverByWhatsApp::class));
    }
}
