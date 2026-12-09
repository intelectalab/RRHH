<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * OKR-2 · Resultado clave de un objetivo (tabla key_results).
 *
 * @property string $id
 * @property string $tenant_id
 * @property mixed $goal_id
 * @property mixed $title
 * @property mixed $metric_kind
 * @property mixed $start_value
 * @property mixed $target_value
 * @property mixed $current_value
 * @property mixed $unit
 * @property mixed $weight
 * @property mixed $status
 * @property mixed $sort_order
 * @property mixed $progress_pct
 * @property array<int, array{title?: string, done?: bool}>|null $milestones
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class KeyResult extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'key_results';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    /** @var array<string, string> */
    protected $casts = ['milestones' => 'array'];
}
