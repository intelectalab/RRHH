<?php

namespace App\Modules\Recruiting\Infrastructure\Models;

use App\Modules\Recruiting\Database\Factories\ApplicationFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla applications (ATS-4 · ATS-5 · ME-06). Las transiciones van por App\Modules\Recruiting\Application\Applications.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Application extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ApplicationFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'applications';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): ApplicationFactory
    {
        return ApplicationFactory::new();
    }
}
