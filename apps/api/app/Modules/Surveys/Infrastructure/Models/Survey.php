<?php

namespace App\Modules\Surveys\Infrastructure\Models;

use App\Modules\Surveys\Database\Factories\SurveyFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla surveys. Encuesta (ENC-1, ME-30)
 *
 * @property string $id
 * @property string $tenant_id
 */
class Survey extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SurveyFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'surveys';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): SurveyFactory
    {
        return SurveyFactory::new();
    }
}
