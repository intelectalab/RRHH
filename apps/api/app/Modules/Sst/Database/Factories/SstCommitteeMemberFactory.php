<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstCommittee;
use App\Modules\Sst\Infrastructure\Models\SstCommitteeMember;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SST-7 · Miembro del comité de SST (tabla sst_committee_members).
 *
 * @extends Factory<SstCommitteeMember>
 */
class SstCommitteeMemberFactory extends Factory
{
    protected $model = SstCommitteeMember::class;

    public function definition(): array
    {
        return ['sst_committee_id' => fn (): string => (string) SstCommittee::factory()->createOne()->getKey(), 'employment_id' => fn (): string => SstFactories::employment(), 'represents' => 'workers', 'role' => 'member'];
    }
}
