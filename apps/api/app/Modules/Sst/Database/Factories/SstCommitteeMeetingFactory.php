<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstCommittee;
use App\Modules\Sst\Infrastructure\Models\SstCommitteeMeeting;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * SST-11 · Sesión del comité de SST (tabla sst_committee_meetings).
 *
 * @extends Factory<SstCommitteeMeeting>
 */
class SstCommitteeMeetingFactory extends Factory
{
    protected $model = SstCommitteeMeeting::class;

    public function definition(): array
    {
        return ['sst_committee_id' => fn (): string => (string) SstCommittee::factory()->createOne()->getKey(), 'held_on' => LocalDate::string(), 'kind' => 'ordinary', 'status' => 'scheduled'];
    }
}
