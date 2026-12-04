<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\AccountingExportTemplateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PRV-3 · Formato de exportación contable.
 */
class AccountingExportTemplate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AccountingExportTemplateFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'accounting_export_templates';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AccountingExportTemplateFactory
    {
        return AccountingExportTemplateFactory::new();
    }
}
