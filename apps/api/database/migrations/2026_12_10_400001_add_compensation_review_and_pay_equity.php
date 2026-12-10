<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * COM-1 a COM-8 · Compensaciones, bandas, revisión salarial e igualdad salarial (M-COM):
 *  - salary_bands: band_key agrupa las versiones de una banda; cambiar es cerrar la versión vigente e insertar otra
 *    (regla 2), con restricción de exclusión por band_key. Familia de puestos, país, motivo y autor (COM-2).
 *  - compensation_review_cycles: población, plazo de propuestas, fechas de etapa e historial de aprobaciones (COM-4, ME-29).
 *  - compensation_review_proposals: unidad y jefe congelados, banda, compa-ratio, desempeño, lineamiento de referencia,
 *    marcas de exceso de presupuesto y de fuera de banda, decisión (COM-4, COM-5, COM-6).
 *  - compensation_review_proposal_events: comentarios y decisiones por etapa, solo inserción.
 *  - salary_policies y salary_policy_communications: publicación versionada y acuse firmado con evidencia (COM-7).
 *  - pay_equity_reports y pay_equity_report_lines: umbral, grupos agregados, justificación y plan de corrección (COM-8).
 *  - parámetros compensaciones.umbral_brecha_pct, exceso_presupuesto, fuera_de_banda_nivel_adicional,
 *    colaborador_ve_compensacion_total y dias_mes_equivalente.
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
            ALTER TABLE salary_bands ADD COLUMN IF NOT EXISTS band_key uuid;
            UPDATE salary_bands SET band_key = id WHERE band_key IS NULL;
            ALTER TABLE salary_bands ALTER COLUMN band_key SET NOT NULL;
            ALTER TABLE salary_bands ALTER COLUMN band_key SET DEFAULT uuid_v7();
            ALTER TABLE salary_bands ADD COLUMN IF NOT EXISTS job_family_id uuid;
            ALTER TABLE salary_bands ADD COLUMN IF NOT EXISTS country_code text;
            ALTER TABLE salary_bands ADD COLUMN IF NOT EXISTS change_reason text;
            ALTER TABLE salary_bands ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            CREATE INDEX IF NOT EXISTS ix_salary_bands_job_family_id ON salary_bands (tenant_id, job_family_id);
            CREATE INDEX IF NOT EXISTS ix_salary_bands_created_by_user_id ON salary_bands (tenant_id, created_by_user_id);

            ALTER TABLE compensation_review_cycles ADD COLUMN IF NOT EXISTS population_filters jsonb;
            ALTER TABLE compensation_review_cycles ADD COLUMN IF NOT EXISTS proposals_due_on date;
            ALTER TABLE compensation_review_cycles ADD COLUMN IF NOT EXISTS launched_at timestamptz;
            ALTER TABLE compensation_review_cycles ADD COLUMN IF NOT EXISTS proposals_closed_at timestamptz;
            ALTER TABLE compensation_review_cycles ADD COLUMN IF NOT EXISTS applied_at timestamptz;
            ALTER TABLE compensation_review_cycles ADD COLUMN IF NOT EXISTS cancelled_at timestamptz;
            ALTER TABLE compensation_review_cycles ADD COLUMN IF NOT EXISTS cancellation_reason text;
            ALTER TABLE compensation_review_cycles ADD COLUMN IF NOT EXISTS stage_history jsonb;
            ALTER TABLE compensation_review_cycles ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            CREATE INDEX IF NOT EXISTS ix_compensation_review_cycles_created_by_user_id ON compensation_review_cycles (tenant_id, created_by_user_id);

            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS org_unit_id uuid;
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS manager_user_id uuid;
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS salary_band_id uuid;
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS band_position text;
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS compa_ratio numeric(7,3);
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS performance_score numeric(6,3);
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS guideline_pct numeric(7,3);
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS exceeds_budget boolean NOT NULL DEFAULT false;
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS out_of_band boolean NOT NULL DEFAULT false;
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS submitted_at timestamptz;
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS decided_at timestamptz;
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS decided_by_user_id uuid;
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS decision_reason text;
            ALTER TABLE compensation_review_proposals ADD COLUMN IF NOT EXISTS applied_at timestamptz;
            CREATE INDEX IF NOT EXISTS ix_compensation_review_proposals_org_unit_id ON compensation_review_proposals (tenant_id, org_unit_id);
            CREATE INDEX IF NOT EXISTS ix_compensation_review_proposals_manager_user_id ON compensation_review_proposals (tenant_id, manager_user_id);
            CREATE INDEX IF NOT EXISTS ix_compensation_review_proposals_salary_band_id ON compensation_review_proposals (tenant_id, salary_band_id);
            CREATE INDEX IF NOT EXISTS ix_compensation_review_proposals_decided_by_user_id ON compensation_review_proposals (tenant_id, decided_by_user_id);

            CREATE TABLE IF NOT EXISTS compensation_review_proposal_events (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              compensation_review_proposal_id uuid NOT NULL,
              stage text NOT NULL,
              action text NOT NULL,
              comment text,
              user_id uuid,
              created_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_compensation_review_proposal_events_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_compensation_review_proposal_events_compensation_re_e8c1bff1 FOREIGN KEY (tenant_id, compensation_review_proposal_id) REFERENCES compensation_review_proposals (tenant_id, id),
              CONSTRAINT fk_compensation_review_proposal_events_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE compensation_review_proposal_events IS 'Comentarios y decisiones de cada etapa sobre una propuesta de incremento (solo inserción).';
            CREATE INDEX IF NOT EXISTS ix_compensation_review_proposal_events_compensation_re_9aaf0ae6 ON compensation_review_proposal_events (tenant_id, compensation_review_proposal_id);
            CREATE INDEX IF NOT EXISTS ix_compensation_review_proposal_events_user_id ON compensation_review_proposal_events (tenant_id, user_id);
            ALTER TABLE compensation_review_proposal_events ENABLE ROW LEVEL SECURITY;
            ALTER TABLE compensation_review_proposal_events FORCE ROW LEVEL SECURITY;

            ALTER TABLE salary_policies ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','published','archived'));
            ALTER TABLE salary_policies ADD COLUMN IF NOT EXISTS version integer NOT NULL DEFAULT 1;
            ALTER TABLE salary_policies ADD COLUMN IF NOT EXISTS published_at timestamptz;
            ALTER TABLE salary_policies ADD COLUMN IF NOT EXISTS published_by_user_id uuid;
            CREATE INDEX IF NOT EXISTS ix_salary_policies_published_by_user_id ON salary_policies (tenant_id, published_by_user_id);

            ALTER TABLE salary_policy_communications ADD COLUMN IF NOT EXISTS source_event_id uuid;
            ALTER TABLE salary_policy_communications ADD COLUMN IF NOT EXISTS acknowledged_by_name text;
            ALTER TABLE salary_policy_communications ADD COLUMN IF NOT EXISTS acknowledgement_hash text;
            ALTER TABLE salary_policy_communications ADD COLUMN IF NOT EXISTS acknowledged_ip text;
            ALTER TABLE salary_policy_communications ADD COLUMN IF NOT EXISTS acknowledged_user_agent text;

            ALTER TABLE pay_equity_reports ADD COLUMN IF NOT EXISTS threshold_pct numeric(6,3);
            ALTER TABLE pay_equity_reports ADD COLUMN IF NOT EXISTS currency char(3);
            ALTER TABLE pay_equity_reports ADD COLUMN IF NOT EXISTS aggregated_line jsonb;
            ALTER TABLE pay_equity_reports ADD COLUMN IF NOT EXISTS excluded jsonb;
            ALTER TABLE pay_equity_reports ADD COLUMN IF NOT EXISTS finalized_at timestamptz;
            ALTER TABLE pay_equity_reports ADD COLUMN IF NOT EXISTS finalized_by_user_id uuid;
            ALTER TABLE pay_equity_reports ADD COLUMN IF NOT EXISTS notes text;
            CREATE INDEX IF NOT EXISTS ix_pay_equity_reports_finalized_by_user_id ON pay_equity_reports (tenant_id, finalized_by_user_id);

            ALTER TABLE pay_equity_report_lines ADD COLUMN IF NOT EXISTS is_suppressed boolean NOT NULL DEFAULT false;
            ALTER TABLE pay_equity_report_lines ADD COLUMN IF NOT EXISTS requires_justification boolean NOT NULL DEFAULT false;
            ALTER TABLE pay_equity_report_lines ADD COLUMN IF NOT EXISTS correction_plan text;
            ALTER TABLE pay_equity_report_lines ADD COLUMN IF NOT EXISTS correction_due_on date;
            ALTER TABLE pay_equity_report_lines ADD COLUMN IF NOT EXISTS justified_by_user_id uuid;
            ALTER TABLE pay_equity_report_lines ADD COLUMN IF NOT EXISTS justified_at timestamptz;
            CREATE INDEX IF NOT EXISTS ix_pay_equity_report_lines_justified_by_user_id ON pay_equity_report_lines (tenant_id, justified_by_user_id);

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_salary_bands_2') THEN
                ALTER TABLE salary_bands ADD CONSTRAINT ck_salary_bands_2 CHECK (mid_amount IS NULL OR (mid_amount >= min_amount AND mid_amount <= max_amount));
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ex_salary_bands_vigencia') THEN
                ALTER TABLE salary_bands ADD CONSTRAINT ex_salary_bands_vigencia EXCLUDE USING gist (tenant_id WITH =, band_key WITH =, daterange(valid_from, valid_to, '[]') WITH &&) WHERE (deleted_at IS NULL) DEFERRABLE INITIALLY IMMEDIATE;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_salary_bands_job_family_id') THEN
                ALTER TABLE salary_bands ADD CONSTRAINT fk_salary_bands_job_family_id FOREIGN KEY (tenant_id, job_family_id) REFERENCES job_families (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_salary_bands_created_by_user_id') THEN
                ALTER TABLE salary_bands ADD CONSTRAINT fk_salary_bands_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_compensation_review_cycles_created_by_user_id') THEN
                ALTER TABLE compensation_review_cycles ADD CONSTRAINT fk_compensation_review_cycles_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_compensation_review_proposals_org_unit_id') THEN
                ALTER TABLE compensation_review_proposals ADD CONSTRAINT fk_compensation_review_proposals_org_unit_id FOREIGN KEY (tenant_id, org_unit_id) REFERENCES org_units (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_compensation_review_proposals_manager_user_id') THEN
                ALTER TABLE compensation_review_proposals ADD CONSTRAINT fk_compensation_review_proposals_manager_user_id FOREIGN KEY (tenant_id, manager_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_compensation_review_proposals_salary_band_id') THEN
                ALTER TABLE compensation_review_proposals ADD CONSTRAINT fk_compensation_review_proposals_salary_band_id FOREIGN KEY (tenant_id, salary_band_id) REFERENCES salary_bands (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_compensation_review_proposals_decided_by_user_id') THEN
                ALTER TABLE compensation_review_proposals ADD CONSTRAINT fk_compensation_review_proposals_decided_by_user_id FOREIGN KEY (tenant_id, decided_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_salary_policies_published_by_user_id') THEN
                ALTER TABLE salary_policies ADD CONSTRAINT fk_salary_policies_published_by_user_id FOREIGN KEY (tenant_id, published_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'uq_salary_policy_communications_source_event_id') THEN
                ALTER TABLE salary_policy_communications ADD CONSTRAINT uq_salary_policy_communications_source_event_id UNIQUE (tenant_id, source_event_id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_pay_equity_reports_finalized_by_user_id') THEN
                ALTER TABLE pay_equity_reports ADD CONSTRAINT fk_pay_equity_reports_finalized_by_user_id FOREIGN KEY (tenant_id, finalized_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_pay_equity_report_lines_justified_by_user_id') THEN
                ALTER TABLE pay_equity_report_lines ADD CONSTRAINT fk_pay_equity_report_lines_justified_by_user_id FOREIGN KEY (tenant_id, justified_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'compensation_review_proposal_events' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON compensation_review_proposal_events USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_compensation_review_proposal_events_inmutable') THEN
                CREATE TRIGGER trg_compensation_review_proposal_events_inmutable BEFORE UPDATE OR DELETE ON compensation_review_proposal_events FOR EACH ROW EXECUTE FUNCTION reject_mutation();
                CREATE TRIGGER trg_compensation_review_proposal_events_no_truncate BEFORE TRUNCATE ON compensation_review_proposal_events FOR EACH STATEMENT EXECUTE FUNCTION reject_mutation();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT ON compensation_review_proposal_events TO gestia_app;
                REVOKE UPDATE, DELETE ON compensation_review_proposal_events FROM gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT ON compensation_review_proposal_events TO gestia_platform;
                REVOKE UPDATE, DELETE ON compensation_review_proposal_events FROM gestia_platform;
              END IF;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('compensaciones.umbral_brecha_pct', 'compensation', 'Umbral de revisión de brecha salarial (%)', 'COM-8 · RN-COM-09: si la brecha entre sexos de una categoría supera este porcentaje, se exige justificación con criterios objetivos o un plan de corrección. Es una política de la organización, no un valor legal; por validar.', 'decimal', '5'::jsonb, ARRAY['organization','legal_entity'], '{"min": 0, "max": 100}'::jsonb),
              ('compensaciones.exceso_presupuesto', 'compensation', 'Propuestas que exceden el presupuesto', 'COM-5 · RN-COM-02: justify permite enviar con justificación (la propuesta queda marcada); block impide enviar hasta ajustar.', 'select', '"justify"'::jsonb, ARRAY['organization'], '["justify", "block"]'::jsonb),
              ('compensaciones.fuera_de_banda_nivel_adicional', 'compensation', 'Fuera de banda exige confirmación de dirección', 'COM-4 · RN-COM-03: una propuesta que deja el sueldo fuera de banda exige justificación y, con verdadero, la confirmación expresa de dirección al aprobar.', 'boolean', 'true'::jsonb, ARRAY['organization'], NULL),
              ('compensaciones.colaborador_ve_compensacion_total', 'compensation', 'El colaborador ve su compensación total', 'COM-1: con verdadero, el colaborador ve en su portal su compensación total con historia.', 'boolean', 'false'::jsonb, ARRAY['organization','legal_entity'], NULL),
              ('compensaciones.dias_mes_equivalente', 'compensation', 'Días para llevar un jornal a mensual', 'COM-3 · COM-8: días por los que se multiplica un sueldo diario para compararlo con bandas o en el reporte de brecha. Convención de la organización; por validar.', 'integer', '30'::jsonb, ARRAY['organization'], '{"min": 1, "max": 31}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: las columnas y tablas nuevas guardan historia (reglas 2 y 5).
    }
};
