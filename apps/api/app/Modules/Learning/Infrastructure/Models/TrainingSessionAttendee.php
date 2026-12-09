<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla training_session_attendees. Asistencia a una sesión (LMS-8).
 *
 * @property string $id
 * @property string $tenant_id
 */
class TrainingSessionAttendee extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'training_session_attendees';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];
}
