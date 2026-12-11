<?php

namespace App\Modules\Compliance\Infrastructure\Models;

use App\Modules\Compliance\Database\Factories\ComplianceObligationFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CUM-1 · CUM-2 · Obligación evaluada de una empresa (tabla compliance_obligations). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ComplianceObligation extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ComplianceObligationFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'compliance_obligations';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ComplianceObligationFactory
    {
        return ComplianceObligationFactory::new();
    }
}
