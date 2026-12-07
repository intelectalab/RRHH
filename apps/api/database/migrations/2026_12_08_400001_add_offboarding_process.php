<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * OFF-1 a OFF-5 · Proceso de salida (ME-09) sobre onboarding_processes de tipo offboarding: estado «pendiente de
 * liquidación», sucesor (RN-OFF-03), carta y documentos del despido (RN-OFF-07), revocación de accesos (RN-OFF-02) y
 * encuesta de salida (RN-OFF-09). Plantillas por motivo de salida, tareas de salida con responsable por rol y acceso
 * de ex colaborador con plazo (OFF-4).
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
            ALTER TABLE onboarding_templates ADD COLUMN IF NOT EXISTS termination_category text;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'onboarding_templates_termination_category_check') THEN
                ALTER TABLE onboarding_templates ADD CONSTRAINT onboarding_templates_termination_category_check
                  CHECK (termination_category IN ('resignation','dismissal','contract_end','mutual_agreement','retirement','death','probation_failure','other'));
              END IF;
            END $$;

            ALTER TABLE onboarding_template_tasks DROP CONSTRAINT IF EXISTS onboarding_template_tasks_task_kind_check;
            ALTER TABLE onboarding_template_tasks ADD CONSTRAINT onboarding_template_tasks_task_kind_check
              CHECK (task_kind IN ('task','document_request','document_signature','course','form','asset_delivery','asset_return','access_grant','access_revoke','meeting','survey','review','letter','settlement','termination_documents','exit_interview','handover'));

            ALTER TABLE onboarding_processes DROP CONSTRAINT IF EXISTS onboarding_processes_status_check;
            ALTER TABLE onboarding_processes ADD CONSTRAINT onboarding_processes_status_check
              CHECK (status IN ('not_started','in_progress','completed','cancelled','preboarding','paused','pending_settlement'));
            ALTER TABLE onboarding_processes ADD COLUMN IF NOT EXISTS successor_employment_id uuid;
            ALTER TABLE onboarding_processes ADD COLUMN IF NOT EXISTS letter_document_id uuid;
            ALTER TABLE onboarding_processes ADD COLUMN IF NOT EXISTS charge_letter_document_id uuid;
            ALTER TABLE onboarding_processes ADD COLUMN IF NOT EXISTS disciplinary_case_id uuid;
            ALTER TABLE onboarding_processes ADD COLUMN IF NOT EXISTS dismissal_justification text;
            ALTER TABLE onboarding_processes ADD COLUMN IF NOT EXISTS access_revoked_at timestamptz;
            ALTER TABLE onboarding_processes ADD COLUMN IF NOT EXISTS exit_survey_sent_at timestamptz;
            ALTER TABLE onboarding_processes ADD COLUMN IF NOT EXISTS cancelled_reason text;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_onboarding_processes_successor_employment_id') THEN
                ALTER TABLE onboarding_processes ADD CONSTRAINT fk_onboarding_processes_successor_employment_id FOREIGN KEY (tenant_id, successor_employment_id) REFERENCES employments (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_onboarding_processes_letter_document_id') THEN
                ALTER TABLE onboarding_processes ADD CONSTRAINT fk_onboarding_processes_letter_document_id FOREIGN KEY (tenant_id, letter_document_id) REFERENCES documents (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_onboarding_processes_charge_letter_document_id') THEN
                ALTER TABLE onboarding_processes ADD CONSTRAINT fk_onboarding_processes_charge_letter_document_id FOREIGN KEY (tenant_id, charge_letter_document_id) REFERENCES documents (tenant_id, id);
              END IF;
            END $$;
            CREATE INDEX IF NOT EXISTS ix_onboarding_processes_successor_employment_id ON onboarding_processes (tenant_id, successor_employment_id);
            CREATE INDEX IF NOT EXISTS ix_onboarding_processes_letter_document_id ON onboarding_processes (tenant_id, letter_document_id);
            CREATE INDEX IF NOT EXISTS ix_onboarding_processes_charge_letter_document_id ON onboarding_processes (tenant_id, charge_letter_document_id);
            COMMENT ON COLUMN onboarding_processes.dismissal_justification IS 'SENSIBLE';

            ALTER TABLE onboarding_tasks ADD COLUMN IF NOT EXISTS assignee_role_id uuid;
            ALTER TABLE onboarding_tasks ADD COLUMN IF NOT EXISTS notes text;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_onboarding_tasks_assignee_role_id') THEN
                ALTER TABLE onboarding_tasks ADD CONSTRAINT fk_onboarding_tasks_assignee_role_id FOREIGN KEY (tenant_id, assignee_role_id) REFERENCES roles (tenant_id, id);
              END IF;
            END $$;
            CREATE INDEX IF NOT EXISTS ix_onboarding_tasks_assignee_role_id ON onboarding_tasks (tenant_id, assignee_role_id);

            ALTER TABLE users ADD COLUMN IF NOT EXISTS alumni_access_until date;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('offboarding.acceso_ex_colaborador_dias', 'onboarding', 'Acceso del ex colaborador (días)', 'OFF-4 · RN-OFF-02: días desde el cese en que el ex colaborador puede ingresar solo para descargar sus boletas y documentos de cese.', 'integer', '365'::jsonb, ARRAY['organization'], NULL),
              ('offboarding.encuesta_salida_dias_antes', 'onboarding', 'Envío de la encuesta de salida (días antes)', 'OFF-3 · RN-OFF-09: días antes del último día de labores en que se envía la encuesta de salida cuando la plantilla no fija otra anticipación.', 'integer', '3'::jsonb, ARRAY['organization','legal_entity'], NULL)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void {}
};
