<?php

namespace App\Modules\Recognitions\Infrastructure\Models;

use App\Modules\Recognitions\Database\Factories\RecognitionBadgeFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * REC-1 · Insignia asociada a un valor (tabla recognition_badges), para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class RecognitionBadge extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<RecognitionBadgeFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'recognition_badges';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): RecognitionBadgeFactory
    {
        return RecognitionBadgeFactory::new();
    }
}
