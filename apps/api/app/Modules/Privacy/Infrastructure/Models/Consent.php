<?php

namespace App\Modules\Privacy\Infrastructure\Models;

use App\Modules\Privacy\Database\Factories\ConsentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PRI-1 · Consentimiento dado por una persona o un candidato. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Consent extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ConsentFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'consents';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ConsentFactory
    {
        return ConsentFactory::new();
    }
}
