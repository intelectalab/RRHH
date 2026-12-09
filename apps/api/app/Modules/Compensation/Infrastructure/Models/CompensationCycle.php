<?php

namespace App\Modules\Compensation\Infrastructure\Models;

use App\Modules\Compensation\Database\Factories\CompensationCycleFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Campaña de revisión salarial (COM-4, ME-29).
 */
class CompensationCycle extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CompensationCycleFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'compensation_review_cycles';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): CompensationCycleFactory
    {
        return CompensationCycleFactory::new();
    }
}
