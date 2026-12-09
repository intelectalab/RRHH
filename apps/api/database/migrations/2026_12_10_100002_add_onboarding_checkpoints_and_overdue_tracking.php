<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ONB-5 · Avance y seguimiento del onboarding:
 *  - onboarding_checkpoints: hitos de seguimiento (30, 60 y 90 días por defecto) con su registro formal.
 *  - onboarding_tasks.reminded_at / escalated_at: recordatorio al responsable y aviso al jefe y a RRHH de una tarea
 *    vencida (RN-ONB-08).
 *  - parámetros onboarding.hitos_seguimiento_dias y onboarding.escalamiento_dias.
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
            ALTER TABLE onboarding_tasks ADD COLUMN IF NOT EXISTS reminded_at timestamptz;
            ALTER TABLE onboarding_tasks ADD COLUMN IF NOT EXISTS escalated_at timestamptz;

            CREATE TABLE IF NOT EXISTS onboarding_checkpoints (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              onboarding_process_id uuid NOT NULL,
              day_offset smallint NOT NULL,
              due_on date NOT NULL,
              status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','held','skipped')),
              held_at timestamptz,
              held_by_user_id uuid,
              notes text,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_onboarding_checkpoints_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_onboarding_checkpoints_onboarding_process_id_day_offset UNIQUE (tenant_id, onboarding_process_id, day_offset),
              CONSTRAINT fk_onboarding_checkpoints_onboarding_process_id FOREIGN KEY (tenant_id, onboarding_process_id) REFERENCES onboarding_processes (tenant_id, id),
              CONSTRAINT fk_onboarding_checkpoints_held_by_user_id FOREIGN KEY (tenant_id, held_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE onboarding_checkpoints IS 'Hitos de seguimiento del onboarding (ONB-5): a los días del parámetro onboarding.hitos_seguimiento_dias desde el ingreso (30, 60 y 90 por defecto) el jefe o RRHH registra la reunión de seguimiento con sus notas; el proceso cierra formalmente con la acción completar.';
            CREATE INDEX IF NOT EXISTS ix_onboarding_checkpoints_held_by_user_id ON onboarding_checkpoints (tenant_id, held_by_user_id);
            ALTER TABLE onboarding_checkpoints ENABLE ROW LEVEL SECURITY;
            ALTER TABLE onboarding_checkpoints FORCE ROW LEVEL SECURITY;

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'onboarding_checkpoints' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON onboarding_checkpoints USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_onboarding_checkpoints_touch') THEN
                CREATE TRIGGER trg_onboarding_checkpoints_touch BEFORE UPDATE ON onboarding_checkpoints FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON onboarding_checkpoints TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON onboarding_checkpoints TO gestia_platform;
              END IF;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('onboarding.hitos_seguimiento_dias', 'onboarding', 'Hitos de seguimiento del onboarding (días)', 'ONB-5 · Días desde el ingreso en que el jefe o RRHH registra el seguimiento formal del nuevo colaborador (por defecto 30, 60 y 90). Valor de la organización.', 'list', '[30, 60, 90]'::jsonb, ARRAY['organization','legal_entity'], NULL),
              ('onboarding.escalamiento_dias', 'onboarding', 'Escalamiento de tareas vencidas (días)', 'ONB-5 · RN-ONB-08: días después del vencimiento de una tarea de onboarding sin completar en que se avisa al jefe del nuevo colaborador y a RRHH; al responsable se le recuerda desde el día siguiente al vencimiento. Valor de la organización.', 'integer', '3'::jsonb, ARRAY['organization','legal_entity'], '{"min": 1, "max": 60}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: los hitos registrados y los avisos enviados son historia del proceso (regla 2).
    }
};
