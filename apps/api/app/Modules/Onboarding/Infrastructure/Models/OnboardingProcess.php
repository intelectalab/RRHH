<?php

namespace App\Modules\Onboarding\Infrastructure\Models;

use App\Modules\Onboarding\Database\Factories\OnboardingProcessFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla onboarding_processes: Proceso de pre-ingreso u onboarding (ME-08, ONB-1 y ONB-4).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $onboarding_template_id
 * @property string|null $kind
 * @property string|null $employment_id
 * @property string|null $application_id
 * @property string|null $person_id
 * @property string|null $buddy_employment_id
 * @property \Illuminate\Support\Carbon|null $reference_date
 * @property string|null $status
 * @property int $progress_pct
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property string|null $termination_id
 * @property string|null $legal_entity_id
 * @property array<string, mixed>|null $hire_proposal
 * @property string|null $status_reason
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $paused_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int $lock_version
 */
class OnboardingProcess extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OnboardingProcessFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'onboarding_processes';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['hire_proposal' => 'array', 'reference_date' => 'date', 'completed_at' => 'datetime', 'started_at' => 'datetime', 'paused_at' => 'datetime', 'cancelled_at' => 'datetime'];

    protected static function newFactory(): OnboardingProcessFactory
    {
        return OnboardingProcessFactory::new();
    }
}
