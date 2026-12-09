<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ONB-6 · Evaluación del periodo de prueba (RN-ONB-10):
 *  - probation_reviews: evaluación del jefe con recomendación y decisión registrada por una persona de RRHH.
 *  - onboarding_templates.probation_review_template_id: formulario breve (de los formularios de DES-2).
 *  - parámetro onboarding.evaluacion_prueba_anticipacion_dias.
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
            ALTER TABLE onboarding_templates ADD COLUMN IF NOT EXISTS probation_review_template_id uuid;
            CREATE INDEX IF NOT EXISTS ix_onboarding_templates_probation_review_template_id ON onboarding_templates (tenant_id, probation_review_template_id);

            CREATE TABLE IF NOT EXISTS probation_reviews (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              employment_id uuid NOT NULL,
              onboarding_process_id uuid,
              manager_employment_id uuid,
              probation_ends_on date NOT NULL,
              review_template_id uuid,
              onboarding_task_id uuid,
              status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','submitted','decided','cancelled')),
              answers jsonb,
              score numeric(6,3),
              recommendation text CHECK (recommendation IN ('confirm','terminate')),
              recommendation_comment text,
              submitted_by_user_id uuid,
              submitted_at timestamptz,
              decision text CHECK (decision IN ('confirm','terminate')),
              decision_reason text,
              decided_by_user_id uuid,
              decided_at timestamptz,
              cancelled_at timestamptz,
              cancellation_reason text,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_probation_reviews_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_probation_reviews_employment_id_probation_ends_on UNIQUE (tenant_id, employment_id, probation_ends_on),
              CONSTRAINT fk_probation_reviews_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id),
              CONSTRAINT fk_probation_reviews_onboarding_process_id FOREIGN KEY (tenant_id, onboarding_process_id) REFERENCES onboarding_processes (tenant_id, id),
              CONSTRAINT fk_probation_reviews_manager_employment_id FOREIGN KEY (tenant_id, manager_employment_id) REFERENCES employments (tenant_id, id),
              CONSTRAINT fk_probation_reviews_onboarding_task_id FOREIGN KEY (tenant_id, onboarding_task_id) REFERENCES onboarding_tasks (tenant_id, id),
              CONSTRAINT fk_probation_reviews_submitted_by_user_id FOREIGN KEY (tenant_id, submitted_by_user_id) REFERENCES users (tenant_id, id),
              CONSTRAINT fk_probation_reviews_decided_by_user_id FOREIGN KEY (tenant_id, decided_by_user_id) REFERENCES users (tenant_id, id),
              CONSTRAINT fk_probation_reviews_review_template_id FOREIGN KEY (tenant_id, review_template_id) REFERENCES review_templates (tenant_id, id)
            );
            COMMENT ON TABLE probation_reviews IS 'Evaluación del periodo de prueba (ONB-6, RN-ONB-10): se crea para el jefe vigente con la anticipación del parámetro onboarding.evaluacion_prueba_anticipacion_dias antes del fin del periodo de prueba; el jefe responde el formulario breve y recomienda, y una persona de RRHH registra la decisión con su autor. Ninguna regla automática confirma ni cesa.';
            CREATE INDEX IF NOT EXISTS ix_probation_reviews_onboarding_process_id ON probation_reviews (tenant_id, onboarding_process_id);
            CREATE INDEX IF NOT EXISTS ix_probation_reviews_manager_employment_id ON probation_reviews (tenant_id, manager_employment_id);
            CREATE INDEX IF NOT EXISTS ix_probation_reviews_review_template_id ON probation_reviews (tenant_id, review_template_id);
            CREATE INDEX IF NOT EXISTS ix_probation_reviews_onboarding_task_id ON probation_reviews (tenant_id, onboarding_task_id);
            CREATE INDEX IF NOT EXISTS ix_probation_reviews_submitted_by_user_id ON probation_reviews (tenant_id, submitted_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_probation_reviews_decided_by_user_id ON probation_reviews (tenant_id, decided_by_user_id);
            ALTER TABLE probation_reviews ENABLE ROW LEVEL SECURITY;
            ALTER TABLE probation_reviews FORCE ROW LEVEL SECURITY;

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_onboarding_templates_probation_review_template_id') THEN
                ALTER TABLE onboarding_templates ADD CONSTRAINT fk_onboarding_templates_probation_review_template_id FOREIGN KEY (tenant_id, probation_review_template_id) REFERENCES review_templates (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'probation_reviews' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON probation_reviews USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_probation_reviews_touch') THEN
                CREATE TRIGGER trg_probation_reviews_touch BEFORE UPDATE ON probation_reviews FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON probation_reviews TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON probation_reviews TO gestia_platform;
              END IF;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('onboarding.evaluacion_prueba_anticipacion_dias', 'onboarding', 'Aviso de la evaluación del periodo de prueba (días antes)', 'ONB-6 · RN-ONB-10: días antes del fin del periodo de prueba en que se crea la evaluación para el jefe y se le avisa. Valor de la organización.', 'integer', '15'::jsonb, ARRAY['organization','legal_entity'], '{"min": 1, "max": 90}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: las evaluaciones y decisiones registradas son historia laboral (regla 2).
    }
};
