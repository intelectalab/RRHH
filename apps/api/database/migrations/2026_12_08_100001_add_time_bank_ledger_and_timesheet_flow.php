<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * BHO-3 · BHO-4 · BHO-5 · TSH-2 · TSH-3 · TSH-4 · Bolsa de horas y hojas de tiempo:
 *  - time_bank_entries: fecha de trabajo y tramo del sobretiempo que originó un abono (para conciliarlo con la
 *    calificación del día y pagarlo con su sobretasa al vencer).
 *  - timesheets: justificación de la diferencia con asistencia, decisión y bloqueo (ME-18).
 *  - timesheet_entries: costo por hora usado y su origen (TSH-4).
 *  - parámetros horas_extra.equivalencia_bolsa, hojas_tiempo.tolerancia_minutos y hojas_tiempo.horas_mes_costeo.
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
            ALTER TABLE time_bank_entries ADD COLUMN IF NOT EXISTS work_date date;
            ALTER TABLE time_bank_entries ADD COLUMN IF NOT EXISTS tier text CHECK (tier IN ('tier1','tier2','holiday','rest_day','night'));
            CREATE INDEX IF NOT EXISTS ix_time_bank_entries_employment_id_work_date ON time_bank_entries (tenant_id, employment_id, work_date);
            COMMENT ON TABLE time_bank_entries IS 'Libro de la bolsa de horas (E-06), de solo inserción: abonos, usos, vencimientos y ajustes. Los minutos llevan signo (abono positivo; uso, pago y reverso negativos) y el saldo es la suma de los movimientos (BHO-3).';

            ALTER TABLE timesheets ADD COLUMN IF NOT EXISTS justification text;
            ALTER TABLE timesheets ADD COLUMN IF NOT EXISTS decided_by_user_id uuid;
            ALTER TABLE timesheets ADD COLUMN IF NOT EXISTS decision_reason text;
            ALTER TABLE timesheets ADD COLUMN IF NOT EXISTS locked_at timestamptz;
            CREATE INDEX IF NOT EXISTS ix_timesheets_decided_by_user_id ON timesheets (tenant_id, decided_by_user_id);
            COMMENT ON TABLE timesheets IS 'Hoja de tiempo por colaborador y periodo, con aprobación (ME-18).';
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_timesheets_decided_by_user_id') THEN
                ALTER TABLE timesheets ADD CONSTRAINT fk_timesheets_decided_by_user_id FOREIGN KEY (tenant_id, decided_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
            END $$;

            ALTER TABLE timesheet_entries ADD COLUMN IF NOT EXISTS hourly_cost numeric(14,2);
            ALTER TABLE timesheet_entries ADD COLUMN IF NOT EXISTS cost_source text;
            CREATE INDEX IF NOT EXISTS ix_timesheet_entries_project_id_work_date ON timesheet_entries (tenant_id, project_id, work_date);
            DROP INDEX IF EXISTS ix_timesheet_entries_project_id;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('horas_extra.equivalencia_bolsa', 'attendance', 'Equivalencia de la bolsa de horas', 'BHO-3 · RN-BHO-03: minutos de descanso que se acreditan en la bolsa por cada minuto de sobretiempo aprobado para compensación. Política de la organización (por validar con el área legal si el acuerdo fija otra equivalencia).', 'decimal', '1'::jsonb, ARRAY['organization','legal_entity'], '{"min": 0.1, "max": 5}'::jsonb),
              ('hojas_tiempo.tolerancia_minutos', 'timesheets', 'Tolerancia entre la hoja de tiempo y la asistencia (min)', 'TSH-2 · RN-TSH-01: si lo imputado en un día difiere de lo trabajado según asistencia por más de estos minutos, la hoja se advierte y no se envía sin justificación.', 'integer', '30'::jsonb, ARRAY['organization','legal_entity'], '{"min": 0, "max": 600}'::jsonb),
              ('hojas_tiempo.horas_mes_costeo', 'timesheets', 'Horas del mes para el costo por hora', 'TSH-4 · RN-TSH-04: divisor del sueldo mensual vigente para obtener el costo por hora de una persona cuando el proyecto no le fija una tarifa. Estimación de la organización, por validar con planilla.', 'decimal', '240'::jsonb, ARRAY['organization','legal_entity'], '{"min": 1, "max": 744}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: las columnas nuevas guardan historia laboral (regla 2).
    }
};
