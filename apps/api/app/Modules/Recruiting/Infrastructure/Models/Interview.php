<?php

namespace App\Modules\Recruiting\Infrastructure\Models;

use App\Modules\Recruiting\Database\Factories\InterviewFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla interviews (ENT-1). Las transiciones van por App\Modules\Recruiting\Application\Interviews.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $application_id
 * @property string $status
 */
class Interview extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<InterviewFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'interviews';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $hidden = ['candidate_token_hash'];

    protected static function newFactory(): InterviewFactory
    {
        return InterviewFactory::new();
    }
}
