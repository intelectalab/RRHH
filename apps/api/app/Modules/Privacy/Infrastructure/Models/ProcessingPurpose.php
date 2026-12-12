<?php

namespace App\Modules\Privacy\Infrastructure\Models;

use App\Modules\Privacy\Database\Factories\ProcessingPurposeFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PRI-1 · PRI-3 · Finalidad de tratamiento. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ProcessingPurpose extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ProcessingPurposeFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'processing_purposes';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ProcessingPurposeFactory
    {
        return ProcessingPurposeFactory::new();
    }
}
