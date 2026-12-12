<?php

namespace App\Modules\Alerts\Database\Factories;

use App\Modules\Alerts\Infrastructure\Models\Alert;
use App\Modules\Alerts\Infrastructure\Models\AlertRule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Alert>
 */
class AlertFactory extends Factory
{
    protected $model = Alert::class;

    public function definition(): array
    {
        $subject = (string) Str::uuid();

        return [
            'alert_rule_id' => AlertRule::factory(), 'title' => 'Alerta de prueba', 'explanation' => 'Explicación de prueba', 'severity' => 'warning',
            'subject_type' => 'org_unit', 'subject_id' => $subject, 'status' => 'open', 'dedupe_key' => 'test:'.$subject,
            'data' => json_encode(['evaluator' => 'contracts_expiring', 'params' => [], 'records' => [['type' => 'org_unit', 'id' => $subject, 'label' => 'x', 'employment_id' => null]], 'factors' => []]),
        ];
    }
}
