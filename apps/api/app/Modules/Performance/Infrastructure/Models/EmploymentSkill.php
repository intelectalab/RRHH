<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\EmploymentSkillFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * CMP-3 · Habilidad declarada o validada de un colaborador (tabla employment_skills).
 *
 * @property string $id
 * @property string $tenant_id
 * @property mixed $employment_id
 * @property mixed $skill_id
 * @property mixed $level
 * @property mixed $declared_level
 * @property mixed $source
 * @property mixed $status
 * @property mixed $validated_by_user_id
 * @property mixed $validated_at
 * @property mixed $expires_on
 * @property mixed $revalidate_on
 * @property mixed $certificate_number
 * @property mixed $issuer
 * @property mixed $evidence_note
 * @property mixed $decision_comment
 * @property mixed $expiry_alerted_on
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class EmploymentSkill extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<EmploymentSkillFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'employment_skills';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): EmploymentSkillFactory
    {
        return EmploymentSkillFactory::new();
    }
}
