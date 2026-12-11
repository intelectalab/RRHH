<?php

namespace App\Modules\Unions\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Unions\Infrastructure\Models\Union;
use App\Modules\Unions\Infrastructure\Models\UnionMembership;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SIN-1 · Afiliación sindical con vigencia (tabla union_memberships).
 *
 * @extends Factory<UnionMembership>
 */
class UnionMembershipFactory extends Factory
{
    protected $model = UnionMembership::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'union_id' => fn (array $a): string => (string) Union::factory()->createOne(['legal_entity_id' => DB::table('employments')->where('id', $a['employment_id'])->value('legal_entity_id')])->getKey(),
            'valid_from' => '2025-02-01',
        ];
    }
}
