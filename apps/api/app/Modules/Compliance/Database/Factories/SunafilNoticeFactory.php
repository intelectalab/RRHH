<?php

namespace App\Modules\Compliance\Database\Factories;

use App\Modules\Compliance\Infrastructure\Models\SunafilNotice;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CUM-7 · Notificación de la casilla electrónica (tabla mailbox_notices).
 *
 * @extends Factory<SunafilNotice>
 */
class SunafilNoticeFactory extends Factory
{
    protected $model = SunafilNotice::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => ComplianceObligationFactory::entity(),
            'authority' => 'sunafil',
            'notice_reference' => 'N-'.Str::random(8),
            'received_on' => LocalDate::string(),
            'deposited_at' => now(),
            'effective_on' => LocalDate::string(),
            'due_on' => LocalDate::today()->addDays(7)->toDateString(),
            'status' => 'new',
        ];
    }
}
