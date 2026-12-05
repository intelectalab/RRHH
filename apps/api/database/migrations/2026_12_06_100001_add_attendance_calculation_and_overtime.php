<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ASI-8 · ASI-9 · ASI-10 · BHO-1 · BHO-2 · Cálculo diario de asistencia, regularizaciones, cierre del periodo de
 * asistencia y calificación del sobretiempo:
 *  - attendance_days: sede, primera entrada y última salida, exención, huella de las entradas del cálculo
 *    (idempotencia), detalle explicado y cierre que lo bloquea.
 *  - attendance_incidents: una por trabajador, fecha y tipo (el recálculo la actualiza, no la duplica).
 *  - attendance_period_closings: cierre y reapertura de la asistencia de un periodo de planilla (RN-ASI-13).
 *  - attendance_correction_requests: sustento, motivo de la decisión y marca que generó.
 *  - overtime_requests y overtime_records: decisión, explicación y una calificación por día y tramo.
 *  - parámetro asistencia.margen_turno_minutos.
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
            CREATE TABLE IF NOT EXISTS attendance_period_closings (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              payroll_period_id uuid NOT NULL,
              period_from date NOT NULL,
              period_to date NOT NULL,
              status text NOT NULL DEFAULT 'closed' CHECK (status IN ('closed','reopened')),
              closed_by_user_id uuid,
              closed_at timestamptz NOT NULL,
              reopened_by_user_id uuid,
              reopened_at timestamptz,
              reopen_reason text,
              days_locked integer NOT NULL DEFAULT 0,
              open_incidents integer NOT NULL DEFAULT 0,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_attendance_period_closings_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_attendance_period_closings_closed_by_user_id FOREIGN KEY (tenant_id, closed_by_user_id) REFERENCES users (tenant_id, id),
              CONSTRAINT fk_attendance_period_closings_reopened_by_user_id FOREIGN KEY (tenant_id, reopened_by_user_id) REFERENCES users (tenant_id, id),
              CONSTRAINT fk_attendance_period_closings_payroll_period_id FOREIGN KEY (tenant_id, payroll_period_id) REFERENCES payroll_periods (tenant_id, id)
            );
            COMMENT ON TABLE attendance_period_closings IS 'ASI-8 · Cierre de la asistencia de un periodo de planilla (RN-ASI-13): bloquea los días calculados del corte; reabrir exige permiso, motivo y que el periodo de planilla siga abierto.';
            CREATE INDEX IF NOT EXISTS ix_attendance_period_closings_closed_by_user_id ON attendance_period_closings (tenant_id, closed_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_period_closings_reopened_by_user_id ON attendance_period_closings (tenant_id, reopened_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_period_closings_payroll_period_id ON attendance_period_closings (tenant_id, payroll_period_id);
            ALTER TABLE attendance_period_closings ENABLE ROW LEVEL SECURITY;
            ALTER TABLE attendance_period_closings FORCE ROW LEVEL SECURITY;

            ALTER TABLE attendance_days ADD COLUMN IF NOT EXISTS site_id uuid;
            ALTER TABLE attendance_days ADD COLUMN IF NOT EXISTS first_in_at timestamptz;
            ALTER TABLE attendance_days ADD COLUMN IF NOT EXISTS last_out_at timestamptz;
            ALTER TABLE attendance_days ADD COLUMN IF NOT EXISTS is_exempt boolean NOT NULL DEFAULT false;
            ALTER TABLE attendance_days ADD COLUMN IF NOT EXISTS inputs_hash text;
            ALTER TABLE attendance_days ADD COLUMN IF NOT EXISTS detail jsonb;
            ALTER TABLE attendance_days ADD COLUMN IF NOT EXISTS period_closing_id uuid;
            CREATE INDEX IF NOT EXISTS ix_attendance_days_site_id ON attendance_days (tenant_id, site_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_days_period_closing_id ON attendance_days (tenant_id, period_closing_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_days_work_date_site_id ON attendance_days (tenant_id, work_date, site_id);

            ALTER TABLE attendance_correction_requests ADD COLUMN IF NOT EXISTS evidence_file_id uuid;
            ALTER TABLE attendance_correction_requests ADD COLUMN IF NOT EXISTS decision_reason text;
            ALTER TABLE attendance_correction_requests ADD COLUMN IF NOT EXISTS resulting_punch_id uuid;
            CREATE INDEX IF NOT EXISTS ix_attendance_correction_requests_evidence_file_id ON attendance_correction_requests (tenant_id, evidence_file_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_correction_requests_resulting_punch_id ON attendance_correction_requests (tenant_id, resulting_punch_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_correction_requests_employment_id_work_date ON attendance_correction_requests (tenant_id, employment_id, work_date);
            DROP INDEX IF EXISTS ix_attendance_correction_requests_employment_id;

            ALTER TABLE overtime_requests ADD COLUMN IF NOT EXISTS is_after_the_fact boolean NOT NULL DEFAULT false;
            ALTER TABLE overtime_requests ADD COLUMN IF NOT EXISTS decided_by_user_id uuid;
            ALTER TABLE overtime_requests ADD COLUMN IF NOT EXISTS decided_at timestamptz;
            ALTER TABLE overtime_requests ADD COLUMN IF NOT EXISTS decision_reason text;
            CREATE INDEX IF NOT EXISTS ix_overtime_requests_decided_by_user_id ON overtime_requests (tenant_id, decided_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_overtime_requests_employment_id_work_date ON overtime_requests (tenant_id, employment_id, work_date);
            DROP INDEX IF EXISTS ix_overtime_requests_employment_id;

            ALTER TABLE overtime_records ADD COLUMN IF NOT EXISTS decided_at timestamptz;
            ALTER TABLE overtime_records ADD COLUMN IF NOT EXISTS decision_reason text;
            ALTER TABLE overtime_records ADD COLUMN IF NOT EXISTS explanation jsonb;
            DROP INDEX IF EXISTS ix_overtime_records_employment_id;
            DROP INDEX IF EXISTS ix_attendance_incidents_employment_id;

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'attendance_period_closings' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON attendance_period_closings USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_attendance_period_closings_touch') THEN
                CREATE TRIGGER trg_attendance_period_closings_touch BEFORE UPDATE ON attendance_period_closings FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_period_closings TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_period_closings TO gestia_platform;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_attendance_days_site_id') THEN
                ALTER TABLE attendance_days ADD CONSTRAINT fk_attendance_days_site_id FOREIGN KEY (tenant_id, site_id) REFERENCES sites (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_attendance_days_period_closing_id') THEN
                ALTER TABLE attendance_days ADD CONSTRAINT fk_attendance_days_period_closing_id FOREIGN KEY (tenant_id, period_closing_id) REFERENCES attendance_period_closings (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_attendance_correction_requests_evidence_file_id') THEN
                ALTER TABLE attendance_correction_requests ADD CONSTRAINT fk_attendance_correction_requests_evidence_file_id FOREIGN KEY (tenant_id, evidence_file_id) REFERENCES stored_files (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_attendance_correction_requests_resulting_punch_id') THEN
                ALTER TABLE attendance_correction_requests ADD CONSTRAINT fk_attendance_correction_requests_resulting_punch_id FOREIGN KEY (tenant_id, resulting_punch_id) REFERENCES attendance_punches (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_overtime_requests_decided_by_user_id') THEN
                ALTER TABLE overtime_requests ADD CONSTRAINT fk_overtime_requests_decided_by_user_id FOREIGN KEY (tenant_id, decided_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'uq_attendance_incidents_employment_id_work_date_kind') THEN
                ALTER TABLE attendance_incidents ADD CONSTRAINT uq_attendance_incidents_employment_id_work_date_kind UNIQUE (tenant_id, employment_id, work_date, kind);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'uq_overtime_records_employment_id_work_date_tier_status') THEN
                ALTER TABLE overtime_records ADD CONSTRAINT uq_overtime_records_employment_id_work_date_tier_status UNIQUE (tenant_id, employment_id, work_date, tier, status);
              END IF;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('asistencia.margen_turno_minutos', 'attendance', 'Margen para asociar marcas al turno (min)', 'ASI-8 · Minutos después del fin de una jornada que cruza la medianoche durante los que las marcas del día siguiente aún pertenecen a esa jornada (se imputan al día de inicio).', 'integer', '240'::jsonb, ARRAY['organization','legal_entity'], NULL)
            ON CONFLICT (code) DO NOTHING;
SQL);
    }

    public function down(): void
    {
        // Asistencia calculada y sobretiempo: no se borran en la reversión.
    }
};
