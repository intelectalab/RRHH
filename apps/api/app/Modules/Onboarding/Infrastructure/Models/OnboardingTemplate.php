<?php

namespace App\Modules\Onboarding\Infrastructure\Models;

use App\Modules\Onboarding\Database\Factories\OnboardingTemplateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla onboarding_templates: Plantilla de onboarding (ONB-3).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $name
 * @property string|null $kind
 * @property string|null $legal_entity_id
 * @property string|null $site_id
 * @property string|null $org_unit_id
 * @property string|null $job_profile_id
 * @property bool $is_default
 * @property string|null $status
 * @property string|null $description
 * @property int $version
 * @property string|null $replaces_template_id
 * @property \Illuminate\Support\Carbon|null $published_at
 * @property \Illuminate\Support\Carbon|null $retired_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property int $lock_version
 */
class OnboardingTemplate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OnboardingTemplateFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'onboarding_templates';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['published_at' => 'datetime', 'retired_at' => 'datetime', 'is_default' => 'boolean'];

    protected static function newFactory(): OnboardingTemplateFactory
    {
        return OnboardingTemplateFactory::new();
    }
}
