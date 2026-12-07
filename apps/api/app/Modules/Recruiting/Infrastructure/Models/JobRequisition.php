<?php

namespace App\Modules\Recruiting\Infrastructure\Models;

use App\Modules\Recruiting\Database\Factories\JobRequisitionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla job_requisitions (ATS-1 · ME-05). Las transiciones van por App\Modules\Recruiting\Application\JobRequisitions.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $code
 * @property string $title
 * @property string $status
 */
class JobRequisition extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<JobRequisitionFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'job_requisitions';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): JobRequisitionFactory
    {
        return JobRequisitionFactory::new();
    }
}
