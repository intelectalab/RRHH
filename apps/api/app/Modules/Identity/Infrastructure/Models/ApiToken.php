<?php

namespace App\Modules\Identity\Infrastructure\Models;

use App\Modules\Identity\Database\Factories\ApiTokenFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * API-1 · Token de API con alcances; solo guarda la huella del secreto. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ApiToken extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ApiTokenFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'api_tokens';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ApiTokenFactory
    {
        return ApiTokenFactory::new();
    }
}
