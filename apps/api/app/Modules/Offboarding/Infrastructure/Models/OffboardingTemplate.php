<?php

namespace App\Modules\Offboarding\Infrastructure\Models;

use App\Modules\Offboarding\Database\Factories\OffboardingTemplateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Plantilla de salida (onboarding_templates de tipo offboarding) por motivo, empresa, sede, unidad y puesto.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $kind
 * @property string|null $legal_entity_id
 * @property string|null $site_id
 * @property string|null $org_unit_id
 * @property string|null $job_profile_id
 * @property string|null $termination_category
 * @property bool $is_default
 * @property string $status
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class OffboardingTemplate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OffboardingTemplateFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'onboarding_templates';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $attributes = ['kind' => 'offboarding'];

    protected $casts = ['is_default' => 'boolean'];

    protected static function booted(): void
    {
        static::addGlobalScope('offboarding', fn (Builder $q) => $q->where('onboarding_templates.kind', 'offboarding'));
    }

    protected static function newFactory(): OffboardingTemplateFactory
    {
        return OffboardingTemplateFactory::new();
    }
}
