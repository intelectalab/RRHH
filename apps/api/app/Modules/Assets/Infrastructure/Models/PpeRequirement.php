<?php

namespace App\Modules\Assets\Infrastructure\Models;

use App\Modules\Assets\Database\Factories\PpeRequirementFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla ppe_requirements. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class PpeRequirement extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PpeRequirementFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'ppe_requirements';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): PpeRequirementFactory
    {
        return PpeRequirementFactory::new();
    }
}
