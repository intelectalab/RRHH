<?php

namespace App\Modules\Recruiting\Infrastructure\Models;

use App\Modules\Recruiting\Database\Factories\RecruitmentPipelineFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla recruitment_pipelines (ATS-5). Plantilla de proceso con sus etapas (pipeline_stages).
 *
 * @property string $id
 * @property string $tenant_id
 */
class RecruitmentPipeline extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<RecruitmentPipelineFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'recruitment_pipelines';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): RecruitmentPipelineFactory
    {
        return RecruitmentPipelineFactory::new();
    }
}
