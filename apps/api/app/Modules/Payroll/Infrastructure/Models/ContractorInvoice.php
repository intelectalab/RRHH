<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\ContractorInvoiceFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * LOC-2 · Recibo por honorarios. Las transiciones van por App\Modules\Payroll\Application\Contractors\ContractorInvoices.
 */
class ContractorInvoice extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ContractorInvoiceFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'contractor_invoices';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ContractorInvoiceFactory
    {
        return ContractorInvoiceFactory::new();
    }
}
