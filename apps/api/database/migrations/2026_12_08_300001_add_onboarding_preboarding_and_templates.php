<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ONB-1 a ONB-4 · Pre-ingreso y onboarding: verificación del enlace personal (documento y código), revisión por
 * sección, documentos del pre-ingreso, propuesta de alta, plantillas versionadas con peso y tareas de cumplimiento,
 * y tareas del proceso con su responsable resuelto. Parámetros de vigencia del enlace y del código.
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
            ALTER TABLE onboarding_templates
              ADD COLUMN IF NOT EXISTS description text,
              ADD COLUMN IF NOT EXISTS version integer NOT NULL DEFAULT 1,
              ADD COLUMN IF NOT EXISTS replaces_template_id uuid,
              ADD COLUMN IF NOT EXISTS published_at timestamptz,
              ADD COLUMN IF NOT EXISTS retired_at timestamptz;
            ALTER TABLE onboarding_template_tasks
              ADD COLUMN IF NOT EXISTS weight smallint NOT NULL DEFAULT 1,
              ADD COLUMN IF NOT EXISTS is_compliance boolean NOT NULL DEFAULT false;
            ALTER TABLE onboarding_processes
              ADD COLUMN IF NOT EXISTS legal_entity_id uuid,
              ADD COLUMN IF NOT EXISTS hire_proposal jsonb,
              ADD COLUMN IF NOT EXISTS status_reason text,
              ADD COLUMN IF NOT EXISTS started_at timestamptz,
              ADD COLUMN IF NOT EXISTS paused_at timestamptz,
              ADD COLUMN IF NOT EXISTS cancelled_at timestamptz;
            ALTER TABLE onboarding_tasks
              ADD COLUMN IF NOT EXISTS assignee_kind text,
              ADD COLUMN IF NOT EXISTS description text,
              ADD COLUMN IF NOT EXISTS weight smallint NOT NULL DEFAULT 1,
              ADD COLUMN IF NOT EXISTS is_compliance boolean NOT NULL DEFAULT false,
              ADD COLUMN IF NOT EXISTS offset_days integer,
              ADD COLUMN IF NOT EXISTS skip_reason text,
              ADD COLUMN IF NOT EXISTS completion_note text;
            ALTER TABLE preboarding_submissions
              ADD COLUMN IF NOT EXISTS document_hash text,
              ADD COLUMN IF NOT EXISTS code_hash text,
              ADD COLUMN IF NOT EXISTS code_expires_at timestamptz,
              ADD COLUMN IF NOT EXISTS code_attempts integer NOT NULL DEFAULT 0,
              ADD COLUMN IF NOT EXISTS session_token_hash text,
              ADD COLUMN IF NOT EXISTS session_expires_at timestamptz,
              ADD COLUMN IF NOT EXISTS review jsonb,
              ADD COLUMN IF NOT EXISTS validated_at timestamptz,
              ADD COLUMN IF NOT EXISTS invited_at timestamptz;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_onboarding_templates_replaces_template_id') THEN
                ALTER TABLE onboarding_templates ADD CONSTRAINT fk_onboarding_templates_replaces_template_id FOREIGN KEY (tenant_id, replaces_template_id) REFERENCES onboarding_templates (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_onboarding_processes_legal_entity_id') THEN
                ALTER TABLE onboarding_processes ADD CONSTRAINT fk_onboarding_processes_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id);
              END IF;
            END $$;
            CREATE INDEX IF NOT EXISTS ix_onboarding_templates_replaces_template_id ON onboarding_templates (tenant_id, replaces_template_id);
            CREATE INDEX IF NOT EXISTS ix_onboarding_processes_legal_entity_id ON onboarding_processes (tenant_id, legal_entity_id);

            CREATE TABLE IF NOT EXISTS preboarding_documents (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              preboarding_submission_id uuid NOT NULL,
              document_code text NOT NULL,
              title text NOT NULL,
              stored_file_id uuid,
              status text NOT NULL DEFAULT 'requested' CHECK (status IN ('requested','uploaded','approved','observed')),
              observation text,
              reviewed_by_user_id uuid,
              reviewed_at timestamptz,
              uploaded_at timestamptz,
              document_id uuid,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_preboarding_documents_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_preboarding_documents_preboarding_submission_id_doc_a30cebbf UNIQUE (tenant_id, preboarding_submission_id, document_code),
              CONSTRAINT fk_preboarding_documents_preboarding_submission_id FOREIGN KEY (tenant_id, preboarding_submission_id) REFERENCES preboarding_submissions (tenant_id, id),
              CONSTRAINT fk_preboarding_documents_reviewed_by_user_id FOREIGN KEY (tenant_id, reviewed_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE preboarding_documents IS 'Documentos que el futuro colaborador sube en su pre-ingreso; RRHH los aprueba u observa con motivo (ONB-1, ONB-2).';
            CREATE INDEX IF NOT EXISTS ix_preboarding_documents_reviewed_by_user_id ON preboarding_documents (tenant_id, reviewed_by_user_id);
            ALTER TABLE preboarding_documents ENABLE ROW LEVEL SECURITY;
            ALTER TABLE preboarding_documents FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'preboarding_documents' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON preboarding_documents USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_preboarding_documents_touch') THEN
                CREATE TRIGGER trg_preboarding_documents_touch BEFORE UPDATE ON preboarding_documents FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON preboarding_documents TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON preboarding_documents TO gestia_platform;
              END IF;
            END $$;
            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('onboarding.preingreso_vigencia_dias', 'onboarding', 'Vigencia del enlace de pre-ingreso (días)', 'ONB-1 · Días que dura el enlace personal de pre-ingreso; vencido, RRHH lo reenvía.', 'integer', '30'::jsonb, ARRAY['organization'], NULL),
              ('onboarding.codigo_verificacion_minutos', 'onboarding', 'Vigencia del código de verificación (minutos)', 'ONB-1 · Minutos que dura el código que recibe el futuro colaborador para entrar a su pre-ingreso.', 'integer', '15'::jsonb, ARRAY['organization'], NULL)
            ON CONFLICT (code) DO NOTHING;
SQL);
    }

    public function down(): void
    {
        // Pre-ingreso y onboarding: no se borran en la reversión.
    }
};
