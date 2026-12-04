<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\AccountingEntryFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PRV-2 · Asiento contable (esquema AccountingEntry del contrato).
 */
class AccountingEntry extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AccountingEntryFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'journal_entries';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AccountingEntryFactory
    {
        return AccountingEntryFactory::new();
    }
}
