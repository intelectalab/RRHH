<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ENT-1 a ENT-6 · Agenda de entrevistas con respuesta del candidato por enlace, guías y formularios versionados con su
 * uso por etapa de la vacante, y la oferta laboral con su flujo (ME-07): plantilla y texto resuelto, comparación con la
 * banda, enlace seguro del candidato con la evidencia de su aceptación, versiones y paso al pre-ingreso.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE scorecard_templates
              ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','active','retired')),
              ADD COLUMN IF NOT EXISTS version integer NOT NULL DEFAULT 1,
              ADD COLUMN IF NOT EXISTS replaces_template_id uuid,
              ADD COLUMN IF NOT EXISTS scale_min smallint NOT NULL DEFAULT 1,
              ADD COLUMN IF NOT EXISTS scale_max smallint NOT NULL DEFAULT 5,
              ADD COLUMN IF NOT EXISTS published_at timestamptz,
              ADD COLUMN IF NOT EXISTS retired_at timestamptz,
              ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            DO $$ BEGIN
              ALTER TABLE scorecard_templates ADD CONSTRAINT fk_scorecard_templates_replaces_template_id FOREIGN KEY (tenant_id, replaces_template_id) REFERENCES scorecard_templates (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE scorecard_templates ADD CONSTRAINT fk_scorecard_templates_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            CREATE INDEX IF NOT EXISTS ix_scorecard_templates_replaces_template_id ON scorecard_templates (tenant_id, replaces_template_id);
            CREATE INDEX IF NOT EXISTS ix_scorecard_templates_created_by_user_id ON scorecard_templates (tenant_id, created_by_user_id);

            ALTER TABLE scorecard_template_criteria ADD COLUMN IF NOT EXISTS questions jsonb;

            CREATE TABLE IF NOT EXISTS requisition_scorecards (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              job_requisition_id uuid NOT NULL,
              interview_kind text NOT NULL CHECK (interview_kind IN ('hr','technical','panel','cultural','final','other')),
              scorecard_template_id uuid NOT NULL,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_requisition_scorecards_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_requisition_scorecards_job_requisition_id_interview_kind UNIQUE (tenant_id, job_requisition_id, interview_kind),
              CONSTRAINT fk_requisition_scorecards_job_requisition_id FOREIGN KEY (tenant_id, job_requisition_id) REFERENCES job_requisitions (tenant_id, id),
              CONSTRAINT fk_requisition_scorecards_scorecard_template_id FOREIGN KEY (tenant_id, scorecard_template_id) REFERENCES scorecard_templates (tenant_id, id)
            );
            COMMENT ON TABLE requisition_scorecards IS 'ENT-2 · Formulario de entrevista que usa una vacante en cada etapa (tipo de entrevista).';
            CREATE INDEX IF NOT EXISTS ix_requisition_scorecards_scorecard_template_id ON requisition_scorecards (tenant_id, scorecard_template_id);
            ALTER TABLE requisition_scorecards ENABLE ROW LEVEL SECURITY;
            ALTER TABLE requisition_scorecards FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
              CREATE POLICY tenant_isolation ON requisition_scorecards USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DROP TRIGGER IF EXISTS trg_requisition_scorecards_touch ON requisition_scorecards;
            CREATE TRIGGER trg_requisition_scorecards_touch BEFORE UPDATE ON requisition_scorecards FOR EACH ROW EXECUTE FUNCTION set_updated_at();
            DO $$ BEGIN
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON requisition_scorecards TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON requisition_scorecards TO gestia_platform;
              END IF;
            END $$;

            ALTER TABLE interviews
              ADD COLUMN IF NOT EXISTS cancel_reason text,
              ADD COLUMN IF NOT EXISTS completed_at timestamptz,
              ADD COLUMN IF NOT EXISTS candidate_token_hash text,
              ADD COLUMN IF NOT EXISTS candidate_response text NOT NULL DEFAULT 'pending' CHECK (candidate_response IN ('pending','confirmed','reschedule_requested')),
              ADD COLUMN IF NOT EXISTS candidate_response_note text,
              ADD COLUMN IF NOT EXISTS candidate_responded_at timestamptz,
              ADD COLUMN IF NOT EXISTS reschedule_count smallint NOT NULL DEFAULT 0;
            CREATE INDEX IF NOT EXISTS ix_interviews_scheduled_start ON interviews (tenant_id, scheduled_start);

            ALTER TABLE job_offers
              ADD COLUMN IF NOT EXISTS job_requisition_id uuid,
              ADD COLUMN IF NOT EXISTS legal_entity_id uuid,
              ADD COLUMN IF NOT EXISTS document_template_id uuid,
              ADD COLUMN IF NOT EXISTS rendered_body text,
              ADD COLUMN IF NOT EXISTS over_band boolean NOT NULL DEFAULT false,
              ADD COLUMN IF NOT EXISTS salary_justification text,
              ADD COLUMN IF NOT EXISTS return_reason text,
              ADD COLUMN IF NOT EXISTS withdraw_reason text,
              ADD COLUMN IF NOT EXISTS candidate_token_hash text,
              ADD COLUMN IF NOT EXISTS acceptance_evidence jsonb,
              ADD COLUMN IF NOT EXISTS replaces_offer_id uuid,
              ADD COLUMN IF NOT EXISTS hired_at timestamptz,
              ADD COLUMN IF NOT EXISTS onboarding_process_id uuid,
              ADD COLUMN IF NOT EXISTS created_by_user_id uuid,
              ADD COLUMN IF NOT EXISTS submitted_at timestamptz,
              ADD COLUMN IF NOT EXISTS approved_at timestamptz,
              ADD COLUMN IF NOT EXISTS approved_by_user_id uuid;
            DO $$ BEGIN
              ALTER TABLE job_offers ADD CONSTRAINT fk_job_offers_job_requisition_id FOREIGN KEY (tenant_id, job_requisition_id) REFERENCES job_requisitions (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE job_offers ADD CONSTRAINT fk_job_offers_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE job_offers ADD CONSTRAINT fk_job_offers_document_template_id FOREIGN KEY (tenant_id, document_template_id) REFERENCES document_templates (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE job_offers ADD CONSTRAINT fk_job_offers_replaces_offer_id FOREIGN KEY (tenant_id, replaces_offer_id) REFERENCES job_offers (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE job_offers ADD CONSTRAINT fk_job_offers_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE job_offers ADD CONSTRAINT fk_job_offers_approved_by_user_id FOREIGN KEY (tenant_id, approved_by_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE job_offers ADD CONSTRAINT fk_job_offers_onboarding_process_id FOREIGN KEY (tenant_id, onboarding_process_id) REFERENCES onboarding_processes (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            CREATE INDEX IF NOT EXISTS ix_job_offers_job_requisition_id ON job_offers (tenant_id, job_requisition_id);
            CREATE INDEX IF NOT EXISTS ix_job_offers_legal_entity_id ON job_offers (tenant_id, legal_entity_id);
            CREATE INDEX IF NOT EXISTS ix_job_offers_document_template_id ON job_offers (tenant_id, document_template_id);
            CREATE INDEX IF NOT EXISTS ix_job_offers_replaces_offer_id ON job_offers (tenant_id, replaces_offer_id);
            CREATE INDEX IF NOT EXISTS ix_job_offers_onboarding_process_id ON job_offers (tenant_id, onboarding_process_id);
            CREATE INDEX IF NOT EXISTS ix_job_offers_created_by_user_id ON job_offers (tenant_id, created_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_job_offers_approved_by_user_id ON job_offers (tenant_id, approved_by_user_id);
            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('reclutamiento.oferta_vencimiento_dias', 'recruiting', 'Vencimiento de la oferta (días)', 'ENT-5 · RN-ENT-05 · Días que tiene el candidato para responder la oferta desde su envío; sin respuesta, la oferta pasa a «Vencida» y la posición queda libre. Valor del producto, ajustable por la organización.', 'integer', '7'::jsonb, ARRAY['organization','legal_entity'], NULL),
              ('reclutamiento.comunicacion_cierre', 'recruiting', 'Aviso de cierre a los demás candidatos', 'ENT-6 · Al contratar, qué reciben los demás candidatos activos de la vacante: un correo de cierre o ningún aviso.', 'select', '"email"'::jsonb, ARRAY['organization','legal_entity'], '["email", "none"]'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            INSERT INTO permissions (code, module_code, resource, action, kind, is_sensitive, description) VALUES
              ('recruiting.scorecard_templates.view', 'recruiting', 'scorecard_templates', 'view', 'action', false, 'Ver guías y formularios de entrevista'),
              ('recruiting.scorecard_templates.create', 'recruiting', 'scorecard_templates', 'create', 'action', false, 'Crear guías y formularios de entrevista'),
              ('recruiting.scorecard_templates.update', 'recruiting', 'scorecard_templates', 'update', 'action', false, 'Editar, publicar y retirar guías y formularios de entrevista')
            ON CONFLICT (code) DO NOTHING;
            INSERT INTO system_role_permissions (role_code, permission_code, scope) VALUES
              ('admin_empresa', 'recruiting.scorecard_templates.view', 'organization'),
              ('admin_empresa', 'recruiting.scorecard_templates.create', 'organization'),
              ('admin_empresa', 'recruiting.scorecard_templates.update', 'organization'),
              ('rrhh', 'recruiting.scorecard_templates.view', 'organization'),
              ('rrhh', 'recruiting.scorecard_templates.create', 'organization'),
              ('rrhh', 'recruiting.scorecard_templates.update', 'organization'),
              ('recruiter', 'recruiting.scorecard_templates.view', 'organization'),
              ('recruiter', 'recruiting.scorecard_templates.create', 'organization'),
              ('recruiter', 'recruiting.scorecard_templates.update', 'organization'),
              ('manager', 'recruiting.scorecard_templates.view', 'team')
            ON CONFLICT DO NOTHING;
            INSERT INTO role_permissions (tenant_id, role_id, permission_code, scope)
            SELECT r.tenant_id, r.id, srp.permission_code, srp.scope
              FROM roles r
              JOIN system_role_permissions srp ON srp.role_code = r.system_role_code
             WHERE srp.permission_code LIKE 'recruiting.scorecard_templates.%'
               AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.tenant_id = r.tenant_id AND rp.role_id = r.id AND rp.permission_code = srp.permission_code);
SQL);
    }

    public function down(): void
    {
        // Sin reversa: entrevistas, evaluaciones y ofertas son historia del proceso de selección.
    }
};
