<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ENC-1 a ENC-8 · Encuestas, clima y eNPS (M-ENC):
 *  - surveys: versión y versión anterior (una encuesta publicada no cambia sus preguntas: se versiona), plantilla de
 *    origen, dimensiones, idiomas, recordatorios, participación mínima, encuestas automáticas por hito de ingreso o
 *    por salida, y fechas de cada estado de ME-30.
 *  - survey_questions: código estable, traducciones y lógica de salto.
 *  - survey_templates: plantillas propias de la organización (las de fábrica vienen con el producto).
 *  - survey_participations: segmento fijado al lanzar y código de acceso (enlace o kiosko) para personal sin correo.
 *  - survey_responses y survey_answers: identificador aleatorio (v4) en lugar de uuid v7, que codifica la hora
 *    (RN-ENC-01: la respuesta no se puede cruzar con el momento en que se marcó la participación).
 *  - survey_action_plans y survey_action_items: descripción, línea base, fechas y tarea vinculada (ENC-7).
 *  - parámetros encuestas.participacion_minima_pct, encuestas.recordatorio_dias y encuestas.recordatorios_maximos;
 *    encuestas.umbral_anonimato con mínimo de plataforma 3.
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
            CREATE TABLE IF NOT EXISTS survey_templates (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              name text NOT NULL,
              kind text NOT NULL CHECK (kind IN ('climate','engagement','onboarding','exit','pulse','enps','custom')),
              description text,
              dimensions text[],
              questions jsonb NOT NULL,
              legal_entity_id uuid,
              created_by_user_id uuid,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              CONSTRAINT uq_survey_templates_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_survey_templates_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
              CONSTRAINT fk_survey_templates_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE survey_templates IS 'Plantillas de encuesta propias de la organización con sus dimensiones y preguntas (ENC-2). Las de fábrica vienen con el producto.';
            CREATE INDEX IF NOT EXISTS ix_survey_templates_legal_entity_id ON survey_templates (tenant_id, legal_entity_id);
            CREATE INDEX IF NOT EXISTS ix_survey_templates_created_by_user_id ON survey_templates (tenant_id, created_by_user_id);
            ALTER TABLE survey_templates ENABLE ROW LEVEL SECURITY;
            ALTER TABLE survey_templates FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'survey_templates' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON survey_templates USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_survey_templates_touch') THEN
                CREATE TRIGGER trg_survey_templates_touch BEFORE UPDATE ON survey_templates FOR EACH ROW EXECUTE FUNCTION set_updated_at();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON survey_templates TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON survey_templates TO gestia_platform;
              END IF;
            END $$;

            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS version smallint NOT NULL DEFAULT 1;
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS previous_version_id uuid;
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS survey_template_id uuid;
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS template_code text;
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS dimensions text[];
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS languages text[];
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS reminder_every_days smallint;
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS min_participation_pct numeric(5,2);
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS delivery text NOT NULL DEFAULT 'manual' CHECK (delivery IN ('manual','automatic'));
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS trigger text NOT NULL DEFAULT 'none' CHECK (trigger IN ('none','hire_milestone','exit'));
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS trigger_day_offset smallint;
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS launched_at timestamptz;
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS closed_at timestamptz;
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS results_published_at timestamptz;
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS archived_at timestamptz;
            ALTER TABLE surveys ADD COLUMN IF NOT EXISTS low_participation_note text;
            CREATE INDEX IF NOT EXISTS ix_surveys_previous_version_id ON surveys (tenant_id, previous_version_id);
            CREATE INDEX IF NOT EXISTS ix_surveys_survey_template_id ON surveys (tenant_id, survey_template_id);
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_surveys_previous_version_id') THEN
                ALTER TABLE surveys ADD CONSTRAINT fk_surveys_previous_version_id FOREIGN KEY (tenant_id, previous_version_id) REFERENCES surveys (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_surveys_survey_template_id') THEN
                ALTER TABLE surveys ADD CONSTRAINT fk_surveys_survey_template_id FOREIGN KEY (tenant_id, survey_template_id) REFERENCES survey_templates (tenant_id, id);
              END IF;
            END $$;

            ALTER TABLE survey_questions ADD COLUMN IF NOT EXISTS question_code text;
            ALTER TABLE survey_questions ADD COLUMN IF NOT EXISTS translations jsonb;
            ALTER TABLE survey_questions ADD COLUMN IF NOT EXISTS logic jsonb;

            ALTER TABLE survey_participations ADD COLUMN IF NOT EXISTS segment_legal_entity_id uuid;
            ALTER TABLE survey_participations ADD COLUMN IF NOT EXISTS segment_site_id uuid;
            ALTER TABLE survey_participations ADD COLUMN IF NOT EXISTS segment_org_unit_id uuid;
            ALTER TABLE survey_participations ADD COLUMN IF NOT EXISTS segment_job_level_id uuid;
            ALTER TABLE survey_participations ADD COLUMN IF NOT EXISTS tenure_band text;
            ALTER TABLE survey_participations ADD COLUMN IF NOT EXISTS access_code_hash text;
            ALTER TABLE survey_participations ADD COLUMN IF NOT EXISTS access_code_enc text;
            ALTER TABLE survey_participations ADD COLUMN IF NOT EXISTS reminders_sent smallint NOT NULL DEFAULT 0;
            CREATE INDEX IF NOT EXISTS ix_survey_participations_segment_legal_entity_id ON survey_participations (tenant_id, segment_legal_entity_id);
            CREATE INDEX IF NOT EXISTS ix_survey_participations_segment_site_id ON survey_participations (tenant_id, segment_site_id);
            CREATE INDEX IF NOT EXISTS ix_survey_participations_segment_org_unit_id ON survey_participations (tenant_id, segment_org_unit_id);
            CREATE INDEX IF NOT EXISTS ix_survey_participations_segment_job_level_id ON survey_participations (tenant_id, segment_job_level_id);
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_survey_participations_segment_legal_entity_id') THEN
                ALTER TABLE survey_participations ADD CONSTRAINT fk_survey_participations_segment_legal_entity_id FOREIGN KEY (tenant_id, segment_legal_entity_id) REFERENCES legal_entities (tenant_id, id);
                ALTER TABLE survey_participations ADD CONSTRAINT fk_survey_participations_segment_site_id FOREIGN KEY (tenant_id, segment_site_id) REFERENCES sites (tenant_id, id);
                ALTER TABLE survey_participations ADD CONSTRAINT fk_survey_participations_segment_org_unit_id FOREIGN KEY (tenant_id, segment_org_unit_id) REFERENCES org_units (tenant_id, id);
                ALTER TABLE survey_participations ADD CONSTRAINT fk_survey_participations_segment_job_level_id FOREIGN KEY (tenant_id, segment_job_level_id) REFERENCES job_levels (tenant_id, id);
              END IF;
            END $$;

            ALTER TABLE survey_action_plans ADD COLUMN IF NOT EXISTS description text;
            ALTER TABLE survey_action_plans ADD COLUMN IF NOT EXISTS baseline_score numeric(6,2);
            ALTER TABLE survey_action_plans ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            ALTER TABLE survey_action_plans ADD COLUMN IF NOT EXISTS activated_at timestamptz;
            ALTER TABLE survey_action_plans ADD COLUMN IF NOT EXISTS completed_at timestamptz;
            ALTER TABLE survey_action_plans ADD COLUMN IF NOT EXISTS cancelled_reason text;
            ALTER TABLE survey_action_plans ADD COLUMN IF NOT EXISTS overdue_alerted_on date;
            CREATE INDEX IF NOT EXISTS ix_survey_action_plans_created_by_user_id ON survey_action_plans (tenant_id, created_by_user_id);
            ALTER TABLE survey_action_items ADD COLUMN IF NOT EXISTS hr_task_id uuid;
            ALTER TABLE survey_action_items ADD COLUMN IF NOT EXISTS completed_at timestamptz;
            CREATE INDEX IF NOT EXISTS ix_survey_action_items_hr_task_id ON survey_action_items (tenant_id, hr_task_id);
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_survey_action_plans_created_by_user_id') THEN
                ALTER TABLE survey_action_plans ADD CONSTRAINT fk_survey_action_plans_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_survey_action_items_hr_task_id') THEN
                ALTER TABLE survey_action_items ADD CONSTRAINT fk_survey_action_items_hr_task_id FOREIGN KEY (tenant_id, hr_task_id) REFERENCES hr_tasks (tenant_id, id);
              END IF;
            END $$;

            UPDATE parameter_definitions SET options = '{"min": 3, "max": 50}'::jsonb,
                   description = 'Mínimo de respuestas por segmento para mostrar resultados (C-06). RN-ENC-02: no puede fijarse por debajo del mínimo de la plataforma (3).'
             WHERE code = 'encuestas.umbral_anonimato';
            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('encuestas.participacion_minima_pct', 'engagement', 'Participación mínima para dar por válida la medición (%)', 'ENC · RN-ENC-09: si la participación de la encuesta no alcanza este porcentaje de invitados, publicar los resultados exige confirmarlo con una nota. Valor de la organización.', 'decimal', '50'::jsonb, ARRAY['organization'], '{"min": 0, "max": 100}'::jsonb),
              ('encuestas.recordatorio_dias', 'engagement', 'Recordatorio a quienes no respondieron (días)', 'ENC-3: cada cuántos días se recuerda la encuesta abierta a los invitados que aún no responden, si la encuesta no fija otro intervalo.', 'integer', '3'::jsonb, ARRAY['organization'], '{"min": 1, "max": 30}'::jsonb),
              ('encuestas.recordatorios_maximos', 'engagement', 'Recordatorios por invitado', 'ENC-3: máximo de recordatorios que recibe un invitado por encuesta.', 'integer', '3'::jsonb, ARRAY['organization'], '{"min": 0, "max": 10}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: las respuestas, la participación y los planes de acción son historia de la medición (regla 2).
    }
};
