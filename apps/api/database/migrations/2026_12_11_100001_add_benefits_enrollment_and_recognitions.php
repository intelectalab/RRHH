<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * BNF-1 a BNF-5 · Beneficios y REC-1 a REC-4 · Reconocimientos:
 *  - benefits: empresa, legal o de la empresa, naturaleza remunerativa, conceptos de copago y de aporte, aprobación,
 *    dependientes, cupos, valor visible y archivo; benefit_plans (planes o niveles); reglas por puesto y subunidades;
 *    ventanas de inscripción; inscripciones con aceptación del descuento, excepción, evento de vida, decisión y fin;
 *    dependientes cubiertos tomados de los derechohabientes (RN-BNF-06).
 *  - company_values y recognition_badges con estado (se desactivan sin perder historial); la insignia pertenece a un
 *    valor; recognitions con empresa, emisor y moderación (RN-REC-03); comentarios del muro.
 *  - parámetros beneficios.* y reconocimientos.*; conceptos dscto_beneficio y aporte_beneficio (paquete de país).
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
-- benefits
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS legal_entity_id uuid;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS is_legal boolean NOT NULL DEFAULT false;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS is_remunerative boolean NOT NULL DEFAULT false;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS employer_payroll_concept_id uuid;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS requires_approval boolean NOT NULL DEFAULT false;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS allows_dependents boolean NOT NULL DEFAULT false;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS max_dependents smallint;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS capacity integer;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS show_value boolean NOT NULL DEFAULT true;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS usage_instructions text;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS archived_at timestamptz;
ALTER TABLE benefits ADD COLUMN IF NOT EXISTS archive_reason text;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_benefits_legal_entity_id') THEN ALTER TABLE benefits ADD CONSTRAINT fk_benefits_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_benefits_employer_payroll_concept_id') THEN ALTER TABLE benefits ADD CONSTRAINT fk_benefits_employer_payroll_concept_id FOREIGN KEY (tenant_id, employer_payroll_concept_id) REFERENCES payroll_concepts (tenant_id, id); END IF; END $$;
CREATE INDEX IF NOT EXISTS ix_benefits_legal_entity_id ON benefits (tenant_id, legal_entity_id);
CREATE INDEX IF NOT EXISTS ix_benefits_employer_payroll_concept_id ON benefits (tenant_id, employer_payroll_concept_id);
-- benefit_plans
CREATE TABLE IF NOT EXISTS benefit_plans (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  benefit_id uuid NOT NULL,
  code text NOT NULL,
  name text NOT NULL,
  description text,
  cost_employer numeric(14,2),
  cost_employee numeric(14,2),
  currency char(3),
  sort_order smallint NOT NULL DEFAULT 0,
  status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  deleted_at timestamptz,
  lock_version integer NOT NULL DEFAULT 1,
  CONSTRAINT uq_benefit_plans_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT fk_benefit_plans_benefit_id FOREIGN KEY (tenant_id, benefit_id) REFERENCES benefits (tenant_id, id)
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_benefit_plans_benefit_id_code ON benefit_plans (tenant_id, benefit_id, code) WHERE deleted_at IS NULL;
ALTER TABLE benefit_plans ENABLE ROW LEVEL SECURITY;
ALTER TABLE benefit_plans FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS tenant_isolation ON benefit_plans;
CREATE POLICY tenant_isolation ON benefit_plans USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
DROP TRIGGER IF EXISTS trg_benefit_plans_touch ON benefit_plans;
CREATE TRIGGER trg_benefit_plans_touch BEFORE UPDATE ON benefit_plans FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
-- benefit_eligibility_rules
ALTER TABLE benefit_eligibility_rules ADD COLUMN IF NOT EXISTS include_subunits boolean NOT NULL DEFAULT true;
ALTER TABLE benefit_eligibility_rules ADD COLUMN IF NOT EXISTS job_profile_id uuid;
ALTER TABLE benefit_eligibility_rules ADD COLUMN IF NOT EXISTS worker_category text;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_benefit_eligibility_rules_job_profile_id') THEN ALTER TABLE benefit_eligibility_rules ADD CONSTRAINT fk_benefit_eligibility_rules_job_profile_id FOREIGN KEY (tenant_id, job_profile_id) REFERENCES job_profiles (tenant_id, id); END IF; END $$;
CREATE INDEX IF NOT EXISTS ix_benefit_eligibility_rules_job_profile_id ON benefit_eligibility_rules (tenant_id, job_profile_id);
-- benefit_enrollment_windows
CREATE TABLE IF NOT EXISTS benefit_enrollment_windows (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  benefit_id uuid,
  legal_entity_id uuid,
  name text NOT NULL,
  opens_on date NOT NULL,
  closes_on date NOT NULL,
  status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  deleted_at timestamptz,
  CONSTRAINT uq_benefit_enrollment_windows_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT ck_benefit_enrollment_windows_1 CHECK (closes_on >= opens_on),
  CONSTRAINT fk_benefit_enrollment_windows_benefit_id FOREIGN KEY (tenant_id, benefit_id) REFERENCES benefits (tenant_id, id),
  CONSTRAINT fk_benefit_enrollment_windows_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id)
);
CREATE INDEX IF NOT EXISTS ix_benefit_enrollment_windows_benefit_id ON benefit_enrollment_windows (tenant_id, benefit_id);
CREATE INDEX IF NOT EXISTS ix_benefit_enrollment_windows_legal_entity_id ON benefit_enrollment_windows (tenant_id, legal_entity_id);
ALTER TABLE benefit_enrollment_windows ENABLE ROW LEVEL SECURITY;
ALTER TABLE benefit_enrollment_windows FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS tenant_isolation ON benefit_enrollment_windows;
CREATE POLICY tenant_isolation ON benefit_enrollment_windows USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
DROP TRIGGER IF EXISTS trg_benefit_enrollment_windows_touch ON benefit_enrollment_windows;
CREATE TRIGGER trg_benefit_enrollment_windows_touch BEFORE UPDATE ON benefit_enrollment_windows FOR EACH ROW EXECUTE FUNCTION set_updated_at();
-- benefit_enrollments
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS benefit_plan_id uuid;
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS cost_accepted_at timestamptz;
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS cost_acceptance_text text;
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS outside_window boolean NOT NULL DEFAULT false;
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS life_event text CHECK (life_event IN ('hire','birth','marriage','other'));
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS exception_reason text;
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS requested_by_user_id uuid;
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS decided_by_user_id uuid;
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS decided_at timestamptz;
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS decision_reason text;
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS end_reason text;
ALTER TABLE benefit_enrollments ADD COLUMN IF NOT EXISTS ended_by text CHECK (ended_by IN ('manual','eligibility','termination'));
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_benefit_enrollments_benefit_plan_id') THEN ALTER TABLE benefit_enrollments ADD CONSTRAINT fk_benefit_enrollments_benefit_plan_id FOREIGN KEY (tenant_id, benefit_plan_id) REFERENCES benefit_plans (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_benefit_enrollments_requested_by_user_id') THEN ALTER TABLE benefit_enrollments ADD CONSTRAINT fk_benefit_enrollments_requested_by_user_id FOREIGN KEY (tenant_id, requested_by_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_benefit_enrollments_decided_by_user_id') THEN ALTER TABLE benefit_enrollments ADD CONSTRAINT fk_benefit_enrollments_decided_by_user_id FOREIGN KEY (tenant_id, decided_by_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
CREATE INDEX IF NOT EXISTS ix_benefit_enrollments_benefit_plan_id ON benefit_enrollments (tenant_id, benefit_plan_id);
CREATE INDEX IF NOT EXISTS ix_benefit_enrollments_requested_by_user_id ON benefit_enrollments (tenant_id, requested_by_user_id);
CREATE INDEX IF NOT EXISTS ix_benefit_enrollments_decided_by_user_id ON benefit_enrollments (tenant_id, decided_by_user_id);
-- benefit_enrollment_dependents
CREATE TABLE IF NOT EXISTS benefit_enrollment_dependents (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  benefit_enrollment_id uuid NOT NULL,
  dependent_id uuid NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT uq_benefit_enrollment_dependents_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT uq_benefit_enrollment_dependents_benefit_enrollment_id_4a33c3ff UNIQUE (tenant_id, benefit_enrollment_id, dependent_id),
  CONSTRAINT fk_benefit_enrollment_dependents_benefit_enrollment_id FOREIGN KEY (tenant_id, benefit_enrollment_id) REFERENCES benefit_enrollments (tenant_id, id),
  CONSTRAINT fk_benefit_enrollment_dependents_dependent_id FOREIGN KEY (tenant_id, dependent_id) REFERENCES dependents (tenant_id, id)
);
CREATE INDEX IF NOT EXISTS ix_benefit_enrollment_dependents_dependent_id ON benefit_enrollment_dependents (tenant_id, dependent_id);
ALTER TABLE benefit_enrollment_dependents ENABLE ROW LEVEL SECURITY;
ALTER TABLE benefit_enrollment_dependents FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS tenant_isolation ON benefit_enrollment_dependents;
CREATE POLICY tenant_isolation ON benefit_enrollment_dependents USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
DROP TRIGGER IF EXISTS trg_benefit_enrollment_dependents_touch ON benefit_enrollment_dependents;
CREATE TRIGGER trg_benefit_enrollment_dependents_touch BEFORE UPDATE ON benefit_enrollment_dependents FOR EACH ROW EXECUTE FUNCTION set_updated_at();
-- company_values
ALTER TABLE company_values ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','inactive'));
ALTER TABLE company_values ADD COLUMN IF NOT EXISTS lock_version integer NOT NULL DEFAULT 1;
-- recognition_badges
ALTER TABLE recognition_badges ADD COLUMN IF NOT EXISTS company_value_id uuid;
ALTER TABLE recognition_badges ADD COLUMN IF NOT EXISTS icon text;
ALTER TABLE recognition_badges ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','inactive'));
ALTER TABLE recognition_badges ADD COLUMN IF NOT EXISTS lock_version integer NOT NULL DEFAULT 1;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_recognition_badges_company_value_id') THEN ALTER TABLE recognition_badges ADD CONSTRAINT fk_recognition_badges_company_value_id FOREIGN KEY (tenant_id, company_value_id) REFERENCES company_values (tenant_id, id); END IF; END $$;
CREATE INDEX IF NOT EXISTS ix_recognition_badges_company_value_id ON recognition_badges (tenant_id, company_value_id);
-- recognitions
ALTER TABLE recognitions ADD COLUMN IF NOT EXISTS giver_employment_id uuid;
ALTER TABLE recognitions ADD COLUMN IF NOT EXISTS legal_entity_id uuid;
ALTER TABLE recognitions ADD COLUMN IF NOT EXISTS hidden_at timestamptz;
ALTER TABLE recognitions ADD COLUMN IF NOT EXISTS hidden_by_user_id uuid;
ALTER TABLE recognitions ADD COLUMN IF NOT EXISTS hidden_reason text;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_recognitions_giver_employment_id') THEN ALTER TABLE recognitions ADD CONSTRAINT fk_recognitions_giver_employment_id FOREIGN KEY (tenant_id, giver_employment_id) REFERENCES employments (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_recognitions_legal_entity_id') THEN ALTER TABLE recognitions ADD CONSTRAINT fk_recognitions_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_recognitions_hidden_by_user_id') THEN ALTER TABLE recognitions ADD CONSTRAINT fk_recognitions_hidden_by_user_id FOREIGN KEY (tenant_id, hidden_by_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
CREATE INDEX IF NOT EXISTS ix_recognitions_giver_employment_id ON recognitions (tenant_id, giver_employment_id);
CREATE INDEX IF NOT EXISTS ix_recognitions_legal_entity_id ON recognitions (tenant_id, legal_entity_id);
CREATE INDEX IF NOT EXISTS ix_recognitions_hidden_by_user_id ON recognitions (tenant_id, hidden_by_user_id);
-- recognition_recipients
ALTER TABLE recognition_recipients ADD COLUMN IF NOT EXISTS org_unit_id uuid;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_recognition_recipients_org_unit_id') THEN ALTER TABLE recognition_recipients ADD CONSTRAINT fk_recognition_recipients_org_unit_id FOREIGN KEY (tenant_id, org_unit_id) REFERENCES org_units (tenant_id, id); END IF; END $$;
CREATE INDEX IF NOT EXISTS ix_recognition_recipients_org_unit_id ON recognition_recipients (tenant_id, org_unit_id);
-- recognition_reactions
-- recognition_comments
CREATE TABLE IF NOT EXISTS recognition_comments (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  recognition_id uuid NOT NULL,
  user_id uuid NOT NULL,
  body text NOT NULL,
  hidden_at timestamptz,
  hidden_by_user_id uuid,
  hidden_reason text,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  deleted_at timestamptz,
  CONSTRAINT uq_recognition_comments_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT fk_recognition_comments_recognition_id FOREIGN KEY (tenant_id, recognition_id) REFERENCES recognitions (tenant_id, id),
  CONSTRAINT fk_recognition_comments_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id),
  CONSTRAINT fk_recognition_comments_hidden_by_user_id FOREIGN KEY (tenant_id, hidden_by_user_id) REFERENCES users (tenant_id, id)
);
CREATE INDEX IF NOT EXISTS ix_recognition_comments_recognition_id ON recognition_comments (tenant_id, recognition_id);
CREATE INDEX IF NOT EXISTS ix_recognition_comments_user_id ON recognition_comments (tenant_id, user_id);
CREATE INDEX IF NOT EXISTS ix_recognition_comments_hidden_by_user_id ON recognition_comments (tenant_id, hidden_by_user_id);
ALTER TABLE recognition_comments ENABLE ROW LEVEL SECURITY;
ALTER TABLE recognition_comments FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS tenant_isolation ON recognition_comments;
CREATE POLICY tenant_isolation ON recognition_comments USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
DROP TRIGGER IF EXISTS trg_recognition_comments_touch ON recognition_comments;
CREATE TRIGGER trg_recognition_comments_touch BEFORE UPDATE ON recognition_comments FOR EACH ROW EXECUTE FUNCTION set_updated_at();


