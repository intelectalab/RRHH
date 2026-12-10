<?php

namespace App\Modules\Recognitions\Infrastructure\Models;

use App\Modules\Recognitions\Database\Factories\RecognitionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * REC-2 · Reconocimiento a un compañero (tabla recognitions), para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Recognition extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<RecognitionFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'recognitions';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): RecognitionFactory
    {
        return RecognitionFactory::new();
    }
}
