<?php

namespace App\Modules\Unions\Infrastructure\Models;

use App\Modules\Unions\Database\Factories\UnionMembershipFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SIN-1 · Afiliación sindical con vigencia (tabla union_memberships). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class UnionMembership extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<UnionMembershipFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'union_memberships';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): UnionMembershipFactory
    {
        return UnionMembershipFactory::new();
    }
}
