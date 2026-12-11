<?php

namespace App\Modules\Expenses\Database\Factories;

use App\Modules\Expenses\Infrastructure\Models\ExpenseCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tabla expense_categories.
 *
 * @extends Factory<ExpenseCategory>
 */
class ExpenseCategoryFactory extends Factory
{
    protected $model = ExpenseCategory::class;

    public function definition(): array
    {
        return ['code' => 'GAS-'.Str::upper(Str::random(6)), 'name' => 'Movilidad '.Str::random(4), 'requires_receipt' => true];
    }
}
