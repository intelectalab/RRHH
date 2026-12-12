<?php

namespace App\Modules\Unions\Infrastructure\Models;

use App\Modules\Unions\Database\Factories\CollectiveAgreementFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SIN-4 · Convenio colectivo (tabla collective_agreements). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class CollectiveAgreement extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CollectiveAgreementFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'collective_agreements';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): CollectiveAgreementFactory
    {
        return CollectiveAgreementFactory::new();
    }
}
