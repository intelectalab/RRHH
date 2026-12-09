<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * DES-1 a DES-6 · Evaluación de desempeño: escalas y formularios versionados, formulario por nivel de puesto,
 * campañas con calendario, filtros de población y clonación, población congelada al lanzar (puesto, unidad, jefe y
 * formulario), red de evaluadores con propuesta de pares, respuestas por competencia del perfil del puesto,
 * reapertura y cancelación con motivo, cierre de la calibración, devolución, acuse e informe en el legajo.
 * Parámetros de días de gracia (RN-DES-08) y meses mínimos como jefe (RN-DES-10).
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
            ALTER TABLE rating_scales
              ADD COLUMN IF NOT EXISTS description text,
              ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived'));
            ALTER TABLE review_templates
              ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','published','archived')),
              ADD COLUMN IF NOT EXISTS version integer NOT NULL DEFAULT 1,
              ADD COLUMN IF NOT EXISTS previous_version_id uuid,
              ADD COLUMN IF NOT EXISTS published_at timestamptz;
            ALTER TABLE review_template_sections
              ADD COLUMN IF NOT EXISTS competencies_from_job_profile boolean NOT NULL DEFAULT false;
            ALTER TABLE review_template_questions
              ADD COLUMN IF NOT EXISTS help_text text;
            ALTER TABLE performance_cycles
              ADD COLUMN IF NOT EXISTS description text,
              ADD COLUMN IF NOT EXISTS other_weight numeric(5,2),
              ADD COLUMN IF NOT EXISTS cutoff_date date,
              ADD COLUMN IF NOT EXISTS evaluation_due_on date,
              ADD COLUMN IF NOT EXISTS feedback_due_on date,
              ADD COLUMN IF NOT EXISTS population_filters jsonb,
              ADD COLUMN IF NOT EXISTS cloned_from_cycle_id uuid,
              ADD COLUMN IF NOT EXISTS min_tenure_days smallint,
              ADD COLUMN IF NOT EXISTS launched_at timestamptz,
              ADD COLUMN IF NOT EXISTS evaluation_closed_at timestamptz,
              ADD COLUMN IF NOT EXISTS results_published_at timestamptz,
              ADD COLUMN IF NOT EXISTS closed_at timestamptz,
              ADD COLUMN IF NOT EXISTS cancelled_at timestamptz,
              ADD COLUMN IF NOT EXISTS cancellation_reason text;
            ALTER TABLE performance_cycle_participants
              ADD COLUMN IF NOT EXISTS job_profile_id uuid,
              ADD COLUMN IF NOT EXISTS org_unit_id uuid,
              ADD COLUMN IF NOT EXISTS review_template_id uuid,
              ADD COLUMN IF NOT EXISTS is_manual boolean NOT NULL DEFAULT false,
              ADD COLUMN IF NOT EXISTS exclusion_reason text,
              ADD COLUMN IF NOT EXISTS result_breakdown jsonb,
              ADD COLUMN IF NOT EXISTS calibrated_rating_label text,
              ADD COLUMN IF NOT EXISTS feedback_held_at timestamptz,
              ADD COLUMN IF NOT EXISTS feedback_notes text,
              ADD COLUMN IF NOT EXISTS feedback_by_user_id uuid,
              ADD COLUMN IF NOT EXISTS acknowledgement_comment text,
              ADD COLUMN IF NOT EXISTS report_document_id uuid;
            ALTER TABLE reviews
              ADD COLUMN IF NOT EXISTS nomination_status text NOT NULL DEFAULT 'approved' CHECK (nomination_status IN ('approved','proposed','rejected')),
              ADD COLUMN IF NOT EXISTS nominated_by_user_id uuid,
              ADD COLUMN IF NOT EXISTS nomination_note text,
              ADD COLUMN IF NOT EXISTS started_at timestamptz,
              ADD COLUMN IF NOT EXISTS reopened_at timestamptz,
              ADD COLUMN IF NOT EXISTS reopen_reason text,
              ADD COLUMN IF NOT EXISTS cancelled_at timestamptz,
              ADD COLUMN IF NOT EXISTS cancellation_reason text,
              ADD COLUMN IF NOT EXISTS last_reminded_at timestamptz;
            ALTER TABLE review_answers
              ALTER COLUMN review_template_question_id DROP NOT NULL,
              ADD COLUMN IF NOT EXISTS review_template_section_id uuid,
              ADD COLUMN IF NOT EXISTS competency_id uuid;
            ALTER TABLE calibration_sessions
              ADD COLUMN IF NOT EXISTS closed_at timestamptz;

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_review_templates_previous_version_id') THEN
                ALTER TABLE review_templates ADD CONSTRAINT fk_review_templates_previous_version_id FOREIGN KEY (tenant_id, previous_version_id) REFERENCES review_templates (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_performance_cycles_cloned_from_cycle_id') THEN
                ALTER TABLE performance_cycles ADD CONSTRAINT fk_performance_cycles_cloned_from_cycle_id FOREIGN KEY (tenant_id, cloned_from_cycle_id) REFERENCES performance_cycles (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_performance_cycle_participants_job_profile_id') THEN
                ALTER TABLE performance_cycle_participants ADD CONSTRAINT fk_performance_cycle_participants_job_profile_id FOREIGN KEY (tenant_id, job_profile_id) REFERENCES job_profiles (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_performance_cycle_participants_org_unit_id') THEN
                ALTER TABLE performance_cycle_participants ADD CONSTRAINT fk_performance_cycle_participants_org_unit_id FOREIGN KEY (tenant_id, org_unit_id) REFERENCES org_units (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_performance_cycle_participants_review_template_id') THEN
                ALTER TABLE performance_cycle_participants ADD CONSTRAINT fk_performance_cycle_participants_review_template_id FOREIGN KEY (tenant_id, review_template_id) REFERENCES review_templates (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_performance_cycle_participants_feedback_by_user_id') THEN
                ALTER TABLE performance_cycle_participants ADD CONSTRAINT fk_performance_cycle_participants_feedback_by_user_id FOREIGN KEY (tenant_id, feedback_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_performance_cycle_participants_report_document_id') THEN
                ALTER TABLE performance_cycle_participants ADD CONSTRAINT fk_performance_cycle_participants_report_document_id FOREIGN KEY (tenant_id, report_document_id) REFERENCES documents (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_reviews_nominated_by_user_id') THEN
                ALTER TABLE reviews ADD CONSTRAINT fk_reviews_nominated_by_user_id FOREIGN KEY (tenant_id, nominated_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_review_answers_review_template_section_id') THEN
                ALTER TABLE review_answers ADD CONSTRAINT fk_review_answers_review_template_section_id FOREIGN KEY (tenant_id, review_template_section_id) REFERENCES review_template_sections (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_review_answers_competency_id') THEN
                ALTER TABLE review_answers ADD CONSTRAINT fk_review_answers_competency_id FOREIGN KEY (tenant_id, competency_id) REFERENCES competencies (tenant_id, id);
              END IF;
            END $$;
            CREATE INDEX IF NOT EXISTS ix_review_templates_previous_version_id ON review_templates (tenant_id, previous_version_id);
            CREATE INDEX IF NOT EXISTS ix_performance_cycles_cloned_from_cycle_id ON performance_cycles (tenant_id, cloned_from_cycle_id);
            CREATE INDEX IF NOT EXISTS ix_performance_cycle_participants_job_profile_id ON performance_cycle_participants (tenant_id, job_profile_id);
            CREATE INDEX IF NOT EXISTS ix_performance_cycle_participants_org_unit_id ON performance_cycle_participants (tenant_id, org_unit_id);
            CREATE INDEX IF NOT EXISTS ix_performance_cycle_participants_review_template_id ON performance_cycle_participants (tenant_id, review_template_id);
            CREATE INDEX IF NOT EXISTS ix_performance_cycle_participants_feedback_by_user_id ON performance_cycle_participants (tenant_id, feedback_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_performance_cycle_participants_report_document_id ON performance_cycle_participants (tenant_id, report_document_id);
            CREATE INDEX IF NOT EXISTS ix_reviews_nominated_by_user_id ON reviews (tenant_id, nominated_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_review_answers_review_template_section_id ON review_answers (tenant_id, review_template_section_id);
            CREATE INDEX IF NOT EXISTS ix_review_answers_competency_id ON review_answers (tenant_id, competency_id);

            CREATE TABLE IF NOT EXISTS performance_cycle_templates (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              performance_cycle_id uuid NOT NULL,
              job_level_id uuid NOT NULL,
              review_template_id uuid NOT NULL,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_performance_cycle_templates_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_performance_cycle_templates_performance_cycle_id_jo_cf962975 UNIQUE (tenant_id, performance_cycle_id, job_level_id),
              CONSTRAINT fk_performance_cycle_templates_performance_cycle_id FOREIGN KEY (tenant_id, performance_cycle_id) REFERENCES performance_cycles (tenant_id, id),
              CONSTRAINT fk_performance_cycle_templates_job_level_id FOREIGN KEY (tenant_id, job_level_id) REFERENCES job_levels (tenant_id, id),
              CONSTRAINT fk_performance_cycle_templates_review_template_id FOREIGN KEY (tenant_id, review_template_id) REFERENCES review_templates (tenant_id, id)
            );
            COMMENT ON TABLE performance_cycle_templates IS 'Formulario por nivel de puesto dentro de una campaña (DES-2): quien no tiene uno para su nivel usa el de la campaña.';
            CREATE INDEX IF NOT EXISTS ix_performance_cycle_templates_job_level_id ON performance_cycle_templates (tenant_id, job_level_id);
            CREATE INDEX IF NOT EXISTS ix_performance_cycle_templates_review_template_id ON performance_cycle_templates (tenant_id, review_template_id);
            ALTER TABLE performance_cycle_templates ENABLE ROW LEVEL SECURITY;
            ALTER TABLE performance_cycle_templates FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'performance_cycle_templates' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON performance_cycle_templates USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_performance_cycle_templates_touch') THEN
                CREATE TRIGGER trg_performance_cycle_templates_touch BEFORE UPDATE ON performance_cycle_templates FOR EACH ROW EXECUTE FUNCTION set_updated_at();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON performance_cycle_templates TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON performance_cycle_templates TO gestia_platform;
              END IF;
            END $$;
            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('desempeno.dias_gracia', 'performance', 'Días de gracia de una evaluación vencida', 'RN-DES-08 · Días después de la fecha límite en que se sigue recordando al evaluador; pasado el plazo, RRHH puede pasar a calibración sin esa respuesta.', 'integer', '7'::jsonb, ARRAY['organization'], NULL),
              ('desempeno.meses_minimos_jefe', 'performance', 'Meses mínimos como jefe para evaluar solo', 'RN-DES-10 · Si el jefe del evaluado lo es desde hace menos meses que este mínimo, se propone al jefe anterior como evaluador adicional.', 'integer', '3'::jsonb, ARRAY['organization'], NULL)
            ON CONFLICT (code) DO NOTHING;
SQL);
    }

    public function down(): void
    {
        // Desempeño: no se borra en la reversión.
    }
};
