<?php

namespace App\Modules\Expenses\Infrastructure\Models;

use App\Modules\Expenses\Database\Factories\TravelAdvanceFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla expense_advances. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class TravelAdvance extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TravelAdvanceFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'expense_advances';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): TravelAdvanceFactory
    {
        return TravelAdvanceFactory::new();
    }
}
