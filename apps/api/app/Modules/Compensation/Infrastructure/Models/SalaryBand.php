<?php

namespace App\Modules\Compensation\Infrastructure\Models;

use App\Modules\Compensation\Database\Factories\SalaryBandFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Banda salarial (COM-2): cada fila es una versión con vigencia; band_key agrupa las versiones.
 */
class SalaryBand extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SalaryBandFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'salary_bands';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SalaryBandFactory
    {
        return SalaryBandFactory::new();
    }
}
