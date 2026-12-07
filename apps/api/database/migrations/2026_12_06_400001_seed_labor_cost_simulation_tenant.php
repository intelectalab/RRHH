<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PRV-5 · Organización fija del simulador público de costo laboral. El simulador ya no crea una organización por
 * consulta (el rol de aplicación no puede insertar en tenants, regla 1): arma el caso dentro de esta organización
 * y revierte la transacción. Queda marcada como demostración, suspendida y sin usuarios: nadie puede ingresar a
 * ella y nunca guarda datos de un trabajador.
 */
return new class extends Migration
{
    /** Igual a LaborCostSimulator::SIMULATION_TENANT. */
    private const ID = '019a0000-0000-7000-8000-00000000c0a7';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::insert(<<<'SQL'
            INSERT INTO tenants (id, slug, name, status, country_code, default_currency, default_locale, timezone, is_demo, suspended_at, suspension_reason)
            SELECT CAST(? AS uuid), 'sistema-simulador-costo-laboral', 'Simulador de costo laboral (sistema)', 'suspended', 'PE', 'PEN', 'es', 'America/Lima', true, now(),
                   'Organización de sistema del simulador público: sin usuarios; cada simulación se revierte.'
            WHERE NOT EXISTS (SELECT 1 FROM tenants WHERE id = CAST(? AS uuid))
              AND EXISTS (SELECT 1 FROM countries WHERE code = 'PE')
            SQL, [self::ID, self::ID]);
    }

    public function down(): void
    {
        // Sin reversión: la organización de sistema no guarda datos y puede quedar.
    }
};
