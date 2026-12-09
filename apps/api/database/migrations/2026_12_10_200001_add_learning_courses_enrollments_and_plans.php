<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LMS-1 a LMS-8 · Aprendizaje y plan anual de capacitación:
 *  - courses: competencia y nivel que acredita el curso (CMP-4), versión del contenido (RN-LMS-05) y fecha de publicación.
 *  - course_assessments.show_feedback y assessment_questions.explanation: retroalimentación (LMS-3).
 *  - course_assignment_rules: obligatoriedad y autor (LMS-5).
 *  - training_plans: notas, aprobación y cierre (LMS-7).
 *  - training_sessions: título, unidad, costo y sustento de una capacitación presencial o externa (LMS-8).
 *  - enrollments: obligatoriedad, versión cursada, última lección, completado con retraso, motivo de cancelación, autor
 *    y aviso de vencido (LMS-5, LMS-6, RN-LMS-02, RN-LMS-05).
 *  - lesson_progress: posición para retomar (LMS-2). certificates: archivo, emisor, revocación, aviso y recertificación
 *    (LMS-4, RN-LMS-03).
 *  - parámetro aprendizaje.recertificacion_anticipacion_dias.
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
            ALTER TABLE courses ADD COLUMN IF NOT EXISTS competency_id uuid;
            ALTER TABLE courses ADD COLUMN IF NOT EXISTS competency_level smallint;
            ALTER TABLE courses ADD COLUMN IF NOT EXISTS content_version smallint NOT NULL DEFAULT 1;
            ALTER TABLE courses ADD COLUMN IF NOT EXISTS published_at timestamptz;
            CREATE INDEX IF NOT EXISTS ix_courses_competency_id ON courses (tenant_id, competency_id);

            ALTER TABLE course_assessments ADD COLUMN IF NOT EXISTS show_feedback boolean NOT NULL DEFAULT true;
            ALTER TABLE assessment_questions ADD COLUMN IF NOT EXISTS explanation text;

            ALTER TABLE course_assignment_rules ADD COLUMN IF NOT EXISTS is_mandatory boolean NOT NULL DEFAULT true;
            ALTER TABLE course_assignment_rules ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            CREATE INDEX IF NOT EXISTS ix_course_assignment_rules_created_by_user_id ON course_assignment_rules (tenant_id, created_by_user_id);

            ALTER TABLE training_plans ADD COLUMN IF NOT EXISTS notes text;
            ALTER TABLE training_plans ADD COLUMN IF NOT EXISTS approved_by_user_id uuid;
            ALTER TABLE training_plans ADD COLUMN IF NOT EXISTS approved_at timestamptz;
            ALTER TABLE training_plans ADD COLUMN IF NOT EXISTS closed_at timestamptz;
            CREATE INDEX IF NOT EXISTS ix_training_plans_approved_by_user_id ON training_plans (tenant_id, approved_by_user_id);

            ALTER TABLE training_sessions ADD COLUMN IF NOT EXISTS evidence_file_id uuid;
            ALTER TABLE training_sessions ADD COLUMN IF NOT EXISTS cost numeric(14,2);
            ALTER TABLE training_sessions ADD COLUMN IF NOT EXISTS currency char(3);
            ALTER TABLE training_sessions ADD COLUMN IF NOT EXISTS title text;
            ALTER TABLE training_sessions ADD COLUMN IF NOT EXISTS org_unit_id uuid;
            CREATE INDEX IF NOT EXISTS ix_training_sessions_evidence_file_id ON training_sessions (tenant_id, evidence_file_id);
            CREATE INDEX IF NOT EXISTS ix_training_sessions_org_unit_id ON training_sessions (tenant_id, org_unit_id);

            ALTER TABLE enrollments ADD COLUMN IF NOT EXISTS is_mandatory boolean NOT NULL DEFAULT false;
            ALTER TABLE enrollments ADD COLUMN IF NOT EXISTS course_version smallint;
            ALTER TABLE enrollments ADD COLUMN IF NOT EXISTS last_course_lesson_id uuid;
            ALTER TABLE enrollments ADD COLUMN IF NOT EXISTS completed_late boolean NOT NULL DEFAULT false;
            ALTER TABLE enrollments ADD COLUMN IF NOT EXISTS cancelled_reason text;
            ALTER TABLE enrollments ADD COLUMN IF NOT EXISTS assigned_by_user_id uuid;
            ALTER TABLE enrollments ADD COLUMN IF NOT EXISTS overdue_notified_at timestamptz;
            DROP INDEX IF EXISTS ix_enrollments_course_id;
            CREATE INDEX IF NOT EXISTS ix_enrollments_last_course_lesson_id ON enrollments (tenant_id, last_course_lesson_id);
            CREATE INDEX IF NOT EXISTS ix_enrollments_assigned_by_user_id ON enrollments (tenant_id, assigned_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_enrollments_course_id_status ON enrollments (tenant_id, course_id, status);

            ALTER TABLE lesson_progress ADD COLUMN IF NOT EXISTS position_seconds integer;
            ALTER TABLE lesson_progress ADD COLUMN IF NOT EXISTS last_accessed_at timestamptz;

            ALTER TABLE certificates ADD COLUMN IF NOT EXISTS stored_file_id uuid;
            ALTER TABLE certificates ADD COLUMN IF NOT EXISTS issuer_name text;
            ALTER TABLE certificates ADD COLUMN IF NOT EXISTS revoked_at timestamptz;
            ALTER TABLE certificates ADD COLUMN IF NOT EXISTS revocation_reason text;
            ALTER TABLE certificates ADD COLUMN IF NOT EXISTS expiry_notified_at timestamptz;
            ALTER TABLE certificates ADD COLUMN IF NOT EXISTS recertification_enrollment_id uuid;
            CREATE INDEX IF NOT EXISTS ix_certificates_stored_file_id ON certificates (tenant_id, stored_file_id);
            CREATE INDEX IF NOT EXISTS ix_certificates_recertification_enrollment_id ON certificates (tenant_id, recertification_enrollment_id);

            DO $$
            DECLARE fk record;
            BEGIN
              FOR fk IN SELECT * FROM (VALUES
                ('courses', 'fk_courses_competency_id', 'competency_id', 'competencies'),
                ('course_assignment_rules', 'fk_course_assignment_rules_created_by_user_id', 'created_by_user_id', 'users'),
                ('training_plans', 'fk_training_plans_approved_by_user_id', 'approved_by_user_id', 'users'),
                ('training_sessions', 'fk_training_sessions_evidence_file_id', 'evidence_file_id', 'stored_files'),
                ('training_sessions', 'fk_training_sessions_org_unit_id', 'org_unit_id', 'org_units'),
                ('enrollments', 'fk_enrollments_last_course_lesson_id', 'last_course_lesson_id', 'course_lessons'),
                ('enrollments', 'fk_enrollments_assigned_by_user_id', 'assigned_by_user_id', 'users'),
                ('certificates', 'fk_certificates_stored_file_id', 'stored_file_id', 'stored_files'),
                ('certificates', 'fk_certificates_recertification_enrollment_id', 'recertification_enrollment_id', 'enrollments')
              ) AS t(tbl, name, col, ref) LOOP
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = fk.name) THEN
                  EXECUTE format('ALTER TABLE %I ADD CONSTRAINT %I FOREIGN KEY (tenant_id, %I) REFERENCES %I (tenant_id, id)', fk.tbl, fk.name, fk.col, fk.ref);
                END IF;
              END LOOP;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('aprendizaje.recertificacion_anticipacion_dias', 'learning', 'Anticipación de la recertificación (días)', 'LMS-4 · RN-LMS-03: días antes del vencimiento de un certificado en que se avisa a la persona y a su jefe y se crea la nueva inscripción del curso. Valor de la organización.', 'integer', '30'::jsonb, ARRAY['organization'], '{"min": 1, "max": 365}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Columnas aditivas: no se eliminan para no perder historia de capacitación.
    }
};
