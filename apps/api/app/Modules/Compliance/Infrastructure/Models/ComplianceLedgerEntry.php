<?php

namespace App\Modules\Compliance\Infrastructure\Models;

use App\Modules\Compliance\Database\Factories\ComplianceLedgerEntryFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * CUM-8 · Asiento del libro inalterable (solo inserción; el disparador calcula seq y huellas) (tabla compliance_ledger_entries). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ComplianceLedgerEntry extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ComplianceLedgerEntryFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'compliance_ledger_entries';

    public $timestamps = false;

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ComplianceLedgerEntryFactory
    {
        return ComplianceLedgerEntryFactory::new();
    }
}
