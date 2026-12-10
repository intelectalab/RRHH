<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\OneOnOneItemFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tabla one_on_one_items: tema, nota o compromiso de una reunión 1:1 (FBK-1 · FBK-2).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $one_on_one_meeting_id
 * @property string $kind
 * @property string $author_user_id
 * @property string $content
 * @property bool $is_private
 * @property string|null $owner_employment_id
 * @property Carbon|null $due_on
 * @property string $status
 * @property string|null $carried_from_item_id
 * @property Carbon|null $completed_at
 * @property Carbon|null $overdue_notified_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $lock_version
 */
class OneOnOneItem extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OneOnOneItemFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'one_on_one_items';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['is_private' => 'boolean', 'due_on' => 'date', 'completed_at' => 'datetime', 'overdue_notified_at' => 'datetime'];

    protected static function newFactory(): OneOnOneItemFactory
    {
        return OneOnOneItemFactory::new();
    }
}
