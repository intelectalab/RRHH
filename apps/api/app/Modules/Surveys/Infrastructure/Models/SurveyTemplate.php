<?php

namespace App\Modules\Surveys\Infrastructure\Models;

use App\Modules\Surveys\Database\Factories\SurveyTemplateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla survey_templates. Plantilla de encuesta de la organización (ENC-2)
 *
 * @property string $id
 * @property string $tenant_id
 */
class SurveyTemplate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SurveyTemplateFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'survey_templates';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): SurveyTemplateFactory
    {
        return SurveyTemplateFactory::new();
    }
}
