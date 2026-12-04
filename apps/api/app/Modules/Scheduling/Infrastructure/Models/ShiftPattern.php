<?php

namespace App\Modules\Scheduling\Infrastructure\Models;

use App\Modules\Scheduling\Database\Factories\ShiftPatternFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Tabla shift_patterns · TUR-5 · Patrón rotativo: plantilla de un ciclo de días (turno o descanso) que se repite.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $code
 * @property string $name
 * @property int $cycle_length
 * @property array<int, mixed> $pattern
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ShiftPattern extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ShiftPatternFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'shift_patterns';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['status' => 'active'];

    protected $casts = ['cycle_length' => 'integer', 'pattern' => 'array'];

    protected static function newFactory(): ShiftPatternFactory
    {
        return ShiftPatternFactory::new();
    }
}
