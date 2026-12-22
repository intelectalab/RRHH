<?php

namespace App\Modules\Expenses\Database\Factories;

use App\Modules\Expenses\Infrastructure\Models\ExpensePolicy;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tabla expense_policies.
 *
 * @extends Factory<ExpensePolicy>
 */
class ExpensePolicyFactory extends Factory
{
    protected $model = ExpensePolicy::class;

    public function definition(): array
    {
        return ['name' => 'Política '.Str::random(4), 'currency' => 'PEN', 'valid_from' => LocalDate::string(), 'status' => 'active'];
    }
}
