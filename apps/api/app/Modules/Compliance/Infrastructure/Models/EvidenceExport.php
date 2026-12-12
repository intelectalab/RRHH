<?php

namespace App\Modules\Compliance\Infrastructure\Models;

use App\Modules\Compliance\Database\Factories\EvidenceExportFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * CUM-8 · Exportación de evidencia (inmutable) (tabla evidence_exports). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class EvidenceExport extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<EvidenceExportFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'evidence_exports';

    const UPDATED_AT = null;

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): EvidenceExportFactory
    {
        return EvidenceExportFactory::new();
    }
}
