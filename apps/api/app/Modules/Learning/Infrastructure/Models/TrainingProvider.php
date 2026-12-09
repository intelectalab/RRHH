<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Modules\Learning\Database\Factories\TrainingProviderFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla training_providers. Proveedor de capacitación (LMS-1, LMS-7).
 *
 * @property string $id
 * @property string $tenant_id
 */
class TrainingProvider extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TrainingProviderFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'training_providers';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): TrainingProviderFactory
    {
        return TrainingProviderFactory::new();
    }
}
