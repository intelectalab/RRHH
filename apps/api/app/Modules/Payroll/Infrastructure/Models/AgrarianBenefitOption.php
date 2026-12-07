<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\AgrarianBenefitOptionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * NOM-12 · Opción del trabajador agrario sobre gratificación y CTS, con vigencia y documento. Los casos de uso escriben por el servicio del
 * régimen (ConstructionWorks, AgrarianRegime); el modelo sirve a las fábricas de prueba y al aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class AgrarianBenefitOption extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AgrarianBenefitOptionFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'pe_agrarian_benefit_options';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AgrarianBenefitOptionFactory
    {
        return AgrarianBenefitOptionFactory::new();
    }
}
