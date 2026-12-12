<?php

namespace App\Modules\WhiteLabel\Infrastructure\Models;

use App\Modules\WhiteLabel\Database\Factories\TenantDomainFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * WLB-2 · Dominio propio de la organización (tabla de plataforma; la aplicación la cambia por funciones SECURITY DEFINER). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class TenantDomain extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TenantDomainFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'tenant_domains';

    protected $guarded = ['id', 'tenant_id'];

    /**
     * La aplicación no escribe la tabla de plataforma: un dominio nuevo entra por add_current_tenant_domain(), que lo
     * crea sin verificar y solo para la organización activa. Cualquier otro cambio también va por sus funciones.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new \LogicException('tenant_domains solo cambia por sus funciones SECURITY DEFINER.');
        }
        $row = DB::selectOne('SELECT add_current_tenant_domain(?, ?) AS id', [(string) $this->getAttribute('domain'), (string) $this->getAttribute('verification_token')]);
        $this->setAttribute('id', (string) $row->id);
        $this->exists = true;
        $this->wasRecentlyCreated = true;

        return true;
    }

    protected static function newFactory(): TenantDomainFactory
    {
        return TenantDomainFactory::new();
    }
}
