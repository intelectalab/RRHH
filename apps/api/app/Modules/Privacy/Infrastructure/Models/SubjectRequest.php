<?php

namespace App\Modules\Privacy\Infrastructure\Models;

use App\Modules\Privacy\Database\Factories\SubjectRequestFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PRI-2 · Solicitud de derechos sobre datos personales. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SubjectRequest extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SubjectRequestFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'data_subject_requests';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SubjectRequestFactory
    {
        return SubjectRequestFactory::new();
    }
}
