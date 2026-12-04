<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\AccountingExportFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PRV-3 · Exportación de un asiento (archivo o API).
 */
class AccountingExport extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AccountingExportFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'accounting_exports';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AccountingExportFactory
    {
        return AccountingExportFactory::new();
    }
}
