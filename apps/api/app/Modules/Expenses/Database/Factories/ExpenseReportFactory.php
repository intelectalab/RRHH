<?php

namespace App\Modules\Expenses\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Expenses\Infrastructure\Models\ExpenseReport;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tabla expense_reports.
 *
 * @extends Factory<ExpenseReport>
 */
class ExpenseReportFactory extends Factory
{
    protected $model = ExpenseReport::class;

    public function definition(): array
    {
        return ['employment_id' => fn (): string => AbsenceRequestFactory::employment(), 'number' => 'GR-'.Str::upper(Str::random(8)), 'title' => 'Informe '.Str::random(4), 'currency' => 'PEN', 'status' => 'draft'];
    }
}
