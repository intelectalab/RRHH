<?php

namespace App\Modules\Expenses\Infrastructure\Models;

use App\Modules\Expenses\Database\Factories\ExpensePolicyFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla expense_policies. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ExpensePolicy extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ExpensePolicyFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'expense_policies';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ExpensePolicyFactory
    {
        return ExpensePolicyFactory::new();
    }
}
