<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CAR-1 a CAR-7 · Desarrollo, carrera, sucesión y 9-box:
 *  - development_plans: conformidad del colaborador, activación, cierre y cancelación con autor (CAR-1); puesto destino.
 *  - development_plan_actions: responsable, fechas, avance, origen (brecha, sugerida o manual) e inscripción del curso.
 *  - career_paths y career_path_steps: estado y pasos con puesto origen, bifurcaciones y rutas laterales (CAR-2).
 *  - succession_plans: estado activo, por revisar (RN-CAR-09) o archivado; succession_candidates: autor, comunicación
 *    al sucesor (RN-CAR-02) y retiro (CAR-4).
 *  - potential_questionnaires, talent_reviews, talent_review_participants y talent_review_agreements (CAR-6, CAR-7).
 *  - talent_assessments: desempeño opcional («sin datos»), sesión, cuestionario, respuestas y explicación de cada eje.
 *  - parámetros carrera.nine_box_corte_bajo_pct y carrera.nine_box_corte_alto_pct.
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
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS employee_agreed_at timestamptz;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS employee_agreed_by_user_id uuid;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS employee_agreement_comment text;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS activated_at timestamptz;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS activated_by_user_id uuid;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS completed_at timestamptz;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS completed_by_user_id uuid;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS closing_notes text;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS cancelled_at timestamptz;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS cancel_reason text;
            ALTER TABLE development_plans ADD COLUMN IF NOT EXISTS target_job_profile_id uuid;
            CREATE INDEX IF NOT EXISTS ix_development_plans_created_by_user_id ON development_plans (tenant_id, created_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_development_plans_employee_agreed_by_user_id ON development_plans (tenant_id, employee_agreed_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_development_plans_activated_by_user_id ON development_plans (tenant_id, activated_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_development_plans_completed_by_user_id ON development_plans (tenant_id, completed_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_development_plans_target_job_profile_id ON development_plans (tenant_id, target_job_profile_id);

            ALTER TABLE development_plan_actions DROP CONSTRAINT IF EXISTS development_plan_actions_action_kind_check;
            ALTER TABLE development_plan_actions ADD CONSTRAINT development_plan_actions_action_kind_check CHECK (action_kind IN ('course','mentoring','project','reading','coaching','rotation','follow_up','other'));
            ALTER TABLE development_plan_actions ADD COLUMN IF NOT EXISTS source text NOT NULL DEFAULT 'manual' CHECK (source IN ('gap','suggested','manual'));
            ALTER TABLE development_plan_actions ADD COLUMN IF NOT EXISTS owner_employment_id uuid;
            ALTER TABLE development_plan_actions ADD COLUMN IF NOT EXISTS starts_on date;
            ALTER TABLE development_plan_actions ADD COLUMN IF NOT EXISTS progress_pct smallint NOT NULL DEFAULT 0;
            ALTER TABLE development_plan_actions ADD COLUMN IF NOT EXISTS enrollment_id uuid;
            ALTER TABLE development_plan_actions ADD COLUMN IF NOT EXISTS completed_at timestamptz;
            ALTER TABLE development_plan_actions ADD COLUMN IF NOT EXISTS dropped_reason text;
            ALTER TABLE development_plan_actions ADD COLUMN IF NOT EXISTS sort_order smallint NOT NULL DEFAULT 0;
            CREATE INDEX IF NOT EXISTS ix_development_plan_actions_owner_employment_id ON development_plan_actions (tenant_id, owner_employment_id);
            CREATE INDEX IF NOT EXISTS ix_development_plan_actions_enrollment_id ON development_plan_actions (tenant_id, enrollment_id);

            ALTER TABLE career_paths ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived'));
            ALTER TABLE career_paths ADD COLUMN IF NOT EXISTS archived_at timestamptz;
            ALTER TABLE career_paths ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            CREATE INDEX IF NOT EXISTS ix_career_paths_created_by_user_id ON career_paths (tenant_id, created_by_user_id);

            ALTER TABLE career_path_steps DROP CONSTRAINT IF EXISTS uq_career_path_steps_career_path_id_step_order;
            ALTER TABLE career_path_steps ADD COLUMN IF NOT EXISTS from_job_profile_id uuid;
            ALTER TABLE career_path_steps ADD COLUMN IF NOT EXISTS is_lateral boolean NOT NULL DEFAULT false;
            ALTER TABLE career_path_steps ADD COLUMN IF NOT EXISTS requirements text;
            CREATE INDEX IF NOT EXISTS ix_career_path_steps_career_path_id ON career_path_steps (tenant_id, career_path_id);
            CREATE INDEX IF NOT EXISTS ix_career_path_steps_from_job_profile_id ON career_path_steps (tenant_id, from_job_profile_id);

            ALTER TABLE succession_plans DROP CONSTRAINT IF EXISTS succession_plans_status_check;
            UPDATE succession_plans SET status = 'archived' WHERE status = 'inactive';
            ALTER TABLE succession_plans ADD CONSTRAINT succession_plans_status_check CHECK (status IN ('active','under_review','archived'));
            ALTER TABLE succession_plans ADD COLUMN IF NOT EXISTS review_reason text;
            ALTER TABLE succession_plans ADD COLUMN IF NOT EXISTS review_flagged_at timestamptz;
            ALTER TABLE succession_plans ADD COLUMN IF NOT EXISTS archived_at timestamptz;
            ALTER TABLE succession_plans ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            CREATE INDEX IF NOT EXISTS ix_succession_plans_created_by_user_id ON succession_plans (tenant_id, created_by_user_id);

            ALTER TABLE succession_candidates ADD COLUMN IF NOT EXISTS proposed_by_user_id uuid;
            ALTER TABLE succession_candidates ADD COLUMN IF NOT EXISTS disclosed_at timestamptz;
            ALTER TABLE succession_candidates ADD COLUMN IF NOT EXISTS disclosed_by_user_id uuid;
            ALTER TABLE succession_candidates ADD COLUMN IF NOT EXISTS removed_at timestamptz;
            ALTER TABLE succession_candidates ADD COLUMN IF NOT EXISTS removed_reason text;
            CREATE INDEX IF NOT EXISTS ix_succession_candidates_proposed_by_user_id ON succession_candidates (tenant_id, proposed_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_succession_candidates_disclosed_by_user_id ON succession_candidates (tenant_id, disclosed_by_user_id);

            CREATE TABLE IF NOT EXISTS potential_questionnaires (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              name text NOT NULL,
              description text,
              criteria jsonb NOT NULL,
              low_cutoff numeric(5,2) NOT NULL,
              high_cutoff numeric(5,2) NOT NULL,
              scale_max smallint NOT NULL DEFAULT 5,
              status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
              archived_at timestamptz,
              created_by_user_id uuid,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_potential_questionnaires_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT ck_potential_questionnaires_1 CHECK (high_cutoff >= low_cutoff),
              CONSTRAINT fk_potential_questionnaires_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE potential_questionnaires IS 'Cuestionario configurable para valorar el potencial en la matriz 9-box (CAR-6): criterios con su peso y escala, y cortes que llevan el puntaje a bajo, medio o alto.';
            CREATE INDEX IF NOT EXISTS ix_potential_questionnaires_created_by_user_id ON potential_questionnaires (tenant_id, created_by_user_id);
            ALTER TABLE potential_questionnaires ENABLE ROW LEVEL SECURITY;
            ALTER TABLE potential_questionnaires FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON potential_questionnaires;
            CREATE POLICY tenant_isolation ON potential_questionnaires USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            DROP TRIGGER IF EXISTS trg_potential_questionnaires_touch ON potential_questionnaires;
            CREATE TRIGGER trg_potential_questionnaires_touch BEFORE UPDATE ON potential_questionnaires FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();

            CREATE TABLE IF NOT EXISTS talent_reviews (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              name text NOT NULL,
              org_unit_id uuid,
              performance_cycle_id uuid,
              potential_questionnaire_id uuid,
              scheduled_on date,
              status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','in_session','closed')),
              started_at timestamptz,
              closed_at timestamptz,
              closed_by_user_id uuid,
              created_by_user_id uuid,
              summary text,
              snapshot jsonb,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_talent_reviews_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_talent_reviews_org_unit_id FOREIGN KEY (tenant_id, org_unit_id) REFERENCES org_units (tenant_id, id),
              CONSTRAINT fk_talent_reviews_performance_cycle_id FOREIGN KEY (tenant_id, performance_cycle_id) REFERENCES performance_cycles (tenant_id, id),
              CONSTRAINT fk_talent_reviews_potential_questionnaire_id FOREIGN KEY (tenant_id, potential_questionnaire_id) REFERENCES potential_questionnaires (tenant_id, id),
              CONSTRAINT fk_talent_reviews_closed_by_user_id FOREIGN KEY (tenant_id, closed_by_user_id) REFERENCES users (tenant_id, id),
              CONSTRAINT fk_talent_reviews_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE talent_reviews IS 'Sesión de revisión de talento por unidad (CAR-7) con 9-box, sucesión y planes de desarrollo. Al cerrarse guarda una foto de los datos tal como estaban; solo la ven sus participantes. -- SENSIBLE: acceso por permiso de campo y registrado en data_access_logs.';
            CREATE INDEX IF NOT EXISTS ix_talent_reviews_org_unit_id ON talent_reviews (tenant_id, org_unit_id);
            CREATE INDEX IF NOT EXISTS ix_talent_reviews_performance_cycle_id ON talent_reviews (tenant_id, performance_cycle_id);
            CREATE INDEX IF NOT EXISTS ix_talent_reviews_potential_questionnaire_id ON talent_reviews (tenant_id, potential_questionnaire_id);
            CREATE INDEX IF NOT EXISTS ix_talent_reviews_closed_by_user_id ON talent_reviews (tenant_id, closed_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_talent_reviews_created_by_user_id ON talent_reviews (tenant_id, created_by_user_id);
            ALTER TABLE talent_reviews ENABLE ROW LEVEL SECURITY;
            ALTER TABLE talent_reviews FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON talent_reviews;
            CREATE POLICY tenant_isolation ON talent_reviews USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            DROP TRIGGER IF EXISTS trg_talent_reviews_touch ON talent_reviews;
            CREATE TRIGGER trg_talent_reviews_touch BEFORE UPDATE ON talent_reviews FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();

            CREATE TABLE IF NOT EXISTS talent_review_participants (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              talent_review_id uuid NOT NULL,
              user_id uuid NOT NULL,
              role text NOT NULL DEFAULT 'member' CHECK (role IN ('facilitator','member')),
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_talent_review_participants_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_talent_review_participants_talent_review_id_user_id UNIQUE (tenant_id, talent_review_id, user_id),
              CONSTRAINT fk_talent_review_participants_talent_review_id FOREIGN KEY (tenant_id, talent_review_id) REFERENCES talent_reviews (tenant_id, id),
              CONSTRAINT fk_talent_review_participants_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE talent_review_participants IS 'Participantes autorizados de una sesión de revisión de talento.';
            CREATE INDEX IF NOT EXISTS ix_talent_review_participants_user_id ON talent_review_participants (tenant_id, user_id);
            ALTER TABLE talent_review_participants ENABLE ROW LEVEL SECURITY;
            ALTER TABLE talent_review_participants FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON talent_review_participants;
            CREATE POLICY tenant_isolation ON talent_review_participants USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            DROP TRIGGER IF EXISTS trg_talent_review_participants_touch ON talent_review_participants;
            CREATE TRIGGER trg_talent_review_participants_touch BEFORE UPDATE ON talent_review_participants FOR EACH ROW EXECUTE FUNCTION set_updated_at();

            CREATE TABLE IF NOT EXISTS talent_review_agreements (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              talent_review_id uuid NOT NULL,
              employment_id uuid,
              description text NOT NULL,
              owner_user_id uuid NOT NULL,
              due_on date,
              hr_task_id uuid,
              created_by_user_id uuid,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_talent_review_agreements_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_talent_review_agreements_talent_review_id FOREIGN KEY (tenant_id, talent_review_id) REFERENCES talent_reviews (tenant_id, id),
              CONSTRAINT fk_talent_review_agreements_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id),
              CONSTRAINT fk_talent_review_agreements_owner_user_id FOREIGN KEY (tenant_id, owner_user_id) REFERENCES users (tenant_id, id),
              CONSTRAINT fk_talent_review_agreements_hr_task_id FOREIGN KEY (tenant_id, hr_task_id) REFERENCES hr_tasks (tenant_id, id),
              CONSTRAINT fk_talent_review_agreements_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE talent_review_agreements IS 'Acuerdos de una sesión de revisión de talento: cada uno genera una tarea con responsable y seguimiento.';
            CREATE INDEX IF NOT EXISTS ix_talent_review_agreements_talent_review_id ON talent_review_agreements (tenant_id, talent_review_id);
            CREATE INDEX IF NOT EXISTS ix_talent_review_agreements_employment_id ON talent_review_agreements (tenant_id, employment_id);
            CREATE INDEX IF NOT EXISTS ix_talent_review_agreements_owner_user_id ON talent_review_agreements (tenant_id, owner_user_id);
            CREATE INDEX IF NOT EXISTS ix_talent_review_agreements_hr_task_id ON talent_review_agreements (tenant_id, hr_task_id);
            CREATE INDEX IF NOT EXISTS ix_talent_review_agreements_created_by_user_id ON talent_review_agreements (tenant_id, created_by_user_id);
            ALTER TABLE talent_review_agreements ENABLE ROW LEVEL SECURITY;
            ALTER TABLE talent_review_agreements FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON talent_review_agreements;
            CREATE POLICY tenant_isolation ON talent_review_agreements USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            DROP TRIGGER IF EXISTS trg_talent_review_agreements_touch ON talent_review_agreements;
            CREATE TRIGGER trg_talent_review_agreements_touch BEFORE UPDATE ON talent_review_agreements FOR EACH ROW EXECUTE FUNCTION set_updated_at();


            ALTER TABLE talent_assessments ALTER COLUMN performance_score DROP NOT NULL;
            ALTER TABLE talent_assessments ADD COLUMN IF NOT EXISTS talent_review_id uuid;
            ALTER TABLE talent_assessments ADD COLUMN IF NOT EXISTS potential_questionnaire_id uuid;
            ALTER TABLE talent_assessments ADD COLUMN IF NOT EXISTS potential_answers jsonb;
            ALTER TABLE talent_assessments ADD COLUMN IF NOT EXISTS performance_explanation jsonb;
            ALTER TABLE talent_assessments ADD COLUMN IF NOT EXISTS potential_explanation jsonb;
            ALTER TABLE talent_assessments ADD COLUMN IF NOT EXISTS performance_override_reason text;
            ALTER TABLE talent_assessments ADD COLUMN IF NOT EXISTS org_unit_id uuid;
            CREATE INDEX IF NOT EXISTS ix_talent_assessments_talent_review_id ON talent_assessments (tenant_id, talent_review_id);
            CREATE INDEX IF NOT EXISTS ix_talent_assessments_potential_questionnaire_id ON talent_assessments (tenant_id, potential_questionnaire_id);
            CREATE INDEX IF NOT EXISTS ix_talent_assessments_org_unit_id ON talent_assessments (tenant_id, org_unit_id);

            DO $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_development_plans_created_by_user_id') THEN
                ALTER TABLE development_plans ADD CONSTRAINT fk_development_plans_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_development_plans_employee_agreed_by_user_id') THEN
                ALTER TABLE development_plans ADD CONSTRAINT fk_development_plans_employee_agreed_by_user_id FOREIGN KEY (tenant_id, employee_agreed_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_development_plans_activated_by_user_id') THEN
                ALTER TABLE development_plans ADD CONSTRAINT fk_development_plans_activated_by_user_id FOREIGN KEY (tenant_id, activated_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_development_plans_completed_by_user_id') THEN
                ALTER TABLE development_plans ADD CONSTRAINT fk_development_plans_completed_by_user_id FOREIGN KEY (tenant_id, completed_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_development_plans_target_job_profile_id') THEN
                ALTER TABLE development_plans ADD CONSTRAINT fk_development_plans_target_job_profile_id FOREIGN KEY (tenant_id, target_job_profile_id) REFERENCES job_profiles (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_development_plan_actions_owner_employment_id') THEN
                ALTER TABLE development_plan_actions ADD CONSTRAINT fk_development_plan_actions_owner_employment_id FOREIGN KEY (tenant_id, owner_employment_id) REFERENCES employments (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_development_plan_actions_enrollment_id') THEN
                ALTER TABLE development_plan_actions ADD CONSTRAINT fk_development_plan_actions_enrollment_id FOREIGN KEY (tenant_id, enrollment_id) REFERENCES enrollments (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_career_paths_created_by_user_id') THEN
                ALTER TABLE career_paths ADD CONSTRAINT fk_career_paths_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_career_path_steps_from_job_profile_id') THEN
                ALTER TABLE career_path_steps ADD CONSTRAINT fk_career_path_steps_from_job_profile_id FOREIGN KEY (tenant_id, from_job_profile_id) REFERENCES job_profiles (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_succession_plans_created_by_user_id') THEN
                ALTER TABLE succession_plans ADD CONSTRAINT fk_succession_plans_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_succession_candidates_proposed_by_user_id') THEN
                ALTER TABLE succession_candidates ADD CONSTRAINT fk_succession_candidates_proposed_by_user_id FOREIGN KEY (tenant_id, proposed_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_succession_candidates_disclosed_by_user_id') THEN
                ALTER TABLE succession_candidates ADD CONSTRAINT fk_succession_candidates_disclosed_by_user_id FOREIGN KEY (tenant_id, disclosed_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_talent_assessments_talent_review_id') THEN
                ALTER TABLE talent_assessments ADD CONSTRAINT fk_talent_assessments_talent_review_id FOREIGN KEY (tenant_id, talent_review_id) REFERENCES talent_reviews (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_talent_assessments_potential_questionnaire_id') THEN
                ALTER TABLE talent_assessments ADD CONSTRAINT fk_talent_assessments_potential_questionnaire_id FOREIGN KEY (tenant_id, potential_questionnaire_id) REFERENCES potential_questionnaires (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_talent_assessments_org_unit_id') THEN
                ALTER TABLE talent_assessments ADD CONSTRAINT fk_talent_assessments_org_unit_id FOREIGN KEY (tenant_id, org_unit_id) REFERENCES org_units (tenant_id, id);
              END IF;

            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('carrera.nine_box_corte_bajo_pct', 'careers', 'Matriz 9-box: corte de desempeño bajo (%)', 'CAR-6 · Posición del resultado publicado dentro de su escala (0 % = mínimo, 100 % = máximo) por debajo de la cual el eje de desempeño es «bajo». Criterio de la organización, no legal; por validar con RRHH.', 'integer', '40'::jsonb, ARRAY['organization'], '{"min": 1, "max": 99}'::jsonb),
              ('carrera.nine_box_corte_alto_pct', 'careers', 'Matriz 9-box: corte de desempeño alto (%)', 'CAR-6 · Posición del resultado publicado dentro de su escala desde la cual el eje de desempeño es «alto»; entre ambos cortes es «medio». Criterio de la organización, no legal; por validar con RRHH.', 'integer', '75'::jsonb, ARRAY['organization'], '{"min": 1, "max": 100}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin vuelta atrás: las tablas y columnas de carrera y sucesión no se borran.
    }
};
