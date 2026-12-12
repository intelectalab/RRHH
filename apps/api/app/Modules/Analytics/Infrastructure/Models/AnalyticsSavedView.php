<?php

namespace App\Modules\Analytics\Infrastructure\Models;

use App\Modules\Analytics\Database\Factories\AnalyticsSavedViewFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * ANA-4 · Vista de filtros guardada (tabla analytics_saved_views), para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class AnalyticsSavedView extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AnalyticsSavedViewFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'analytics_saved_views';

    protected $guarded = ['id', 'tenant_id'];

    /** @var array<string, string> */
    protected $casts = ['filters' => 'array'];

    protected static function newFactory(): AnalyticsSavedViewFactory
    {
        return AnalyticsSavedViewFactory::new();
    }
}
