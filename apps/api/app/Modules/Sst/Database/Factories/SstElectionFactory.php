<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstElection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SST-10 · Proceso electoral del comité de SST (tabla sst_committee_elections).
 *
 * @extends Factory<SstElection>
 */
class SstElectionFactory extends Factory
{
    protected $model = SstElection::class;

    public function definition(): array
    {
        return ['legal_entity_id' => fn (): string => SstFactories::legalEntity(), 'body_kind' => 'committee', 'headcount_at_start' => 30, 'total_members' => 4, 'worker_seats' => 2, 'status' => 'planned'];
    }
}
