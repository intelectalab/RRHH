<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\ReviewCycleFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla performance_cycles. Campaña de evaluación (DES-1 · ME-25). Las transiciones van por App\Modules\Performance\Application\ReviewCycles.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $status
 */
class ReviewCycle extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ReviewCycleFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'performance_cycles';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ReviewCycleFactory
    {
        return ReviewCycleFactory::new();
    }
}
