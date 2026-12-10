<?php

namespace App\Modules\Onboarding\Infrastructure\Models;

use App\Modules\Onboarding\Database\Factories\OnboardingTaskFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tabla onboarding_tasks: Tarea de un proceso de onboarding (ONB-4).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $onboarding_process_id
 * @property string|null $onboarding_template_task_id
 * @property string|null $title
 * @property string|null $task_kind
 * @property string|null $assignee_user_id
 * @property Carbon|null $due_on
 * @property string|null $status
 * @property Carbon|null $completed_at
 * @property string|null $completed_by_user_id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property bool $is_required
 * @property int $sort_order
 * @property string|null $assignee_kind
 * @property string|null $description
 * @property int $weight
 * @property bool $is_compliance
 * @property int $offset_days
 * @property string|null $skip_reason
 * @property string|null $completion_note
 * @property Carbon|null $reminded_at
 * @property Carbon|null $escalated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $lock_version
 */
class OnboardingTask extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OnboardingTaskFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'onboarding_tasks';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['due_on' => 'date', 'completed_at' => 'datetime', 'is_required' => 'boolean', 'is_compliance' => 'boolean',
        'reminded_at' => 'datetime', 'escalated_at' => 'datetime'];

    protected static function newFactory(): OnboardingTaskFactory
    {
        return OnboardingTaskFactory::new();
    }
}