-- Cambios de valores permitidos (no hay datos previos de estos módulos; se convierten por si acaso).
ALTER TABLE benefits DROP CONSTRAINT IF EXISTS benefits_category_check;
ALTER TABLE benefits ADD CONSTRAINT benefits_category_check CHECK (category IN ('insurance','health_plan','food','transport','education','discount','wellness','other'));
ALTER TABLE benefits DROP CONSTRAINT IF EXISTS benefits_status_check;
UPDATE benefits SET status = 'archived' WHERE status IN ('draft','inactive');
ALTER TABLE benefits ADD CONSTRAINT benefits_status_check CHECK (status IN ('active','archived'));
ALTER TABLE benefits ALTER COLUMN requires_enrollment SET DEFAULT true;
ALTER TABLE benefit_enrollments DROP CONSTRAINT IF EXISTS benefit_enrollments_status_check;
UPDATE benefit_enrollments SET status = 'requested' WHERE status = 'eligible';
UPDATE benefit_enrollments SET status = 'cancelled' WHERE status = 'waived';
ALTER TABLE benefit_enrollments ALTER COLUMN status SET DEFAULT 'requested';
ALTER TABLE benefit_enrollments ADD CONSTRAINT benefit_enrollments_status_check CHECK (status IN ('requested','active','rejected','ended','cancelled'));
-- REC-1 · Cada insignia pertenece a un valor (el módulo no tenía insignias antes de esta versión).
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM recognition_badges WHERE company_value_id IS NULL) THEN ALTER TABLE recognition_badges ALTER COLUMN company_value_id SET NOT NULL; END IF; END $$;
DROP TRIGGER IF EXISTS trg_company_values_touch ON company_values;
CREATE TRIGGER trg_company_values_touch BEFORE UPDATE ON company_values FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
DROP TRIGGER IF EXISTS trg_recognition_badges_touch ON recognition_badges;
CREATE TRIGGER trg_recognition_badges_touch BEFORE UPDATE ON recognition_badges FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();

INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
  ('beneficios.inscripcion_exige_ventana', 'benefits', 'La inscripción a beneficios se pide en una ventana', 'BNF-3 · RN-BNF-03: con verdadero, una inscripción pedida fuera de una ventana activa necesita la excepción de RRHH, salvo evento de vida (ingreso, nacimiento, matrimonio).', 'boolean', 'false'::jsonb, ARRAY['organization','legal_entity'], NULL),
  ('beneficios.colaborador_ve_valor', 'benefits', 'El colaborador ve el valor de sus beneficios', 'BNF-4: con verdadero, el portal muestra el costo para la empresa de los beneficios que lo permiten (show_value); con falso solo muestra lo que paga el trabajador.', 'boolean', 'true'::jsonb, ARRAY['organization','legal_entity'], NULL),
  ('reconocimientos.muro_activo', 'engagement', 'Muro de reconocimientos activo', 'REC-3 · RN-REC-04: con falso no hay muro y cada reconocimiento lo ven solo quien lo da, los reconocidos y sus jefes.', 'boolean', 'true'::jsonb, ARRAY['organization'], NULL),
  ('reconocimientos.muro_por_empresa', 'engagement', 'Muro segmentado por empresa', 'REC-3: con verdadero, cada colaborador ve en el muro solo los reconocimientos de su empresa.', 'boolean', 'false'::jsonb, ARRAY['organization'], NULL)
ON CONFLICT (code) DO NOTHING;
SQL);
    }

    public function down(): void
    {
        // Solo hacia adelante (docs/16 §4).
    }
};
