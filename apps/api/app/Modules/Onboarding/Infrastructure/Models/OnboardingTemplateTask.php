<?php

namespace App\Modules\Onboarding\Infrastructure\Models;

use App\Modules\Onboarding\Database\Factories\OnboardingTemplateTaskFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla onboarding_template_tasks: Tarea de una plantilla (ONB-3).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $onboarding_template_id
 * @property string|null $title
 * @property string|null $description
 * @property string|null $phase_label
 * @property int $offset_days
 * @property string|null $assignee_kind
 * @property string|null $assignee_role_id
 * @property string|null $task_kind
 * @property array<string, mixed>|null $config
 * @property bool $is_required
 * @property int $sort_order
 * @property int $weight
 * @property bool $is_compliance
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class OnboardingTemplateTask extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OnboardingTemplateTaskFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'onboarding_template_tasks';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['config' => 'array', 'is_required' => 'boolean', 'is_compliance' => 'boolean'];

    protected static function newFactory(): OnboardingTemplateTaskFactory
    {
        return OnboardingTemplateTaskFactory::new();
    }
}
