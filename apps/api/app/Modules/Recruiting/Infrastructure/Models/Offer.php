<?php

namespace App\Modules\Recruiting\Infrastructure\Models;

use App\Modules\Recruiting\Database\Factories\OfferFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla job_offers (ENT-4 · ME-07). Las transiciones van por App\Modules\Recruiting\Application\JobOffers.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $application_id
 * @property string $status
 */
class Offer extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OfferFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'job_offers';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $hidden = ['candidate_token_hash', 'base_salary', 'rendered_body', 'acceptance_evidence'];

    protected static function newFactory(): OfferFactory
    {
        return OfferFactory::new();
    }
}
