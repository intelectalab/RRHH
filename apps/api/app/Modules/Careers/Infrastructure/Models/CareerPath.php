<?php

namespace App\Modules\Careers\Infrastructure\Models;

use App\Modules\Careers\Database\Factories\CareerPathFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CAR-2 · Ruta de carrera (tabla career_paths).
 * El acceso de los casos de uso va por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class CareerPath extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CareerPathFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'career_paths';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): CareerPathFactory
    {
        return CareerPathFactory::new();
    }
}
