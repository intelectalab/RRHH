<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\CompetencyFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CMP-1 · Competencia del catálogo (tabla competencies).
 *
 * @property string $id
 * @property string $tenant_id
 * @property mixed $code
 * @property mixed $name
 * @property mixed $kind
 * @property mixed $description
 * @property mixed $family
 * @property mixed $scope
 * @property mixed $active_from
 * @property mixed $active_until
 * @property mixed $status
 * @property mixed $archived_at
 * @property mixed $scale_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class Competency extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CompetencyFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'competencies';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): CompetencyFactory
    {
        return CompetencyFactory::new();
    }
}
