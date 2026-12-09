<?php

namespace App\Modules\Recruiting\Infrastructure\Models;

use App\Modules\Recruiting\Database\Factories\ScorecardTemplateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla scorecard_templates (ENT-2). Publicar, retirar y versionar van por App\Modules\Recruiting\Application\ScorecardTemplates.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $status
 */
class ScorecardTemplate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ScorecardTemplateFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'scorecard_templates';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): ScorecardTemplateFactory
    {
        return ScorecardTemplateFactory::new();
    }
}
