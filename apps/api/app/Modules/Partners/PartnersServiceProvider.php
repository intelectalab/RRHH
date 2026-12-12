<?php

namespace App\Modules\Partners;

use App\Modules\Partners\Application\ClientPortal;
use App\Shared\Partners\ClientApprovalGate;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo EST · Modo estudio contable (módulo comercial partner): consola del estudio con su cartera de
 * organizaciones cliente, delegación revocable con rol y alcance, procesos de planilla en lote, tablero de
 * obligaciones y portal de aprobación de la empresa cliente. Cada cliente se opera dentro de su propia organización.
 */
final class PartnersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // EST-5 · La planilla consulta si el cierre espera la aprobación de la empresa cliente.
        $this->app->bind(ClientApprovalGate::class, ClientPortal::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
