<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * DEN-1 a DEN-8 · DIS-1 a DIS-4 · Canal de denuncias, procedimiento de hostigamiento sexual y casos disciplinarios:
 *  - complaint_channels: receptores del canal (receiver_user_ids);
 *  - complaints: informe, decisión, cierre, motivo de no admisión, resultado y recepción por tercero (RN-DEN-12);
 *  - complaint_involved_people: personas mencionadas que no pueden ser asignadas ni ver el caso (RN-DEN-04);
 *  - authority_communications: cargo de presentación como archivo (DEN-8);
 *  - disciplinary_fault_types: tipos de falta del reglamento interno con su norma y plazo de descargos (DIS-1, DIS-2);
 *  - disciplinary_cases: tipo de falta, origen, imputación con su constancia, descargos, decisión y notificación;
 *  - disciplinary_sanctions: ausencia generada por la suspensión y fecha de notificación (DIS-3);
 *  - parámetros de la organización del canal y de la disciplina.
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
            ALTER TABLE complaint_channels ADD COLUMN IF NOT EXISTS receiver_user_ids jsonb;

            -- Orden dentro del día (mensajes y bitácora solo guardan la fecha, RN-DEN-01).
            ALTER TABLE complaint_messages ADD COLUMN IF NOT EXISTS seq integer NOT NULL DEFAULT 0;
            ALTER TABLE complaint_events ADD COLUMN IF NOT EXISTS seq integer NOT NULL DEFAULT 0;
            ALTER TABLE complaints ADD COLUMN IF NOT EXISTS received_by_third_party boolean NOT NULL DEFAULT false;
            ALTER TABLE complaints ADD COLUMN IF NOT EXISTS report_enc text;
            ALTER TABLE complaints ADD COLUMN IF NOT EXISTS report_on date;
            ALTER TABLE complaints ADD COLUMN IF NOT EXISTS decided_on date;
            ALTER TABLE complaints ADD COLUMN IF NOT EXISTS decision_enc text;
            ALTER TABLE complaints ADD COLUMN IF NOT EXISTS closed_on date;
            ALTER TABLE complaints ADD COLUMN IF NOT EXISTS dismissal_reason_enc text;
            ALTER TABLE complaints ADD COLUMN IF NOT EXISTS outcome text CHECK (outcome IN ('substantiated','partially_substantiated','unsubstantiated','redirected'));

            CREATE TABLE IF NOT EXISTS complaint_involved_people (
            id uuid PRIMARY KEY DEFAULT uuid_v7(),
            tenant_id uuid NOT NULL REFERENCES tenants (id),
            complaint_id uuid NOT NULL,
            employment_id uuid NOT NULL,
            role text NOT NULL CHECK (role IN ('accused','witness','affected','other')),
            note_enc text,
            CONSTRAINT uq_complaint_involved_people_tenant_id UNIQUE (tenant_id, id),
            CONSTRAINT uq_complaint_involved_people_complaint_id_employment_id UNIQUE (tenant_id, complaint_id, employment_id),
            CONSTRAINT fk_complaint_involved_people_complaint_id FOREIGN KEY (tenant_id, complaint_id) REFERENCES complaints (tenant_id, id),
            CONSTRAINT fk_complaint_involved_people_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id)
            );
            COMMENT ON TABLE complaint_involved_people IS 'Personas mencionadas en la denuncia (denunciado, testigo, afectado) identificadas por los investigadores: no pueden ser asignadas ni ver el caso (RN-DEN-04). -- SENSIBLE: acceso por permiso de campo y registrado en data_access_logs.';
            CREATE INDEX IF NOT EXISTS ix_complaint_involved_people_employment_id ON complaint_involved_people (tenant_id, employment_id);
            ALTER TABLE complaint_involved_people ENABLE ROW LEVEL SECURITY;
            ALTER TABLE complaint_involved_people FORCE ROW LEVEL SECURITY;

            ALTER TABLE authority_communications ADD COLUMN IF NOT EXISTS receipt_file_id uuid;
            CREATE INDEX IF NOT EXISTS ix_authority_communications_receipt_file_id ON authority_communications (tenant_id, receipt_file_id);

            CREATE TABLE IF NOT EXISTS disciplinary_fault_types (
            id uuid PRIMARY KEY DEFAULT uuid_v7(),
            tenant_id uuid NOT NULL REFERENCES tenants (id),
            code text NOT NULL,
            name text NOT NULL,
            severity text NOT NULL CHECK (severity IN ('minor','serious','very_serious')),
            internal_rule_reference text NOT NULL,
            description text,
            defense_days smallint,
            is_active boolean NOT NULL DEFAULT true,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            deleted_at timestamptz,
            lock_version integer NOT NULL DEFAULT 1,
            CONSTRAINT uq_disciplinary_fault_types_tenant_id UNIQUE (tenant_id, id)
            );
            COMMENT ON TABLE disciplinary_fault_types IS 'Tipos de falta del reglamento interno, con la norma interna que se infringe y su plazo de descargos (DIS-1, RN-DIS-02).';
            CREATE UNIQUE INDEX IF NOT EXISTS uq_disciplinary_fault_types_code ON disciplinary_fault_types (tenant_id, code) WHERE deleted_at IS NULL;
            ALTER TABLE disciplinary_fault_types ENABLE ROW LEVEL SECURITY;
            ALTER TABLE disciplinary_fault_types FORCE ROW LEVEL SECURITY;

            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS disciplinary_fault_type_id uuid;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS incident_on date;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS internal_rule_reference text;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS origin text NOT NULL DEFAULT 'hr' CHECK (origin IN ('hr','manager_report','grievance'));
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS reported_by_user_id uuid;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS source_conclusion_enc text;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS charge_notified_on date;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS charge_notification_method text CHECK (charge_notification_method IN ('e_signature','physical_receipt'));
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS charge_document_id uuid;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS charge_receipt_file_id uuid;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS charge_signature_request_id uuid;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS defense_reminder_sent_on date;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS defense_submitted_on date;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS defense_enc text;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS defense_file_id uuid;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS defense_submitted_by text CHECK (defense_submitted_by IN ('employee','hr','none'));
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS decided_on date;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS decided_by_user_id uuid;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS decision_enc text;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS archive_reason_enc text;
            ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS measure_notified_on date;
            CREATE INDEX IF NOT EXISTS ix_disciplinary_cases_disciplinary_fault_type_id ON disciplinary_cases (tenant_id, disciplinary_fault_type_id);
            CREATE INDEX IF NOT EXISTS ix_disciplinary_cases_reported_by_user_id ON disciplinary_cases (tenant_id, reported_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_disciplinary_cases_charge_document_id ON disciplinary_cases (tenant_id, charge_document_id);
            CREATE INDEX IF NOT EXISTS ix_disciplinary_cases_charge_receipt_file_id ON disciplinary_cases (tenant_id, charge_receipt_file_id);
            CREATE INDEX IF NOT EXISTS ix_disciplinary_cases_charge_signature_request_id ON disciplinary_cases (tenant_id, charge_signature_request_id);
            CREATE INDEX IF NOT EXISTS ix_disciplinary_cases_defense_file_id ON disciplinary_cases (tenant_id, defense_file_id);
            CREATE INDEX IF NOT EXISTS ix_disciplinary_cases_decided_by_user_id ON disciplinary_cases (tenant_id, decided_by_user_id);

            ALTER TABLE disciplinary_sanctions ADD COLUMN IF NOT EXISTS absence_request_id uuid;
            ALTER TABLE disciplinary_sanctions ADD COLUMN IF NOT EXISTS notified_on date;
            CREATE INDEX IF NOT EXISTS ix_disciplinary_sanctions_absence_request_id ON disciplinary_sanctions (tenant_id, absence_request_id);

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'complaint_involved_people' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON complaint_involved_people USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'disciplinary_fault_types' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON disciplinary_fault_types USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_disciplinary_fault_types_touch') THEN
                CREATE TRIGGER trg_disciplinary_fault_types_touch BEFORE UPDATE ON disciplinary_fault_types FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON complaint_involved_people, disciplinary_fault_types TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON complaint_involved_people, disciplinary_fault_types TO gestia_platform;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_authority_communications_receipt_file_id') THEN
                ALTER TABLE authority_communications ADD CONSTRAINT fk_authority_communications_receipt_file_id FOREIGN KEY (tenant_id, receipt_file_id) REFERENCES stored_files (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_disciplinary_cases_disciplinary_fault_type_id') THEN
                ALTER TABLE disciplinary_cases ADD CONSTRAINT fk_disciplinary_cases_disciplinary_fault_type_id FOREIGN KEY (tenant_id, disciplinary_fault_type_id) REFERENCES disciplinary_fault_types (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_disciplinary_cases_reported_by_user_id') THEN
                ALTER TABLE disciplinary_cases ADD CONSTRAINT fk_disciplinary_cases_reported_by_user_id FOREIGN KEY (tenant_id, reported_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_disciplinary_cases_charge_document_id') THEN
                ALTER TABLE disciplinary_cases ADD CONSTRAINT fk_disciplinary_cases_charge_document_id FOREIGN KEY (tenant_id, charge_document_id) REFERENCES documents (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_disciplinary_cases_charge_receipt_file_id') THEN
                ALTER TABLE disciplinary_cases ADD CONSTRAINT fk_disciplinary_cases_charge_receipt_file_id FOREIGN KEY (tenant_id, charge_receipt_file_id) REFERENCES stored_files (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_disciplinary_cases_charge_signature_request_id') THEN
                ALTER TABLE disciplinary_cases ADD CONSTRAINT fk_disciplinary_cases_charge_signature_request_id FOREIGN KEY (tenant_id, charge_signature_request_id) REFERENCES signature_requests (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_disciplinary_cases_defense_file_id') THEN
                ALTER TABLE disciplinary_cases ADD CONSTRAINT fk_disciplinary_cases_defense_file_id FOREIGN KEY (tenant_id, defense_file_id) REFERENCES stored_files (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_disciplinary_cases_decided_by_user_id') THEN
                ALTER TABLE disciplinary_cases ADD CONSTRAINT fk_disciplinary_cases_decided_by_user_id FOREIGN KEY (tenant_id, decided_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_disciplinary_sanctions_absence_request_id') THEN
                ALTER TABLE disciplinary_sanctions ADD CONSTRAINT fk_disciplinary_sanctions_absence_request_id FOREIGN KEY (tenant_id, absence_request_id) REFERENCES absence_requests (tenant_id, id);
              END IF;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
            ('denuncias.alerta_dias_antes', 'grievances', 'Alerta de plazo por vencer en denuncias (días)', 'DEN-6 · RN-DEN-07: días antes del vencimiento de cada plazo del procedimiento en que se alerta a los asignados al caso. Política de la organización.', 'integer', '1'::jsonb, ARRAY['organization'], '{"min": 0, "max": 10}'::jsonb),
            ('denuncias.estadistica_minimo_casos', 'grievances', 'Mínimo de casos para mostrar una categoría en las estadísticas', 'DEN · RN-DEN-11: las categorías con menos casos se agrupan en «otras» para no identificar a nadie.', 'integer', '3'::jsonb, ARRAY['organization'], '{"min": 2, "max": 20}'::jsonb),
            ('hostigamiento.capacitacion_vigencia_meses', 'grievances', 'Vigencia de la capacitación de prevención (meses)', 'DEN-7 · RN-DEN-17: meses durante los que una capacitación de prevención completada se considera al día (capacitación anual). Por validar con el especialista.', 'integer', '12'::jsonb, ARRAY['organization'], '{"min": 1, "max": 36}'::jsonb),
            ('hostigamiento.capacitacion_ingreso_dias', 'grievances', 'Plazo para la capacitación de prevención al ingreso (días)', 'DEN-7 · RN-DEN-17: días desde el ingreso en que el colaborador nuevo debe completar la capacitación de prevención. Política de la organización, por validar.', 'integer', '30'::jsonb, ARRAY['organization'], '{"min": 1, "max": 180}'::jsonb),
            ('disciplina.aviso_descargos_dias_antes', 'grievances', 'Aviso de plazo de descargos por vencer (días)', 'DIS-2: días antes del vencimiento del plazo de descargos en que se avisa al trabajador y a quien conduce el caso.', 'integer', '1'::jsonb, ARRAY['organization'], '{"min": 0, "max": 10}'::jsonb),
            ('disciplina.vigencia_amonestacion_verbal_meses', 'grievances', 'Vigencia como antecedente de la amonestación verbal (meses)', 'DIS-4 · RN-DIS-07: meses en que la medida cuenta para reincidencia; luego queda histórica. Política de la organización, por validar.', 'integer', '6'::jsonb, ARRAY['organization'], '{"min": 1, "max": 120}'::jsonb),
            ('disciplina.vigencia_amonestacion_escrita_meses', 'grievances', 'Vigencia como antecedente de la amonestación escrita (meses)', 'DIS-4 · RN-DIS-07: meses en que la medida cuenta para reincidencia; luego queda histórica. Política de la organización, por validar.', 'integer', '12'::jsonb, ARRAY['organization'], '{"min": 1, "max": 120}'::jsonb),
            ('disciplina.vigencia_suspension_meses', 'grievances', 'Vigencia como antecedente de la suspensión (meses)', 'DIS-4 · RN-DIS-07: meses en que la medida cuenta para reincidencia; luego queda histórica. Política de la organización, por validar.', 'integer', '24'::jsonb, ARRAY['organization'], '{"min": 1, "max": 120}'::jsonb),
            ('disciplina.vigencia_otra_medida_meses', 'grievances', 'Vigencia como antecedente de otras medidas (meses)', 'DIS-4 · RN-DIS-07: meses en que una medida de otro tipo cuenta para reincidencia. Política de la organización, por validar.', 'integer', '12'::jsonb, ARRAY['organization'], '{"min": 1, "max": 120}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: las denuncias, los casos disciplinarios y sus actos son registro del procedimiento (regla 2).
    }
};
