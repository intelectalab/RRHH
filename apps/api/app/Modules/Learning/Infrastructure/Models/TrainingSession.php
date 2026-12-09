<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Modules\Learning\Database\Factories\TrainingSessionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla training_sessions. Sesión presencial, en vivo o externa con asistencia (LMS-8).
 *
 * @property string $id
 * @property string $tenant_id
 */
class TrainingSession extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TrainingSessionFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'training_sessions';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): TrainingSessionFactory
    {
        return TrainingSessionFactory::new();
    }
}
