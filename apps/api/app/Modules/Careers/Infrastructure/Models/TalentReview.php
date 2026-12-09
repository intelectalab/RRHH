<?php

namespace App\Modules\Careers\Infrastructure\Models;

use App\Modules\Careers\Database\Factories\TalentReviewFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CAR-7 · Sesión de revisión de talento (tabla talent_reviews).
 * El acceso de los casos de uso va por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class TalentReview extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TalentReviewFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'talent_reviews';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): TalentReviewFactory
    {
        return TalentReviewFactory::new();
    }
}
