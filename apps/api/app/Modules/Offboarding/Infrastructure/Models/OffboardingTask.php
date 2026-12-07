<?php

namespace App\Modules\Offboarding\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tarea de un proceso de salida (onboarding_tasks), con responsable por usuario o por rol.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $onboarding_process_id
 * @property string|null $onboarding_template_task_id
 * @property string $title
 * @property string $task_kind
 * @property string|null $assignee_user_id
 * @property string|null $assignee_role_id
 * @property mixed $due_on
 * @property string $status
 * @property mixed $completed_at
 * @property string|null $completed_by_user_id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property bool $is_required
 * @property int $sort_order
 * @property string|null $notes
 * @property int $lock_version
 */
class OffboardingTask extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'onboarding_tasks';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['is_required' => 'boolean'];
}
