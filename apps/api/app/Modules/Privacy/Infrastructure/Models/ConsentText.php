<?php

namespace App\Modules\Privacy\Infrastructure\Models;

use App\Modules\Privacy\Database\Factories\ConsentTextFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PRI-1 · Texto de consentimiento versionado. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ConsentText extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ConsentTextFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'consent_texts';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ConsentTextFactory
    {
        return ConsentTextFactory::new();
    }
}
