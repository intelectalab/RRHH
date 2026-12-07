<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\ConstructionWorkFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * NOM-11 · Obra de construcción civil con su costo en UIT y si aplica el régimen. Los casos de uso escriben por el servicio del
 * régimen (ConstructionWorks, AgrarianRegime); el modelo sirve a las fábricas de prueba y al aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ConstructionWork extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ConstructionWorkFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'pe_construction_works';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ConstructionWorkFactory
    {
        return ConstructionWorkFactory::new();
    }
}
