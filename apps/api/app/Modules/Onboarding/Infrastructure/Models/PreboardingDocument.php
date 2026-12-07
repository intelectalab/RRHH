<?php

namespace App\Modules\Onboarding\Infrastructure\Models;

use App\Modules\Onboarding\Database\Factories\PreboardingDocumentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla preboarding_documents: Documento pedido en el pre-ingreso (ONB-1, ONB-2).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $preboarding_submission_id
 * @property string|null $document_code
 * @property string|null $title
 * @property string|null $stored_file_id
 * @property string|null $status
 * @property string|null $observation
 * @property string|null $reviewed_by_user_id
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 * @property \Illuminate\Support\Carbon|null $uploaded_at
 * @property string|null $document_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int $lock_version
 */
class PreboardingDocument extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PreboardingDocumentFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'preboarding_documents';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['reviewed_at' => 'datetime', 'uploaded_at' => 'datetime'];

    protected static function newFactory(): PreboardingDocumentFactory
    {
        return PreboardingDocumentFactory::new();
    }
}
