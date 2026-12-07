<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\ConstructionAssignmentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * NOM-11 · Categoría del trabajador en una obra, con vigencia. Los casos de uso escriben por el servicio del
 * régimen (ConstructionWorks, AgrarianRegime); el modelo sirve a las fábricas de prueba y al aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ConstructionAssignment extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ConstructionAssignmentFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'pe_construction_assignments';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ConstructionAssignmentFactory
    {
        return ConstructionAssignmentFactory::new();
    }
}
