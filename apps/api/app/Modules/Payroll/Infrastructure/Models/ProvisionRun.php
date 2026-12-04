<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\ProvisionRunFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PRV-1 · Provisión mensual de una empresa.
 */
class ProvisionRun extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ProvisionRunFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'provision_runs';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ProvisionRunFactory
    {
        return ProvisionRunFactory::new();
    }
}
