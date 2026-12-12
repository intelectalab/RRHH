<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CUM-1 a CUM-8 · Cumplimiento Perú y SUNAFIL; SIN-1 a SIN-4 · Sindicatos y convenios:
 *  - compliance_obligations: clave por empresa (obligation_key), explicación del estado, datos usados y faltantes
 *    (RN-CUM-02, RN-CUM-03) y fecha del último cambio de estado.
 *  - compliance_evidences: archivo subido y vigencia desde (RN-CUM-10).
 *  - mailbox_notices: respuesta, cargo, fecha de respuesta y cierre (ME-45).
 *  - union_memberships: motivo de la desafiliación; collective_agreements: ámbito, aviso de vencimiento y decisión
 *    de continuidad (RN-SIN-06); cláusulas de licencia con días por año (RN-SIN-05).
 *  - catálogo de obligaciones del Perú (compliance_obligation_templates) y parámetros de la casilla y del convenio.
 *
 * kit/database/schema.sql trae todo para instalaciones nuevas; aquí se agrega en bases existentes (idempotente).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
-- compliance_obligations
ALTER TABLE compliance_obligations ADD COLUMN IF NOT EXISTS obligation_key text;
UPDATE compliance_obligations SET obligation_key = COALESCE(template_code, id::text) || COALESCE(':' || site_id::text, '') WHERE obligation_key IS NULL;
ALTER TABLE compliance_obligations ALTER COLUMN obligation_key SET NOT NULL;
ALTER TABLE compliance_obligations ADD COLUMN IF NOT EXISTS status_explanation text;
ALTER TABLE compliance_obligations ADD COLUMN IF NOT EXISTS evaluation_data jsonb;
ALTER TABLE compliance_obligations ADD COLUMN IF NOT EXISTS missing_data jsonb;
ALTER TABLE compliance_obligations ADD COLUMN IF NOT EXISTS status_changed_at timestamptz;
DROP INDEX IF EXISTS ix_compliance_obligations_legal_entity_id;
CREATE UNIQUE INDEX IF NOT EXISTS uq_compliance_obligations_legal_entity_id_obligation_key ON compliance_obligations (tenant_id, legal_entity_id, obligation_key) WHERE deleted_at IS NULL;
-- compliance_evidences
ALTER TABLE compliance_evidences ADD COLUMN IF NOT EXISTS stored_file_id uuid;
ALTER TABLE compliance_evidences ADD COLUMN IF NOT EXISTS valid_from date;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_compliance_evidences_stored_file_id') THEN ALTER TABLE compliance_evidences ADD CONSTRAINT fk_compliance_evidences_stored_file_id FOREIGN KEY (tenant_id, stored_file_id) REFERENCES stored_files (tenant_id, id); END IF; END $$;
CREATE INDEX IF NOT EXISTS ix_compliance_evidences_stored_file_id ON compliance_evidences (tenant_id, stored_file_id);
-- mailbox_notices
ALTER TABLE mailbox_notices ADD COLUMN IF NOT EXISTS response_document_id uuid;
ALTER TABLE mailbox_notices ADD COLUMN IF NOT EXISTS receipt_document_id uuid;
ALTER TABLE mailbox_notices ADD COLUMN IF NOT EXISTS answered_at timestamptz;
ALTER TABLE mailbox_notices ADD COLUMN IF NOT EXISTS closed_at timestamptz;
ALTER TABLE mailbox_notices ADD COLUMN IF NOT EXISTS close_reason text;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_mailbox_notices_response_document_id') THEN ALTER TABLE mailbox_notices ADD CONSTRAINT fk_mailbox_notices_response_document_id FOREIGN KEY (tenant_id, response_document_id) REFERENCES documents (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_mailbox_notices_receipt_document_id') THEN ALTER TABLE mailbox_notices ADD CONSTRAINT fk_mailbox_notices_receipt_document_id FOREIGN KEY (tenant_id, receipt_document_id) REFERENCES documents (tenant_id, id); END IF; END $$;
CREATE INDEX IF NOT EXISTS ix_mailbox_notices_response_document_id ON mailbox_notices (tenant_id, response_document_id);
CREATE INDEX IF NOT EXISTS ix_mailbox_notices_receipt_document_id ON mailbox_notices (tenant_id, receipt_document_id);
-- sindicatos y convenios
ALTER TABLE union_memberships ADD COLUMN IF NOT EXISTS end_reason text;
ALTER TABLE collective_agreements ADD COLUMN IF NOT EXISTS scope_filters jsonb;
ALTER TABLE collective_agreements ADD COLUMN IF NOT EXISTS expiry_notified_on date;
ALTER TABLE collective_agreements ADD COLUMN IF NOT EXISTS continuity_decision text;
ALTER TABLE collective_agreements ADD COLUMN IF NOT EXISTS continuity_note text;
ALTER TABLE collective_agreement_clauses ADD COLUMN IF NOT EXISTS leave_days_per_year numeric(6,2);
SQL);

        // Catálogo de obligaciones y parámetros (tablas de plataforma: el rol de la aplicación no las escribe).
        DB::unprepared(<<<'SQL'
INSERT INTO compliance_obligation_templates (country_code, code, name, legal_basis, frequency, applicability_rule, evidence_hint, module_code) VALUES
  ('PE', 'sst_committee', 'Comité o supervisor de seguridad y salud en el trabajo', 'Ley 29783 art. 29; DS 005-2012-TR art. 38-39', 'continuous', '{"kind": "data", "evaluator": "sst_committee", "threshold_parameter": "sst_comite_minimo_trabajadores"}'::jsonb, 'Acta de instalación y mandato vigente del comité o del supervisor.', 'compliance'),
  ('PE', 'sst_regulations', 'Reglamento interno de seguridad y salud en el trabajo', 'Ley 29783 art. 34', 'continuous', '{"kind": "evidence", "threshold_parameter": "sst_comite_minimo_trabajadores"}'::jsonb, 'Reglamento aprobado por el comité y entregado al personal.', 'compliance'),
  ('PE', 'sst_records', 'Registros obligatorios de seguridad y salud', 'Ley 29783 art. 28; DS 005-2012-TR art. 33', 'continuous', '{"kind": "evidence"}'::jsonb, 'Registros de accidentes, exámenes, inspecciones, capacitaciones, equipos y auditorías al día.', 'compliance'),
  ('PE', 'harassment_committee', 'Comité de intervención o delegado frente al hostigamiento sexual', 'Ley 27942; DS 014-2019-MIMP', 'continuous', '{"kind": "data", "evaluator": "harassment_committee"}'::jsonb, 'Acta de elección y conformación vigente.', 'compliance'),
  ('PE', 'salary_policy', 'Política salarial y cuadro de categorías y funciones', 'Ley 30709; DS 002-2018-TR', 'continuous', '{"kind": "data", "evaluator": "salary_policy"}'::jsonb, 'Política publicada y comunicada al personal.', 'compliance'),
  ('PE', 'life_insurance', 'Seguro de vida de ley para todo trabajador', 'DLeg 688', 'continuous', '{"kind": "data", "evaluator": "life_insurance"}'::jsonb, 'Póliza vigente con todos los trabajadores incluidos desde su primer día.', 'compliance'),
  ('PE', 'life_insurance_registration', 'Registro de la póliza de vida de ley ante la autoridad', 'DS 009-2020-TR', 'on_event', '{"kind": "data", "evaluator": "life_insurance_registration", "deadline_parameter": "vida_ley_registro_poliza_dias"}'::jsonb, 'Constancia de registro de la póliza.', 'compliance'),
  ('PE', 'sctr', 'Seguro complementario de trabajo de riesgo (salud y pensión)', 'Ley 26790; DS 003-98-SA', 'continuous', '{"kind": "data", "evaluator": "sctr"}'::jsonb, 'Pólizas de salud y pensión vigentes para los trabajadores de puestos o sedes de riesgo.', 'compliance'),
  ('PE', 'disability_quota', 'Cuota de empleo de personas con discapacidad', 'Ley 29973 art. 49', 'annual', '{"kind": "data", "evaluator": "disability_quota", "threshold_parameter": "discapacidad_cuota_minimo_trabajadores", "rate_parameter": "discapacidad_cuota_pct"}'::jsonb, 'Personas con discapacidad registradas con consentimiento o constancia de convocatorias y ajustes.', 'compliance'),
  ('PE', 'lactation_room', 'Lactario por centro de trabajo', 'Ley 29896; DS 001-2016-MIMP', 'continuous', '{"kind": "data", "evaluator": "lactation_room", "threshold_parameter": "lactario_minimo_mujeres_edad_fertil"}'::jsonb, 'Constancia de implementación del lactario en la sede.', 'compliance'),
  ('PE', 't_registro', 'T-Registro al día (altas, bajas y modificaciones)', 'DS 018-2007-TR', 'continuous', '{"kind": "evidence"}'::jsonb, 'Constancias de alta y baja presentadas dentro del plazo.', 'compliance'),
  ('PE', 'attendance_register', 'Registro de control de asistencia', 'DS 004-2006-TR', 'continuous', '{"kind": "evidence"}'::jsonb, 'Registro de asistencia del periodo disponible para la inspección.', 'compliance'),
  ('PE', 'internal_work_regulations', 'Reglamento interno de trabajo', 'DS 039-91-TR', 'continuous', '{"kind": "evidence", "threshold_parameter": "rit_minimo_trabajadores"}'::jsonb, 'Reglamento aprobado y entregado al personal.', 'compliance')
ON CONFLICT (code) DO UPDATE SET name = EXCLUDED.name, legal_basis = EXCLUDED.legal_basis, frequency = EXCLUDED.frequency,
  applicability_rule = EXCLUDED.applicability_rule, evidence_hint = EXCLUDED.evidence_hint, module_code = EXCLUDED.module_code;
INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
  ('cumplimiento.casilla_aviso_dias_habiles', 'compliance', 'Aviso previo al vencimiento de un requerimiento (días hábiles)', 'CUM-7 · RN-CUM-08 · Días hábiles antes del vencimiento de un requerimiento de la casilla en que se alerta al responsable. Política de la organización.', 'integer', '2'::jsonb, ARRAY['organization','legal_entity'], '{"min": 0, "max": 30}'::jsonb),
  ('cumplimiento.casilla_plazo_respuesta_dias_habiles', 'compliance', 'Plazo de respuesta por defecto de un requerimiento (días hábiles)', 'CUM-7 · RN-CUM-15 · Plazo por defecto cuando el documento de la autoridad no fija otro; el que fija el documento prevalece. Por validar con el especialista.', 'integer', '3'::jsonb, ARRAY['organization','legal_entity'], '{"min": 1, "max": 60}'::jsonb),
  ('sindicatos.aviso_vencimiento_convenio_dias', 'compliance', 'Aviso de vencimiento de un convenio colectivo (días)', 'SIN-4 · Días de anticipación con que se avisa a RRHH el vencimiento de un convenio colectivo.', 'integer', '60'::jsonb, ARRAY['organization','legal_entity'], '{"min": 1, "max": 365}'::jsonb)
ON CONFLICT (code) DO NOTHING;
SQL);
    }

    public function down(): void {}
};
