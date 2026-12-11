<?php

namespace App\Modules\Unions\Database\Factories;

use App\Modules\Unions\Infrastructure\Models\CollectiveAgreement;
use App\Modules\Unions\Infrastructure\Models\Union;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SIN-4 · Convenio colectivo (tabla collective_agreements).
 *
 * @extends Factory<CollectiveAgreement>
 */
class CollectiveAgreementFactory extends Factory
{
    protected $model = CollectiveAgreement::class;

    public function definition(): array
    {
        return [
            'union_id' => fn (): string => (string) Union::factory()->createOne()->getKey(),
            'legal_entity_id' => fn (array $a): string => (string) DB::table('unions')->where('id', $a['union_id'])->value('legal_entity_id'),
            'title' => 'Convenio '.Str::random(6),
            'valid_from' => '2026-01-01',
            'valid_to' => '2026-12-31',
            'status' => 'negotiating',
        ];
    }
}
