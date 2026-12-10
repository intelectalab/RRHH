<?php

namespace App\Modules\Benefits;

use App\Modules\Benefits\Application\BenefitCharges;
use App\Modules\Benefits\Infrastructure\Subscribers\EnrollmentsOnEmploymentChanges;
use App\Shared\Outbox\OutboxService;
use App\Shared\Payroll\BenefitPayrollCharges;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de beneficios (módulo comercial benefits, M-BNF): catálogo con planes y vigencia (BNF-1), reglas de
 * elegibilidad evaluadas con los datos vigentes de la ficha (BNF-2), inscripción con dependientes y ventanas (BNF-3),
 * Mis beneficios (BNF-4) y cargos de planilla por el puerto BenefitPayrollCharges (BNF-5).
 */
final class BenefitsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BenefitPayrollCharges::class, BenefitCharges::class);
    }

    public function boot(): void
    {
        // RN-BNF-04 · Cese, promoción o traslado: termina lo que deja de corresponder.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(EnrollmentsOnEmploymentChanges::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
