<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Modules\Learning\Database\Factories\EnrollmentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla enrollments. Inscripción de un colaborador en un curso (ME-28).
 *
 * @property string $id
 * @property string $tenant_id
 */
class Enrollment extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<EnrollmentFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'enrollments';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): EnrollmentFactory
    {
        return EnrollmentFactory::new();
    }
}
