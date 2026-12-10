<?php

namespace App\Modules\Compensation\Infrastructure\Models;

use App\Modules\Compensation\Database\Factories\CompensationProposalFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Propuesta de incremento de una campaña (COM-4).
 */
class CompensationProposal extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CompensationProposalFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'compensation_review_proposals';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): CompensationProposalFactory
    {
        return CompensationProposalFactory::new();
    }
}
