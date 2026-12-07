<?php

namespace App\Modules\Offboarding\Infrastructure\Models;

use App\Modules\Offboarding\Database\Factories\OffboardingProcessFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Proceso de salida (ME-09): fila de onboarding_processes de tipo offboarding, ligada al cese (terminations).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $onboarding_template_id
 * @property string $kind
 * @property string|null $employment_id
 * @property string|null $person_id
 * @property mixed $reference_date
 * @property string $status
 * @property int $progress_pct
 * @property mixed $completed_at
 * @property string|null $termination_id
 * @property string|null $successor_employment_id
 * @property string|null $letter_document_id
 * @property string|null $charge_letter_document_id
 * @property string|null $disciplinary_case_id
 * @property string|null $dismissal_justification
 * @property mixed $access_revoked_at
 * @property mixed $exit_survey_sent_at
 * @property string|null $cancelled_reason
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class OffboardingProcess extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OffboardingProcessFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'onboarding_processes';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $attributes = ['kind' => 'offboarding'];

    protected static function booted(): void
    {
        static::addGlobalScope('offboarding', fn (Builder $q) => $q->where('onboarding_processes.kind', 'offboarding'));
    }

    protected static function newFactory(): OffboardingProcessFactory
    {
        return OffboardingProcessFactory::new();
    }
}
