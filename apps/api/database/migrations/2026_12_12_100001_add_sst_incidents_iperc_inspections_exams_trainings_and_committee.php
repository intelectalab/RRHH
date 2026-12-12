<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SST-1 a SST-11 · Seguridad y salud en el trabajo (Ley 29783, DS 005-2012-TR):
 *  - incidentes: lugar, afectados, clasificación, descarte, cierre, reporte anónimo, plazo de notificación a la
 *    autoridad, responsable de la investigación e identificador del dispositivo (reporte sin conexión); fotos y
 *    archivos (sst_incident_files);
 *  - IPERC: versiones (matriz que reemplaza, fecha de reemplazo y metodología usada), índice, EPP requerido y sede;
 *  - inspecciones: plantillas de lista de verificación (sst_checklist_templates), identificador del dispositivo y
 *    hallazgos vinculados a su medida;
 *  - medidas correctivas: empresa, evidencia, ejecución, verificación, descarte, tarea y escalamiento;
 *  - exámenes ocupacionales: estado, nota clínica cifrada (solo con configuración expresa) y aviso;
 *  - capacitaciones de SST con asistencia (sst_trainings, sst_training_attendees);
 *  - comité: vacancia de miembros; sesiones: acta, huella, cancelación; elecciones: plazos por etapa, anulación,
 *    instalación y votos emitidos;
 *  - plantilla de obligación sst_monthly_session (sesión ordinaria mensual del comité, RN-SST-17);
 *  - parámetros de la organización de IPERC, periodicidad de exámenes, detalle clínico, escalamiento e índices.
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
            ALTER TABLE risk_matrices ADD COLUMN IF NOT EXISTS replaces_matrix_id uuid;
            ALTER TABLE risk_matrices ADD COLUMN IF NOT EXISTS superseded_at timestamptz;
            ALTER TABLE risk_matrices ADD COLUMN IF NOT EXISTS methodology_snapshot jsonb;
            ALTER TABLE risk_matrix_items ADD COLUMN IF NOT EXISTS risk_index integer;
            ALTER TABLE risk_matrix_items ADD COLUMN IF NOT EXISTS required_ppe text;
            ALTER TABLE risk_matrix_items ADD COLUMN IF NOT EXISTS site_id uuid;
            ALTER TABLE sst_incidents ADD COLUMN IF NOT EXISTS location text;
            ALTER TABLE sst_incidents ADD COLUMN IF NOT EXISTS affected_count integer;
            ALTER TABLE sst_incidents ADD COLUMN IF NOT EXISTS classified_at timestamptz;
            ALTER TABLE sst_incidents ADD COLUMN IF NOT EXISTS discard_reason text;
            ALTER TABLE sst_incidents ADD COLUMN IF NOT EXISTS closing_notes text;
            ALTER TABLE sst_incidents ADD COLUMN IF NOT EXISTS is_anonymous_report boolean NOT NULL DEFAULT false;
            ALTER TABLE sst_incidents ADD COLUMN IF NOT EXISTS authority_due_at timestamptz;
            ALTER TABLE sst_incidents ADD COLUMN IF NOT EXISTS investigation_lead_user_id uuid;
            ALTER TABLE sst_incidents ADD COLUMN IF NOT EXISTS client_id uuid;
            CREATE TABLE IF NOT EXISTS sst_incident_files (
            id uuid PRIMARY KEY DEFAULT uuid_v7(),
            tenant_id uuid NOT NULL REFERENCES tenants (id),
            sst_incident_id uuid NOT NULL,
            stored_file_id uuid NOT NULL,
            caption text,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            CONSTRAINT uq_sst_incident_files_tenant_id UNIQUE (tenant_id, id),
            CONSTRAINT fk_sst_incident_files_sst_incident_id FOREIGN KEY (tenant_id, sst_incident_id) REFERENCES sst_incidents (tenant_id, id),
            CONSTRAINT fk_sst_incident_files_stored_file_id FOREIGN KEY (tenant_id, stored_file_id) REFERENCES stored_files (tenant_id, id)
            );
            COMMENT ON TABLE sst_incident_files IS 'Fotos y archivos de un incidente reportado (SST-1, también desde el celular).';
            ALTER TABLE sst_inspections ADD COLUMN IF NOT EXISTS sst_checklist_template_id uuid;
            ALTER TABLE sst_inspections ADD COLUMN IF NOT EXISTS completed_at timestamptz;
            ALTER TABLE sst_inspections ADD COLUMN IF NOT EXISTS client_id uuid;
            ALTER TABLE sst_inspections ADD COLUMN IF NOT EXISTS cancel_reason text;
            CREATE TABLE IF NOT EXISTS sst_checklist_templates (
            id uuid PRIMARY KEY DEFAULT uuid_v7(),
            tenant_id uuid NOT NULL REFERENCES tenants (id),
            name text NOT NULL,
            inspection_kind text NOT NULL CHECK (inspection_kind IN ('planned','unplanned','safety_equipment','emergency')),
            items jsonb NOT NULL,
            status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            deleted_at timestamptz,
            CONSTRAINT uq_sst_checklist_templates_tenant_id UNIQUE (tenant_id, id)
            );
            COMMENT ON TABLE sst_checklist_templates IS 'Plantilla de lista de verificación por tipo de inspección (SST-3).';
            ALTER TABLE sst_inspection_findings ADD COLUMN IF NOT EXISTS client_id uuid;
            ALTER TABLE sst_inspection_findings ADD COLUMN IF NOT EXISTS corrective_action_id uuid;
            ALTER TABLE corrective_actions ADD COLUMN IF NOT EXISTS legal_entity_id uuid;
            ALTER TABLE corrective_actions ADD COLUMN IF NOT EXISTS evidence_file_id uuid;
            ALTER TABLE corrective_actions ADD COLUMN IF NOT EXISTS executed_at timestamptz;
            ALTER TABLE corrective_actions ADD COLUMN IF NOT EXISTS verified_at timestamptz;
            ALTER TABLE corrective_actions ADD COLUMN IF NOT EXISTS verified_by_user_id uuid;
            ALTER TABLE corrective_actions ADD COLUMN IF NOT EXISTS discard_reason text;
            ALTER TABLE corrective_actions ADD COLUMN IF NOT EXISTS hr_task_id uuid;
            ALTER TABLE corrective_actions ADD COLUMN IF NOT EXISTS escalated_at timestamptz;
            ALTER TABLE corrective_actions ADD COLUMN IF NOT EXISTS kind text NOT NULL DEFAULT 'corrective' CHECK (kind IN ('corrective','preventive'));
            ALTER TABLE occupational_exams ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'done' CHECK (status IN ('scheduled','done','cancelled'));
            ALTER TABLE occupational_exams ADD COLUMN IF NOT EXISTS clinical_notes_enc text;
            ALTER TABLE occupational_exams ADD COLUMN IF NOT EXISTS reminded_at timestamptz;
            ALTER TABLE sst_committee_members ADD COLUMN IF NOT EXISTS vacancy_proposed_at timestamptz;
            ALTER TABLE sst_committee_members ADD COLUMN IF NOT EXISTS vacancy_reason text;
            ALTER TABLE sst_committee_meetings ADD COLUMN IF NOT EXISTS minutes_text text;
            ALTER TABLE sst_committee_meetings ADD COLUMN IF NOT EXISTS minutes_hash text;
            ALTER TABLE sst_committee_meetings ADD COLUMN IF NOT EXISTS cancel_reason text;
            ALTER TABLE sst_committee_meetings ADD COLUMN IF NOT EXISTS held_at timestamptz;
            ALTER TABLE sst_committee_elections ADD COLUMN IF NOT EXISTS stage_deadlines jsonb;
            ALTER TABLE sst_committee_elections ADD COLUMN IF NOT EXISTS annul_reason text;
            ALTER TABLE sst_committee_elections ADD COLUMN IF NOT EXISTS installed_on date;
            ALTER TABLE sst_committee_elections ADD COLUMN IF NOT EXISTS votes_cast integer;
            CREATE TABLE IF NOT EXISTS sst_trainings (
            id uuid PRIMARY KEY DEFAULT uuid_v7(),
            tenant_id uuid NOT NULL REFERENCES tenants (id),
            legal_entity_id uuid NOT NULL,
            site_id uuid,
            topic text NOT NULL,
            kind text NOT NULL CHECK (kind IN ('induction','specific','general','emergency')),
            mandatory boolean NOT NULL DEFAULT false,
            planned_on date,
            held_on date,
            hours numeric(6,2),
            trainer text,
            course_id uuid,
            sst_program_activity_id uuid,
            status text NOT NULL DEFAULT 'planned' CHECK (status IN ('planned','held','cancelled')),
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            deleted_at timestamptz,
            lock_version integer NOT NULL DEFAULT 1,
            CONSTRAINT uq_sst_trainings_tenant_id UNIQUE (tenant_id, id),
            CONSTRAINT fk_sst_trainings_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
            CONSTRAINT fk_sst_trainings_site_id FOREIGN KEY (tenant_id, site_id) REFERENCES sites (tenant_id, id),
            CONSTRAINT fk_sst_trainings_course_id FOREIGN KEY (tenant_id, course_id) REFERENCES courses (tenant_id, id),
            CONSTRAINT fk_sst_trainings_sst_program_activity_id FOREIGN KEY (tenant_id, sst_program_activity_id) REFERENCES sst_program_activities (tenant_id, id)
            );
            COMMENT ON TABLE sst_trainings IS 'Capacitaciones e inducciones de SST con su asistencia; obligatorias por empresa o sede (SST-6).';
            CREATE TABLE IF NOT EXISTS sst_training_attendees (
            id uuid PRIMARY KEY DEFAULT uuid_v7(),
            tenant_id uuid NOT NULL REFERENCES tenants (id),
            sst_training_id uuid NOT NULL,
            employment_id uuid NOT NULL,
            attended boolean NOT NULL DEFAULT false,
            score numeric(5,2),
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            CONSTRAINT uq_sst_training_attendees_tenant_id UNIQUE (tenant_id, id),
            CONSTRAINT uq_sst_training_attendees_sst_training_id_employment_id UNIQUE (tenant_id, sst_training_id, employment_id),
            CONSTRAINT fk_sst_training_attendees_sst_training_id FOREIGN KEY (tenant_id, sst_training_id) REFERENCES sst_trainings (tenant_id, id),
            CONSTRAINT fk_sst_training_attendees_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id)
            );
            COMMENT ON TABLE sst_training_attendees IS 'Asistencia y evaluación de cada trabajador en una capacitación de SST.';
            ALTER TABLE sst_incident_files ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sst_incident_files FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
            IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'sst_incident_files' AND policyname = 'tenant_isolation') THEN
            CREATE POLICY tenant_isolation ON sst_incident_files USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_sst_incident_files_touch') THEN
            CREATE TRIGGER trg_sst_incident_files_touch BEFORE UPDATE ON sst_incident_files FOR EACH ROW EXECUTE FUNCTION set_updated_at();
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON sst_incident_files TO gestia_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON sst_incident_files TO gestia_platform;
            END IF;
            END $$;
            ALTER TABLE sst_checklist_templates ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sst_checklist_templates FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
            IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'sst_checklist_templates' AND policyname = 'tenant_isolation') THEN
            CREATE POLICY tenant_isolation ON sst_checklist_templates USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_sst_checklist_templates_touch') THEN
            CREATE TRIGGER trg_sst_checklist_templates_touch BEFORE UPDATE ON sst_checklist_templates FOR EACH ROW EXECUTE FUNCTION set_updated_at();
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON sst_checklist_templates TO gestia_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON sst_checklist_templates TO gestia_platform;
            END IF;
            END $$;
            ALTER TABLE sst_trainings ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sst_trainings FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
            IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'sst_trainings' AND policyname = 'tenant_isolation') THEN
            CREATE POLICY tenant_isolation ON sst_trainings USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_sst_trainings_touch') THEN
            CREATE TRIGGER trg_sst_trainings_touch BEFORE UPDATE ON sst_trainings FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON sst_trainings TO gestia_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON sst_trainings TO gestia_platform;
            END IF;
            END $$;
            ALTER TABLE sst_training_attendees ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sst_training_attendees FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
            IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'sst_training_attendees' AND policyname = 'tenant_isolation') THEN
            CREATE POLICY tenant_isolation ON sst_training_attendees USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_sst_training_attendees_touch') THEN
            CREATE TRIGGER trg_sst_training_attendees_touch BEFORE UPDATE ON sst_training_attendees FOR EACH ROW EXECUTE FUNCTION set_updated_at();
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON sst_training_attendees TO gestia_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON sst_training_attendees TO gestia_platform;
            END IF;
            END $$;
            DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_risk_matrices_replaces_matrix_id') THEN ALTER TABLE risk_matrices ADD CONSTRAINT fk_risk_matrices_replaces_matrix_id FOREIGN KEY (tenant_id, replaces_matrix_id) REFERENCES risk_matrices (tenant_id, id); END IF; END $$;
            DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_risk_matrix_items_site_id') THEN ALTER TABLE risk_matrix_items ADD CONSTRAINT fk_risk_matrix_items_site_id FOREIGN KEY (tenant_id, site_id) REFERENCES sites (tenant_id, id); END IF; END $$;
            DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_sst_incidents_investigation_lead_user_id') THEN ALTER TABLE sst_incidents ADD CONSTRAINT fk_sst_incidents_investigation_lead_user_id FOREIGN KEY (tenant_id, investigation_lead_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
            DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'uq_sst_inspection_findings_client_id') THEN ALTER TABLE sst_inspection_findings ADD CONSTRAINT uq_sst_inspection_findings_client_id UNIQUE (tenant_id, client_id); END IF; END $$;
            DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_corrective_actions_legal_entity_id') THEN ALTER TABLE corrective_actions ADD CONSTRAINT fk_corrective_actions_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id); END IF; END $$;
            DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_corrective_actions_evidence_file_id') THEN ALTER TABLE corrective_actions ADD CONSTRAINT fk_corrective_actions_evidence_file_id FOREIGN KEY (tenant_id, evidence_file_id) REFERENCES stored_files (tenant_id, id); END IF; END $$;
            DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_corrective_actions_verified_by_user_id') THEN ALTER TABLE corrective_actions ADD CONSTRAINT fk_corrective_actions_verified_by_user_id FOREIGN KEY (tenant_id, verified_by_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
            DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_corrective_actions_hr_task_id') THEN ALTER TABLE corrective_actions ADD CONSTRAINT fk_corrective_actions_hr_task_id FOREIGN KEY (tenant_id, hr_task_id) REFERENCES hr_tasks (tenant_id, id); END IF; END $$;
            CREATE INDEX IF NOT EXISTS ix_risk_matrices_replaces_matrix_id ON risk_matrices (tenant_id, replaces_matrix_id);
            CREATE INDEX IF NOT EXISTS ix_risk_matrix_items_site_id ON risk_matrix_items (tenant_id, site_id);
            CREATE UNIQUE INDEX IF NOT EXISTS uq_sst_incidents_client_id ON sst_incidents (tenant_id, client_id) WHERE deleted_at IS NULL;
            CREATE INDEX IF NOT EXISTS ix_sst_incidents_investigation_lead_user_id ON sst_incidents (tenant_id, investigation_lead_user_id);
            CREATE INDEX IF NOT EXISTS ix_sst_incident_files_sst_incident_id ON sst_incident_files (tenant_id, sst_incident_id);
            CREATE INDEX IF NOT EXISTS ix_sst_incident_files_stored_file_id ON sst_incident_files (tenant_id, stored_file_id);
            CREATE UNIQUE INDEX IF NOT EXISTS uq_sst_inspections_client_id ON sst_inspections (tenant_id, client_id) WHERE deleted_at IS NULL;
            CREATE INDEX IF NOT EXISTS ix_sst_inspections_sst_checklist_template_id ON sst_inspections (tenant_id, sst_checklist_template_id);
            CREATE INDEX IF NOT EXISTS ix_sst_inspection_findings_corrective_action_id ON sst_inspection_findings (tenant_id, corrective_action_id);
            CREATE INDEX IF NOT EXISTS ix_corrective_actions_legal_entity_id ON corrective_actions (tenant_id, legal_entity_id);
            CREATE INDEX IF NOT EXISTS ix_corrective_actions_evidence_file_id ON corrective_actions (tenant_id, evidence_file_id);
            CREATE INDEX IF NOT EXISTS ix_corrective_actions_verified_by_user_id ON corrective_actions (tenant_id, verified_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_corrective_actions_hr_task_id ON corrective_actions (tenant_id, hr_task_id);
            CREATE INDEX IF NOT EXISTS ix_sst_trainings_legal_entity_id ON sst_trainings (tenant_id, legal_entity_id);
            CREATE INDEX IF NOT EXISTS ix_sst_trainings_site_id ON sst_trainings (tenant_id, site_id);
            CREATE INDEX IF NOT EXISTS ix_sst_trainings_course_id ON sst_trainings (tenant_id, course_id);
            CREATE INDEX IF NOT EXISTS ix_sst_trainings_sst_program_activity_id ON sst_trainings (tenant_id, sst_program_activity_id);
            CREATE INDEX IF NOT EXISTS ix_sst_training_attendees_employment_id ON sst_training_attendees (tenant_id, employment_id);
            DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_sst_inspections_sst_checklist_template_id') THEN ALTER TABLE sst_inspections ADD CONSTRAINT fk_sst_inspections_sst_checklist_template_id FOREIGN KEY (tenant_id, sst_checklist_template_id) REFERENCES sst_checklist_templates (tenant_id, id); END IF; END $$;
            DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_sst_inspection_findings_corrective_action_id') THEN ALTER TABLE sst_inspection_findings ADD CONSTRAINT fk_sst_inspection_findings_corrective_action_id FOREIGN KEY (tenant_id, corrective_action_id) REFERENCES corrective_actions (tenant_id, id); END IF; END $$;
            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
            ('sst.iperc_niveles', 'sst', 'IPERC: nivel de riesgo por índice', 'SST-2 · Metodología de la matriz IPERC: el índice es probabilidad × severidad y cada elemento «tope:nivel» asigna el nivel hasta ese tope. Valores de la tabla referencial de la RM 050-2013-TR (por validar con el especialista).', 'list', '["4:trivial", "8:tolerable", "16:moderate", "24:important", "36:intolerable"]'::jsonb, ARRAY['organization','legal_entity'], NULL),
            ('sst.iperc_probabilidad_max', 'sst', 'IPERC: índice de probabilidad máximo', 'SST-2 · Valor máximo del índice de probabilidad (suma de personas expuestas, procedimientos, capacitación y exposición en la tabla referencial). Por validar.', 'integer', '12'::jsonb, ARRAY['organization'], '{"min": 1, "max": 100}'::jsonb),
            ('sst.iperc_severidad_max', 'sst', 'IPERC: índice de severidad máximo', 'SST-2 · Valor máximo del índice de severidad. Por validar.', 'integer', '3'::jsonb, ARRAY['organization'], '{"min": 1, "max": 100}'::jsonb),
            ('sst.examen_periodicidad_meses', 'sst', 'Periodicidad del examen ocupacional (meses)', 'SST-5 · RN-SST-05: meses hasta el siguiente examen periódico cuando el examen no fija otra fecha. Por validar según el protocolo de cada puesto.', 'integer', '24'::jsonb, ARRAY['organization','legal_entity'], '{"min": 1, "max": 120}'::jsonb),
            ('sst.guardar_detalle_clinico', 'sst', 'Guardar detalle clínico del examen', 'SST-5: con falso (recomendado) solo se guardan la aptitud y las restricciones; el detalle clínico lo custodia el servicio médico. Con verdadero se admite una nota clínica cifrada, visible solo con sst.medical_exams.view.', 'boolean', 'false'::jsonb, ARRAY['organization'], NULL),
            ('sst.medida_escalar_dias', 'sst', 'Escalamiento de medidas vencidas (días)', 'SST-4 · RN-SST-06: días después del vencimiento de una medida correctiva en que, si sigue pendiente, se avisa al jefe del responsable y a SST.', 'integer', '3'::jsonb, ARRAY['organization','legal_entity'], '{"min": 0, "max": 60}'::jsonb),
            ('sst.indice_horas_base', 'sst', 'Base de horas de los índices de SST', 'SST-9: horas-hombre de referencia de los índices de frecuencia y gravedad (registro de estadísticas de la RM 050-2013-TR). Por validar.', 'integer', '1000000'::jsonb, ARRAY['organization'], '{"min": 1}'::jsonb),
            ('sst.indice_accidentabilidad_divisor', 'sst', 'Divisor del índice de accidentabilidad', 'SST-9: el índice de accidentabilidad es el índice de frecuencia por el de gravedad entre este divisor (registro de estadísticas de la RM 050-2013-TR). Por validar.', 'integer', '1000'::jsonb, ARRAY['organization'], '{"min": 1}'::jsonb)
            ON CONFLICT (code) DO NOTHING;

            -- SST-11 · RN-SST-17 · Obligación de la sesión ordinaria mensual del comité (base legal por validar).
            INSERT INTO compliance_obligation_templates (country_code, code, name, legal_basis, description, applicability_rule, frequency, evidence_hint, module_code) VALUES
            ('PE', 'sst_monthly_session', 'Sesión ordinaria mensual del comité de SST', 'DS 005-2012-TR (por validar)',
             'El comité de SST sesiona en forma ordinaria una vez al mes; el mes sin sesión queda en incumplimiento.',
             '{"requires": "sst_committee"}'::jsonb, 'monthly', 'Acta de la sesión firmada por los asistentes', 'sst')
            ON CONFLICT (code) DO NOTHING;

            SQL);
    }

    public function down(): void
    {
        // Sin reversa: los registros de SST tienen plazo legal de conservación (RN-SST-01, regla 2).
    }
};
