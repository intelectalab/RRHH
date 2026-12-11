<?php

namespace App\Modules\Compliance\Database\Factories;

use App\Modules\Compliance\Infrastructure\Models\ComplianceLedgerEntry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CUM-8 · Asiento del libro inalterable (solo inserción; el disparador calcula seq y huellas) (tabla compliance_ledger_entries).
 *
 * @extends Factory<ComplianceLedgerEntry>
 */
class ComplianceLedgerEntryFactory extends Factory
{
    protected $model = ComplianceLedgerEntry::class;

    public function definition(): array
    {
        return [
            'chain_key' => 'obligation:'.Str::uuid(),
            'entry_type' => 'obligation.status_changed',
            'subject_type' => 'compliance_obligation',
            'subject_id' => (string) Str::uuid(),
            'payload' => '{"to":"compliant"}',
            'payload_canonical' => '{"to":"compliant"}',
            'actor_kind' => 'system',
            'occurred_at' => now(),
        ];
    }
}
