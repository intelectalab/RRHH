<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\FeedbackFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Tabla feedback_entries: feedback continuo (FBK-3), esquema Feedback.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $about_employment_id
 * @property string $author_user_id
 * @property string|null $feedback_request_id
 * @property string $kind
 * @property string $content
 * @property string $visibility
 * @property string|null $competency_id
 * @property string|null $goal_id
 * @property string|null $performance_cycle_id
 * @property bool $is_anonymous
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Feedback extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<FeedbackFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'feedback_entries';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['is_anonymous' => 'boolean'];

    protected static function newFactory(): FeedbackFactory
    {
        return FeedbackFactory::new();
    }
}
