<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\FeedbackRequestFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tabla feedback_requests: solicitud de feedback (FBK-3).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $requester_user_id
 * @property string $about_employment_id
 * @property string $asked_user_id
 * @property string|null $question
 * @property Carbon|null $due_on
 * @property string $status
 * @property string|null $competency_id
 * @property string|null $goal_id
 * @property Carbon|null $answered_at
 * @property Carbon|null $declined_at
 * @property string|null $decline_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $lock_version
 */
class FeedbackRequest extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<FeedbackRequestFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'feedback_requests';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['due_on' => 'date', 'answered_at' => 'datetime', 'declined_at' => 'datetime'];

    protected static function newFactory(): FeedbackRequestFactory
    {
        return FeedbackRequestFactory::new();
    }
}
