<?php

namespace App\Modules\Recognitions;

use App\Modules\Recognitions\Infrastructure\Exports\RecognitionReportExportSource;
use App\Shared\Exports\ExportRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de reconocimientos (épica REC, módulo comercial engagement): valores e insignias (REC-1), reconocer a un
 * compañero (REC-2), muro con reacciones, comentarios y moderación (REC-3) y reporte exportable (REC-4).
 */
final class RecognitionsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(ExportRegistry::class)->register($this->app->make(RecognitionReportExportSource::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
