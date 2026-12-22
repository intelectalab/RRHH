<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstCommittee;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * SST-7 · Comité o supervisor de SST (tabla sst_committees).
 *
 * @extends Factory<SstCommittee>
 */
class SstCommitteeFactory extends Factory
{
    protected $model = SstCommittee::class;

    public function definition(): array
    {
        return ['legal_entity_id' => fn (): string => SstFactories::legalEntity(), 'kind' => 'committee', 'term_start' => LocalDate::string(), 'status' => 'active'];
    }
}
