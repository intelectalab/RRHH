<?php

namespace App\Modules\Benefits\Infrastructure\Models;

use App\Modules\Benefits\Database\Factories\BenefitFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * BNF-1 · Beneficio del catálogo (tabla benefits). Los casos de uso van por consultas; el modelo existe para las
 * fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Benefit extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<BenefitFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'benefits';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): BenefitFactory
    {
        return BenefitFactory::new();
    }
}
