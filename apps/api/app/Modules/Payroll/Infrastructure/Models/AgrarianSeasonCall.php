<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\AgrarianSeasonCallFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * NOM-12 · Convocatoria de temporada agraria a los extrabajadores con derecho preferencial. Los casos de uso escriben por el servicio del
 * régimen (ConstructionWorks, AgrarianRegime); el modelo sirve a las fábricas de prueba y al aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class AgrarianSeasonCall extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AgrarianSeasonCallFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'pe_agrarian_season_calls';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AgrarianSeasonCallFactory
    {
        return AgrarianSeasonCallFactory::new();
    }
}
