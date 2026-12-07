<?php

namespace App\Modules\Onboarding\Infrastructure\Models;

use App\Modules\Onboarding\Database\Factories\PreboardingSubmissionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla preboarding_submissions: Expediente de pre-ingreso del futuro colaborador (ONB-1); datos cifrados hasta la validación.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $onboarding_process_id
 * @property string|null $access_token_hash
 * @property string|null $personal_data_enc
 * @property string|null $bank_data_enc
 * @property string|null $emergency_contact_enc
 * @property string|null $status
 * @property \Illuminate\Support\Carbon|null $submitted_at
 * @property string|null $validated_by_user_id
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property string|null $document_hash
 * @property string|null $code_hash
 * @property \Illuminate\Support\Carbon|null $code_expires_at
 * @property int $code_attempts
 * @property string|null $session_token_hash
 * @property \Illuminate\Support\Carbon|null $session_expires_at
 * @property array<string, mixed>|null $review
 * @property \Illuminate\Support\Carbon|null $validated_at
 * @property \Illuminate\Support\Carbon|null $invited_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int $lock_version
 */
class PreboardingSubmission extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PreboardingSubmissionFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'preboarding_submissions';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['review' => 'array', 'submitted_at' => 'datetime', 'expires_at' => 'datetime', 'code_expires_at' => 'datetime', 'session_expires_at' => 'datetime', 'validated_at' => 'datetime', 'invited_at' => 'datetime'];

    protected static function newFactory(): PreboardingSubmissionFactory
    {
        return PreboardingSubmissionFactory::new();
    }
}
