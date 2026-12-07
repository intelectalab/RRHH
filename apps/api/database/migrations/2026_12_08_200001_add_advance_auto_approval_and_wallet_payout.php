<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PRE-4 · Aprobación automática del adelanto de sueldo dentro del tope y de la frecuencia de la política.
 * PRE-5 · Pago del adelanto por billetera digital: medio de pago, proveedor, cuenta enmascarada y resultado de la
 * conciliación con el proveedor (RN-PRE-09: solo se marca «Pagado» con confirmación).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE salary_advances
              ADD COLUMN IF NOT EXISTS payout_status text CHECK (payout_status IN ('pending','confirmed','rejected')),
              ADD COLUMN IF NOT EXISTS payout_provider text,
              ADD COLUMN IF NOT EXISTS payout_account_masked text,
              ADD COLUMN IF NOT EXISTS payout_external_id text,
              ADD COLUMN IF NOT EXISTS payout_requested_at timestamptz,
              ADD COLUMN IF NOT EXISTS payout_failure_reason text;
            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('prestamos.adelanto_aprobacion_automatica', 'advances', 'Aprobar solos los adelantos dentro del tope', 'PRE-4 · El adelanto de sueldo que el colaborador pide desde su portal dentro del tope y de la frecuencia de la política se aprueba sin revisión manual. Apagado: queda solicitado hasta que Payroll lo apruebe.', 'boolean', 'true'::jsonb, ARRAY['organization','legal_entity'], NULL)
            ON CONFLICT (code) DO NOTHING;
SQL);
    }

    public function down(): void {}
};
