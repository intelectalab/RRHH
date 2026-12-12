<?php

namespace App\Modules\Unions\Infrastructure\Models;

use App\Modules\Unions\Database\Factories\UnionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SIN-1 · Sindicato de una empresa (tabla unions). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Union extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<UnionFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'unions';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): UnionFactory
    {
        return UnionFactory::new();
    }
}
