<?php

namespace App\Modules\Compliance\Infrastructure\Models;

use App\Modules\Compliance\Database\Factories\ComplianceDeadlineFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * CUM-7 · Plazo legal en curso (tabla compliance_deadlines). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ComplianceDeadline extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ComplianceDeadlineFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'compliance_deadlines';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ComplianceDeadlineFactory
    {
        return ComplianceDeadlineFactory::new();
    }
}
