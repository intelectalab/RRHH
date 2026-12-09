<?php

namespace App\Modules\Onboarding\Infrastructure\Models;

use App\Modules\Onboarding\Database\Factories\ProbationReviewFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tabla probation_reviews: evaluación del periodo de prueba (ONB-6).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property string|null $onboarding_process_id
 * @property string|null $manager_employment_id
 * @property Carbon|null $probation_ends_on
 * @property string|null $review_template_id
 * @property string|null $onboarding_task_id
 * @property string $status
 * @property array<int, array<string, mixed>>|null $answers
 * @property string|null $score
 * @property string|null $recommendation
 * @property string|null $recommendation_comment
 * @property string|null $submitted_by_user_id
 * @property Carbon|null $submitted_at
 * @property string|null $decision
 * @property string|null $decision_reason
 * @property string|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancellation_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $lock_version
 */
class ProbationReview extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ProbationReviewFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'probation_reviews';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['probation_ends_on' => 'date', 'answers' => 'array', 'submitted_at' => 'datetime', 'decided_at' => 'datetime', 'cancelled_at' => 'datetime'];

    protected static function newFactory(): ProbationReviewFactory
    {
        return ProbationReviewFactory::new();
    }
}
