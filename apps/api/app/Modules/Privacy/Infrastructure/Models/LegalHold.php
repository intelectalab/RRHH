<?php

namespace App\Modules\Privacy\Infrastructure\Models;

use App\Modules\Privacy\Database\Factories\LegalHoldFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PRI-6 · Retención por litigio. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class LegalHold extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<LegalHoldFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'legal_holds';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): LegalHoldFactory
    {
        return LegalHoldFactory::new();
    }
}
