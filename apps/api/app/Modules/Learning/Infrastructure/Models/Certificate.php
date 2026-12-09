<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Modules\Learning\Database\Factories\CertificateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla certificates. Certificado emitido o externo con código de verificación (LMS-4).
 *
 * @property string $id
 * @property string $tenant_id
 */
class Certificate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CertificateFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'certificates';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): CertificateFactory
    {
        return CertificateFactory::new();
    }
}
