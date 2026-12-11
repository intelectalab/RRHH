<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\MedicalExamFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SST-5 · Examen médico ocupacional (tabla occupational_exams). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class MedicalExam extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<MedicalExamFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'occupational_exams';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): MedicalExamFactory
    {
        return MedicalExamFactory::new();
    }
}
