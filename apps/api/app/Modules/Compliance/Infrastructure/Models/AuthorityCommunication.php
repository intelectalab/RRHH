<?php

namespace App\Modules\Compliance\Infrastructure\Models;

use App\Modules\Compliance\Database\Factories\AuthorityCommunicationFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Comunicación a la autoridad (sin rutas propias en este corte) (tabla authority_communications). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class AuthorityCommunication extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AuthorityCommunicationFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'authority_communications';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AuthorityCommunicationFactory
    {
        return AuthorityCommunicationFactory::new();
    }
}
