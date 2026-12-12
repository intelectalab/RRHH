<?php

namespace App\Modules\Privacy\Infrastructure\Models;

use App\Modules\Privacy\Database\Factories\PrivacyIncidentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PRI-4 · Incidente de seguridad de datos personales. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class PrivacyIncident extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PrivacyIncidentFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'privacy_incidents';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): PrivacyIncidentFactory
    {
        return PrivacyIncidentFactory::new();
    }
}
