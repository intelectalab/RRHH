<?php

namespace App\Modules\WhiteLabel;

use Illuminate\Support\ServiceProvider;

/**
 * Marca blanca (épica WLB, módulo comercial white_label): marca de la organización aplicada sin desplegar (WLB-1),
 * dominio propio verificado por DNS (WLB-2), correos con la marca y el remitente propio verificado de NOT-3 (WLB-3) y
 * niveles por funcionalidades del plan validados en el servidor (WLB-4).
 */
final class WhiteLabelServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
