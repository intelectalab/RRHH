<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * OKR-1 a OKR-4 · CMP-1 a CMP-4 · Objetivos y competencias:
 *  - goal_cycles: fechas de definición, frecuencia de actualización, aprobación y uso de pesos (OKR-1, OKR-4).
 *  - goals: aprobación, devolución, última actualización, confianza, cierre con calificación, recordatorio y revisión.
 *  - key_results: avance calculado e hitos (OKR-2). goal_checkins: evidencia. goal_revisions: historial (RN-OKR-04).
 *  - competencies y competency_levels: familia, alcance, vigencia, archivo y versión de escala (CMP-1, RN-CMP-05).
 *  - job_profile_competency_versions: versiones del perfil de competencias de un puesto (CMP-2).
 *  - skills y employment_skills: certificaciones, escala, vigencia de la validación, nivel declarado y validado (CMP-3).
 *  - employment_competency_levels: más fuentes, escala y autor (CMP-4, RN-CMP-02).
 *  - parámetros objetivos.frecuencia_actualizacion_dias, habilidades.vigencia_validacion_meses y
 *    habilidades.aviso_vencimiento_dias.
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
            ALTER TABLE goal_cycles ADD COLUMN IF NOT EXISTS definition_ends_on date;
            ALTER TABLE goal_cycles ADD COLUMN IF NOT EXISTS checkin_frequency_days smallint;
            ALTER TABLE goal_cycles ADD COLUMN IF NOT EXISTS requires_approval boolean NOT NULL DEFAULT true;
            ALTER TABLE goal_cycles ADD COLUMN IF NOT EXISTS uses_weights boolean NOT NULL DEFAULT true;
            ALTER TABLE goal_cycles ADD COLUMN IF NOT EXISTS closed_at timestamptz;
            ALTER TABLE goal_cycles ADD COLUMN IF NOT EXISTS closed_by_user_id uuid;
            CREATE INDEX IF NOT EXISTS ix_goal_cycles_closed_by_user_id ON goal_cycles (tenant_id, closed_by_user_id);

            ALTER TABLE goals ADD COLUMN IF NOT EXISTS approved_by_user_id uuid;
            ALTER TABLE goals ADD COLUMN IF NOT EXISTS approved_at timestamptz;
            ALTER TABLE goals ADD COLUMN IF NOT EXISTS return_reason text;
            ALTER TABLE goals ADD COLUMN IF NOT EXISTS last_checkin_on date;
            ALTER TABLE goals ADD COLUMN IF NOT EXISTS confidence text CHECK (confidence IN ('low','medium','high'));
            ALTER TABLE goals ADD COLUMN IF NOT EXISTS final_score numeric(5,2);
            ALTER TABLE goals ADD COLUMN IF NOT EXISTS closing_comment text;
            ALTER TABLE goals ADD COLUMN IF NOT EXISTS closed_at timestamptz;
            ALTER TABLE goals ADD COLUMN IF NOT EXISTS cancel_reason text;
            ALTER TABLE goals ADD COLUMN IF NOT EXISTS stale_reminded_on date;
            ALTER TABLE goals ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1;
            CREATE INDEX IF NOT EXISTS ix_goals_approved_by_user_id ON goals (tenant_id, approved_by_user_id);

            ALTER TABLE key_results ADD COLUMN IF NOT EXISTS progress_pct numeric(5,2) NOT NULL DEFAULT 0;
            ALTER TABLE key_results ADD COLUMN IF NOT EXISTS milestones jsonb;

            ALTER TABLE goal_checkins ADD COLUMN IF NOT EXISTS evidence_document_id uuid;
            ALTER TABLE goal_checkins ADD COLUMN IF NOT EXISTS evidence_url text;
            CREATE INDEX IF NOT EXISTS ix_goal_checkins_evidence_document_id ON goal_checkins (tenant_id, evidence_document_id);

            CREATE TABLE IF NOT EXISTS goal_revisions (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              goal_id uuid NOT NULL,
              revision integer NOT NULL,
              previous jsonb NOT NULL,
              proposed jsonb NOT NULL,
              reason text NOT NULL,
              changed_by_user_id uuid,
              created_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_goal_revisions_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_goal_revisions_goal_id_revision UNIQUE (tenant_id, goal_id, revision),
              CONSTRAINT fk_goal_revisions_goal_id FOREIGN KEY (tenant_id, goal_id) REFERENCES goals (tenant_id, id),
              CONSTRAINT fk_goal_revisions_changed_by_user_id FOREIGN KEY (tenant_id, changed_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE goal_revisions IS 'Historial de cambios de meta o peso de un objetivo ya aprobado (RN-OKR-04): fotografía de lo anterior y lo propuesto, con motivo; inalterable.';
            CREATE INDEX IF NOT EXISTS ix_goal_revisions_changed_by_user_id ON goal_revisions (tenant_id, changed_by_user_id);
            ALTER TABLE goal_revisions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE goal_revisions FORCE ROW LEVEL SECURITY;

            ALTER TABLE competencies ADD COLUMN IF NOT EXISTS family text;
            ALTER TABLE competencies ADD COLUMN IF NOT EXISTS scope text NOT NULL DEFAULT 'transversal' CHECK (scope IN ('transversal','specific'));
            ALTER TABLE competencies ADD COLUMN IF NOT EXISTS active_from date;
            ALTER TABLE competencies ADD COLUMN IF NOT EXISTS active_until date;
            ALTER TABLE competencies ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived'));
            ALTER TABLE competencies ADD COLUMN IF NOT EXISTS archived_at timestamptz;
            ALTER TABLE competencies ADD COLUMN IF NOT EXISTS scale_version smallint NOT NULL DEFAULT 1;

            ALTER TABLE competency_levels ADD COLUMN IF NOT EXISTS scale_version smallint NOT NULL DEFAULT 1;
            ALTER TABLE competency_levels DROP CONSTRAINT IF EXISTS uq_competency_levels_competency_id_level;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'uq_competency_levels_competency_id_scale_version_level') THEN
                ALTER TABLE competency_levels ADD CONSTRAINT uq_competency_levels_competency_id_scale_version_level UNIQUE (tenant_id, competency_id, scale_version, level);
              END IF;
            END $$;
            COMMENT ON TABLE competencies IS 'Catálogo de competencias (CMP-1) agrupado por familia; scope distingue transversales (todos los puestos) y específicas. Con vigencia (active_from / active_until) y archivo en lugar de borrado si está en uso (RN-CMP-01). scale_version sube cuando cambia la escala de niveles (RN-CMP-05).';

            CREATE TABLE IF NOT EXISTS job_profile_competency_versions (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              job_profile_id uuid NOT NULL,
              version integer NOT NULL,
              effective_on date NOT NULL,
              requirements jsonb NOT NULL,
              change_reason text,
              changed_by_user_id uuid,
              created_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_job_profile_competency_versions_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_job_profile_competency_versions_job_profile_id_version UNIQUE (tenant_id, job_profile_id, version),
              CONSTRAINT fk_job_profile_competency_versions_job_profile_id FOREIGN KEY (tenant_id, job_profile_id) REFERENCES job_profiles (tenant_id, id),
              CONSTRAINT fk_job_profile_competency_versions_changed_by_user_id FOREIGN KEY (tenant_id, changed_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE job_profile_competency_versions IS 'Versiones inalterables del perfil de competencias de un puesto (CMP-2): requisitos completos, desde cuándo rigen, motivo y autor.';
            CREATE INDEX IF NOT EXISTS ix_job_profile_competency_versions_changed_by_user_id ON job_profile_competency_versions (tenant_id, changed_by_user_id);
            ALTER TABLE job_profile_competency_versions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE job_profile_competency_versions FORCE ROW LEVEL SECURITY;

            ALTER TABLE skills ADD COLUMN IF NOT EXISTS kind text NOT NULL DEFAULT 'skill' CHECK (kind IN ('skill','certification'));
            ALTER TABLE skills ADD COLUMN IF NOT EXISTS max_level smallint NOT NULL DEFAULT 5;
            ALTER TABLE skills ADD COLUMN IF NOT EXISTS validity_months smallint;
            ALTER TABLE skills ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived'));
            ALTER TABLE skills ADD COLUMN IF NOT EXISTS archived_at timestamptz;

            ALTER TABLE employment_skills ADD COLUMN IF NOT EXISTS declared_level smallint;
            ALTER TABLE employment_skills ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'declared' CHECK (status IN ('declared','validated','rejected','expired'));
            ALTER TABLE employment_skills ADD COLUMN IF NOT EXISTS expires_on date;
            ALTER TABLE employment_skills ADD COLUMN IF NOT EXISTS revalidate_on date;
            ALTER TABLE employment_skills ADD COLUMN IF NOT EXISTS certificate_number text;
            ALTER TABLE employment_skills ADD COLUMN IF NOT EXISTS issuer text;
            ALTER TABLE employment_skills ADD COLUMN IF NOT EXISTS evidence_note text;
            ALTER TABLE employment_skills ADD COLUMN IF NOT EXISTS decision_comment text;
            ALTER TABLE employment_skills ADD COLUMN IF NOT EXISTS expiry_alerted_on date;

            ALTER TABLE employment_competency_levels DROP CONSTRAINT IF EXISTS employment_competency_levels_source_check;
            ALTER TABLE employment_competency_levels ADD CONSTRAINT employment_competency_levels_source_check CHECK (source IN ('review','assessment','manager','certification','course'));
            ALTER TABLE employment_competency_levels ADD COLUMN IF NOT EXISTS scale_version smallint;
            ALTER TABLE employment_competency_levels ADD COLUMN IF NOT EXISTS scale_max smallint;
            ALTER TABLE employment_competency_levels ADD COLUMN IF NOT EXISTS recorded_by_user_id uuid;
            ALTER TABLE employment_competency_levels ADD COLUMN IF NOT EXISTS comment text;
            CREATE INDEX IF NOT EXISTS ix_employment_competency_levels_recorded_by_user_id ON employment_competency_levels (tenant_id, recorded_by_user_id);

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_goal_cycles_closed_by_user_id') THEN
                ALTER TABLE goal_cycles ADD CONSTRAINT fk_goal_cycles_closed_by_user_id FOREIGN KEY (tenant_id, closed_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_goals_approved_by_user_id') THEN
                ALTER TABLE goals ADD CONSTRAINT fk_goals_approved_by_user_id FOREIGN KEY (tenant_id, approved_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_goal_checkins_evidence_document_id') THEN
                ALTER TABLE goal_checkins ADD CONSTRAINT fk_goal_checkins_evidence_document_id FOREIGN KEY (tenant_id, evidence_document_id) REFERENCES documents (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_employment_competency_levels_recorded_by_user_id') THEN
                ALTER TABLE employment_competency_levels ADD CONSTRAINT fk_employment_competency_levels_recorded_by_user_id FOREIGN KEY (tenant_id, recorded_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'goal_revisions' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON goal_revisions USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'job_profile_competency_versions' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON job_profile_competency_versions USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_goal_revisions_inmutable') THEN
                CREATE TRIGGER trg_goal_revisions_inmutable BEFORE UPDATE OR DELETE ON goal_revisions FOR EACH ROW EXECUTE FUNCTION reject_mutation();
                CREATE TRIGGER trg_goal_revisions_no_truncate BEFORE TRUNCATE ON goal_revisions FOR EACH STATEMENT EXECUTE FUNCTION reject_mutation();
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_job_profile_competency_versions_inmutable') THEN
                CREATE TRIGGER trg_job_profile_competency_versions_inmutable BEFORE UPDATE OR DELETE ON job_profile_competency_versions FOR EACH ROW EXECUTE FUNCTION reject_mutation();
                CREATE TRIGGER trg_job_profile_competency_versions_no_truncate BEFORE TRUNCATE ON job_profile_competency_versions FOR EACH STATEMENT EXECUTE FUNCTION reject_mutation();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT ON goal_revisions, job_profile_competency_versions TO gestia_app;
                REVOKE UPDATE, DELETE ON goal_revisions, job_profile_competency_versions FROM gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT ON goal_revisions, job_profile_competency_versions TO gestia_platform;
                REVOKE UPDATE, DELETE ON goal_revisions, job_profile_competency_versions FROM gestia_platform;
              END IF;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('objetivos.frecuencia_actualizacion_dias', 'performance', 'Frecuencia de actualización de objetivos (días)', 'OKR-4 · RN-OKR-06: días sin registrar avance tras los cuales un objetivo activo se marca «sin actualizar» y se recuerda a su dueño, cuando el ciclo no fija su propia frecuencia. Valor de la organización.', 'integer', '14'::jsonb, ARRAY['organization','legal_entity'], '{"min": 1, "max": 180}'::jsonb),
              ('habilidades.vigencia_validacion_meses', 'performance', 'Vigencia de la validación de una habilidad (meses)', 'CMP-3 · RN-CMP-06: meses tras los cuales una habilidad validada pasa a «por revalidar», cuando la habilidad no fija su propia vigencia. Valor de la organización.', 'integer', '24'::jsonb, ARRAY['organization'], '{"min": 1, "max": 120}'::jsonb),
              ('habilidades.aviso_vencimiento_dias', 'performance', 'Aviso de certificación por vencer (días)', 'CMP-3 · Días de anticipación con que se avisa al colaborador y a su jefe que una certificación registrada vence.', 'integer', '30'::jsonb, ARRAY['organization'], '{"min": 1, "max": 365}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: las columnas y tablas nuevas guardan historia (reglas 2 y 5).
    }
};
