<?php

namespace App\Modules\Recruiting\Infrastructure\Models;

use App\Modules\Recruiting\Database\Factories\CandidateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla candidates (ATS-6). Ficha única por documento o correo (RN-ATS-05); se gestiona por App\Modules\Recruiting\Application\Candidates.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Candidate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CandidateFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'candidates';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): CandidateFactory
    {
        return CandidateFactory::new();
    }
}
