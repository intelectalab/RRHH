<?php

namespace App\Modules\Recruiting\Infrastructure\Models;

use App\Modules\Recruiting\Database\Factories\ScorecardFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla interview_scorecards (ENT-3): evaluación de un entrevistador. Se envía por App\Modules\Recruiting\Application\Scorecards.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $interview_id
 * @property string $interviewer_user_id
 */
class Scorecard extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ScorecardFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'interview_scorecards';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): ScorecardFactory
    {
        return ScorecardFactory::new();
    }
}
