<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\ProvisionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PRV-1 · Provisión por relación y tipo (esquema Provision del contrato).
 */
class Provision extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ProvisionFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'provision_lines';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ProvisionFactory
    {
        return ProvisionFactory::new();
    }
}
