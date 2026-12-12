<?php

namespace App\Modules\Privacy\Infrastructure\Models;

use App\Modules\Privacy\Database\Factories\DataBankFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PRI-3 · Banco de datos personales. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class DataBank extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<DataBankFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'data_banks';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): DataBankFactory
    {
        return DataBankFactory::new();
    }
}
