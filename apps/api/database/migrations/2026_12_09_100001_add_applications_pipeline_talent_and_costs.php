<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATS-4 a ATS-9 · Formulario de postulación por vacante, postulación pública con consentimiento y seguimiento,
 * preguntas filtro que marcan para revisión, acciones automáticas por etapa, ficha del candidato con texto del CV y
 * habilidades para la base de talento, referidos ligados a su postulación y costos de reclutamiento por vacante.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE pipeline_stages ADD COLUMN IF NOT EXISTS automation jsonb;
            ALTER TABLE job_requisitions ADD COLUMN IF NOT EXISTS application_form jsonb;
            ALTER TABLE candidates
              ADD COLUMN IF NOT EXISTS cv_text text,
              ADD COLUMN IF NOT EXISTS skills text[],
              ADD COLUMN IF NOT EXISTS years_experience smallint,
              ADD COLUMN IF NOT EXISTS talent_pool_opt_in boolean NOT NULL DEFAULT false,
              ADD COLUMN IF NOT EXISTS accommodation_needs_enc text,
              ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            DO $$ BEGIN
              ALTER TABLE candidates ADD CONSTRAINT fk_candidates_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            CREATE INDEX IF NOT EXISTS ix_candidates_created_by_user_id ON candidates (tenant_id, created_by_user_id);
            ALTER TABLE applications
              ADD COLUMN IF NOT EXISTS source text,
              ADD COLUMN IF NOT EXISTS is_internal boolean NOT NULL DEFAULT false,
              ADD COLUMN IF NOT EXISTS flagged_for_review boolean NOT NULL DEFAULT false,
              ADD COLUMN IF NOT EXISTS review_flags jsonb,
              ADD COLUMN IF NOT EXISTS tracking_token_hash text,
              ADD COLUMN IF NOT EXISTS stage_entered_at timestamptz,
              ADD COLUMN IF NOT EXISTS rejected_at timestamptz,
              ADD COLUMN IF NOT EXISTS rejection_message text,
              ADD COLUMN IF NOT EXISTS withdrawn_at timestamptz,
              ADD COLUMN IF NOT EXISTS withdrawal_reason text,
              ADD COLUMN IF NOT EXISTS manager_notified_at timestamptz,
              ADD COLUMN IF NOT EXISTS consent_id uuid,
              ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            DO $$ BEGIN
              ALTER TABLE applications ADD CONSTRAINT fk_applications_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE applications ADD CONSTRAINT fk_applications_consent_id FOREIGN KEY (tenant_id, consent_id) REFERENCES consents (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            CREATE INDEX IF NOT EXISTS ix_applications_consent_id ON applications (tenant_id, consent_id);
            CREATE INDEX IF NOT EXISTS ix_applications_created_by_user_id ON applications (tenant_id, created_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_applications_tracking_token_hash ON applications (tenant_id, tracking_token_hash);
            ALTER TABLE referrals
              ADD COLUMN IF NOT EXISTS application_id uuid,
              ADD COLUMN IF NOT EXISTS note text;
            DO $$ BEGIN
              ALTER TABLE referrals ADD CONSTRAINT fk_referrals_application_id FOREIGN KEY (tenant_id, application_id) REFERENCES applications (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            CREATE INDEX IF NOT EXISTS ix_referrals_application_id ON referrals (tenant_id, application_id);
            CREATE TABLE IF NOT EXISTS requisition_costs (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              job_requisition_id uuid NOT NULL,
              concept text NOT NULL,
              category text NOT NULL DEFAULT 'other' CHECK (category IN ('job_board','agency','assessment','advertising','referral_bonus','other')),
              amount numeric(14,2) NOT NULL,
              currency char(3),
              incurred_on date NOT NULL,
              created_by_user_id uuid,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_requisition_costs_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_requisition_costs_job_requisition_id FOREIGN KEY (tenant_id, job_requisition_id) REFERENCES job_requisitions (tenant_id, id),
              CONSTRAINT fk_requisition_costs_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE requisition_costs IS 'Costos de reclutamiento de una vacante (avisos, agencia, pruebas) para medir el costo por contratación (ATS-9).';
            CREATE INDEX IF NOT EXISTS ix_requisition_costs_job_requisition_id ON requisition_costs (tenant_id, job_requisition_id);
            CREATE INDEX IF NOT EXISTS ix_requisition_costs_created_by_user_id ON requisition_costs (tenant_id, created_by_user_id);
            ALTER TABLE requisition_costs ENABLE ROW LEVEL SECURITY;
            ALTER TABLE requisition_costs FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'requisition_costs' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON requisition_costs USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_requisition_costs_touch') THEN
                CREATE TRIGGER trg_requisition_costs_touch BEFORE UPDATE ON requisition_costs FOR EACH ROW EXECUTE FUNCTION set_updated_at();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON requisition_costs TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON requisition_costs TO gestia_platform;
              END IF;
            END $$;
            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('reclutamiento.aviso_jefe_postulacion_interna', 'recruiting', 'Aviso al jefe actual por una postulación interna', 'ATS-8 · Etapa desde la que se avisa al jefe actual de un colaborador que postuló a una vacante interna; antes, la postulación es confidencial frente a él. «never» = no se le avisa.', 'select', '"offer"'::jsonb, ARRAY['organization','legal_entity'], '["screening", "interview", "assessment", "references", "offer", "hired", "never"]'::jsonb),
              ('reclutamiento.recompensa_referido', 'recruiting', 'Reconocimiento por referido contratado', 'ATS-8 · Regla de reconocimiento que se muestra al colaborador al referir (p. ej. el bono o el beneficio que entrega la empresa). Vacío = sin reconocimiento publicado.', 'text', 'null'::jsonb, ARRAY['organization','legal_entity'], NULL)
            ON CONFLICT (code) DO NOTHING;
SQL);
    }

    public function down(): void {}
};
