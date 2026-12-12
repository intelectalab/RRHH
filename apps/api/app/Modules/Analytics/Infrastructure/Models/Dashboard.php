<?php

namespace App\Modules\Analytics\Infrastructure\Models;

use App\Modules\Analytics\Database\Factories\DashboardFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * ANA-5 · Tablero personalizable (tabla dashboards), para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Dashboard extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<DashboardFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'dashboards';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): DashboardFactory
    {
        return DashboardFactory::new();
    }
}
