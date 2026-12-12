<?php

namespace App\Modules\Partners\Database\Factories;

use App\Modules\Partners\Infrastructure\Models\PartnerAccessGrant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Delegación de prueba: el estudio es la ficha de estudio de la propia organización activa (partner_firm_sync), el
 * rol es su rol de planilla (o uno nuevo si la organización no tiene roles) y quien otorga es un usuario nuevo de la misma organización.
 *
 * @extends Factory<PartnerAccessGrant>
 */
class PartnerAccessGrantFactory extends Factory
{
    protected $model = PartnerAccessGrant::class;

    public function definition(): array
    {
        return [
            'partner_firm_id' => fn (): string => (string) DB::selectOne('SELECT partner_firm_sync(?, ?, ?, ?, ?) AS id', ['Estudio de prueba', null, 'PE', null, null])->id,
            'role_id' => fn (): string => (string) (DB::table('roles')->where('system_role_code', 'payroll')->value('id') ?? DB::table('roles')->insertGetId([
                'tenant_id' => DB::table('current_tenant')->value('id'), 'code' => 'estudio_prueba_'.substr(md5((string) microtime(true)), 0, 8), 'name' => 'Rol del estudio', 'is_system' => false,
            ])),
            'granted_by_user_id' => fn (): string => (string) DB::table('users')->insertGetId([
                'tenant_id' => DB::table('current_tenant')->value('id'), 'display_name' => 'Administrador de prueba', 'status' => 'active',
            ]),
            'granted_at' => now(),
            'firm_name' => 'Estudio de prueba',
        ];
    }
}
