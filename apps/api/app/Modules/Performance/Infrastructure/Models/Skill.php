<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\SkillFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CMP-3 · Habilidad técnica o certificación del catálogo (tabla skills).
 *
 * @property string $id
 * @property string $tenant_id
 * @property mixed $code
 * @property mixed $name
 * @property mixed $category
 * @property mixed $description
 * @property mixed $kind
 * @property mixed $max_level
 * @property mixed $validity_months
 * @property mixed $status
 * @property mixed $archived_at
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class Skill extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SkillFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'skills';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SkillFactory
    {
        return SkillFactory::new();
    }
}
