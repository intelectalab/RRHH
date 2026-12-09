<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\RatingScaleFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla rating_scales. Escala de calificación (DES-2).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $status
 */
class RatingScale extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<RatingScaleFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'rating_scales';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): RatingScaleFactory
    {
        return RatingScaleFactory::new();
    }
}
