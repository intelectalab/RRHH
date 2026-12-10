<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FBK-1 · FBK-2 · Reuniones 1:1:
 *  - one_on_one_series: frecuencia propia (cadence_days), cierre (RN-FBK-04) y último recordatorio (RN-FBK-06).
 *  - one_on_one_meetings: quién la registró como realizada y motivo de cancelación.
 *  - one_on_one_items: cierre del compromiso y aviso único de vencido.
 *  - parámetro desempeno.uno_a_uno_tolerancia_dias.
 *
 * database/schema.sql trae todo para instalaciones nuevas; aquí se agrega en bases existentes (idempotente).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE one_on_one_series ADD COLUMN IF NOT EXISTS cadence_days smallint;
            ALTER TABLE one_on_one_series ADD COLUMN IF NOT EXISTS closed_at timestamptz;
            ALTER TABLE one_on_one_series ADD COLUMN IF NOT EXISTS closed_reason text;
            ALTER TABLE one_on_one_series ADD COLUMN IF NOT EXISTS reminded_at timestamptz;
            ALTER TABLE one_on_one_meetings ADD COLUMN IF NOT EXISTS held_by_user_id uuid;
            ALTER TABLE one_on_one_meetings ADD COLUMN IF NOT EXISTS cancellation_reason text;
            ALTER TABLE one_on_one_items ADD COLUMN IF NOT EXISTS completed_at timestamptz;
            ALTER TABLE one_on_one_items ADD COLUMN IF NOT EXISTS overdue_notified_at timestamptz;
            CREATE INDEX IF NOT EXISTS ix_one_on_one_meetings_held_by_user_id ON one_on_one_meetings (tenant_id, held_by_user_id);

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_one_on_one_meetings_held_by_user_id') THEN
                ALTER TABLE one_on_one_meetings ADD CONSTRAINT fk_one_on_one_meetings_held_by_user_id FOREIGN KEY (tenant_id, held_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('desempeno.uno_a_uno_tolerancia_dias', 'performance', 'Tolerancia para recordar un 1:1 (días)', 'FBK-1 · RN-FBK-06: días, además de la frecuencia de la serie, sin una reunión 1:1 realizada tras los cuales se recuerda al jefe y al colaborador. Valor de la organización.', 'integer', '3'::jsonb, ARRAY['organization'], '{"min": 0, "max": 60}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: las reuniones y compromisos registrados son historia de la conversación (regla 2).
    }
};
