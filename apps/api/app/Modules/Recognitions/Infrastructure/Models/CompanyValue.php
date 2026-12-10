<?php

namespace App\Modules\Recognitions\Infrastructure\Models;

use App\Modules\Recognitions\Database\Factories\CompanyValueFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * REC-1 · Valor de la empresa (tabla company_values), para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class CompanyValue extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CompanyValueFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'company_values';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): CompanyValueFactory
    {
        return CompanyValueFactory::new();
    }
}
