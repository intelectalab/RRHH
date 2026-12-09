<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\ReviewCycleParticipantFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla performance_cycle_participants. Evaluado dentro de una campaña (DES-1 · DES-6).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $status
 */
class ReviewCycleParticipant extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ReviewCycleParticipantFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'performance_cycle_participants';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ReviewCycleParticipantFactory
    {
        return ReviewCycleParticipantFactory::new();
    }
}
