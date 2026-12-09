<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FBK-3 · Feedback continuo:
 *  - feedback_requests: vínculo a competencia u objetivo, respuesta y declinación con motivo.
 *  - feedback_entries.is_anonymous (solo si la política lo permite).
 *  - parámetro desempeno.feedback_anonimo.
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
            ALTER TABLE feedback_requests ADD COLUMN IF NOT EXISTS competency_id uuid;
            ALTER TABLE feedback_requests ADD COLUMN IF NOT EXISTS goal_id uuid;
            ALTER TABLE feedback_requests ADD COLUMN IF NOT EXISTS answered_at timestamptz;
            ALTER TABLE feedback_requests ADD COLUMN IF NOT EXISTS declined_at timestamptz;
            ALTER TABLE feedback_requests ADD COLUMN IF NOT EXISTS decline_reason text;
            ALTER TABLE feedback_entries ADD COLUMN IF NOT EXISTS is_anonymous boolean NOT NULL DEFAULT false;
            CREATE INDEX IF NOT EXISTS ix_feedback_requests_competency_id ON feedback_requests (tenant_id, competency_id);
            CREATE INDEX IF NOT EXISTS ix_feedback_requests_goal_id ON feedback_requests (tenant_id, goal_id);

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_feedback_requests_competency_id') THEN
                ALTER TABLE feedback_requests ADD CONSTRAINT fk_feedback_requests_competency_id FOREIGN KEY (tenant_id, competency_id) REFERENCES competencies (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_feedback_requests_goal_id') THEN
                ALTER TABLE feedback_requests ADD CONSTRAINT fk_feedback_requests_goal_id FOREIGN KEY (tenant_id, goal_id) REFERENCES goals (tenant_id, id);
              END IF;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('desempeno.feedback_anonimo', 'performance', 'Feedback anónimo permitido', 'FBK-3 · Si es verdadero, quien da feedback puede ocultar su nombre a quien lo recibe y a su jefe (el registro guarda el autor para su propia consulta). Por defecto, quien recibe feedback sabe quién lo dio.', 'boolean', 'false'::jsonb, ARRAY['organization'], NULL)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: el feedback dado y las solicitudes respondidas son historia (regla 2).
    }
};
