<?php

namespace App\Modules\Alerts\Database\Factories;

use App\Modules\Alerts\Infrastructure\Models\AlertRule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AlertRule>
 */
class AlertRuleFactory extends Factory
{
    protected $model = AlertRule::class;

    public function definition(): array
    {
        return [
            'code' => 'custom_'.Str::lower(Str::random(10)), 'name' => 'Regla de prueba', 'condition' => json_encode(['evaluator' => 'contracts_expiring', 'threshold' => [30]]),
            'severity' => 'warning', 'is_system' => false, 'is_active' => true, 'explanation_template' => 'alerts.explanations.contracts_expiring',
            'evaluator' => 'contracts_expiring', 'module_code' => 'core',
        ];
    }
}
