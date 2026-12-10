<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CIN-1 a CIN-4 · Comunicación interna:
 *  - posts: revisión (RN-CIN-05), versión y versión anterior (RN-CIN-06), canales, adjuntos, publicación solo al equipo,
 *    fechas de publicación y archivo, tamaño de la audiencia al publicar y publicaciones automáticas de celebración.
 *  - post_audiences: subunidades, puesto, equipo de un jefe y lista de personas (CIN-2).
 *  - post_reads: relación laboral, medio de la confirmación y quién la registró en kiosko o en físico (CIN-3).
 *  - post_ack_reminders: recordatorios al destinatario y a su jefe (RN-CIN-07).
 *  - celebration_templates, people.show_birthday y eventos con inscripción (CIN-4).
 *  - parámetros comunicaciones.* y celebraciones.cumpleanos_visible_por_defecto.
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
            ALTER TABLE people ADD COLUMN IF NOT EXISTS show_birthday boolean;

            ALTER TABLE posts DROP CONSTRAINT IF EXISTS posts_status_check;
            ALTER TABLE posts ADD CONSTRAINT posts_status_check CHECK (status IN ('draft','in_review','scheduled','published','archived'));
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS version integer NOT NULL DEFAULT 1;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS previous_post_id uuid;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS channels jsonb NOT NULL DEFAULT '["in_app"]'::jsonb;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS attachment_file_ids jsonb NOT NULL DEFAULT '[]'::jsonb;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS team_only boolean NOT NULL DEFAULT false;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS submitted_at timestamptz;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS reviewed_by_user_id uuid;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS reviewed_at timestamptz;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS review_comment text;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS published_at timestamptz;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS archived_at timestamptz;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS audience_size integer;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS is_automatic boolean NOT NULL DEFAULT false;
            ALTER TABLE posts ADD COLUMN IF NOT EXISTS celebration_key text;
            CREATE UNIQUE INDEX IF NOT EXISTS uq_posts_celebration_key ON posts (tenant_id, celebration_key) WHERE deleted_at IS NULL;
            CREATE INDEX IF NOT EXISTS ix_posts_previous_post_id ON posts (tenant_id, previous_post_id);
            CREATE INDEX IF NOT EXISTS ix_posts_reviewed_by_user_id ON posts (tenant_id, reviewed_by_user_id);

            ALTER TABLE post_audiences ADD COLUMN IF NOT EXISTS include_subunits boolean NOT NULL DEFAULT true;
            ALTER TABLE post_audiences ADD COLUMN IF NOT EXISTS job_profile_id uuid;
            ALTER TABLE post_audiences ADD COLUMN IF NOT EXISTS manager_employment_id uuid;
            ALTER TABLE post_audiences ADD COLUMN IF NOT EXISTS employment_id uuid;
            CREATE INDEX IF NOT EXISTS ix_post_audiences_job_profile_id ON post_audiences (tenant_id, job_profile_id);
            CREATE INDEX IF NOT EXISTS ix_post_audiences_manager_employment_id ON post_audiences (tenant_id, manager_employment_id);
            CREATE INDEX IF NOT EXISTS ix_post_audiences_employment_id ON post_audiences (tenant_id, employment_id);

            ALTER TABLE post_reads ADD COLUMN IF NOT EXISTS employment_id uuid;
            ALTER TABLE post_reads ADD COLUMN IF NOT EXISTS confirmed_via text CHECK (confirmed_via IN ('web','mobile','kiosk','paper'));
            ALTER TABLE post_reads ADD COLUMN IF NOT EXISTS registered_by_user_id uuid;
            CREATE INDEX IF NOT EXISTS ix_post_reads_employment_id ON post_reads (tenant_id, employment_id);
            CREATE INDEX IF NOT EXISTS ix_post_reads_registered_by_user_id ON post_reads (tenant_id, registered_by_user_id);

            ALTER TABLE calendar_events ADD COLUMN IF NOT EXISTS registration_required boolean NOT NULL DEFAULT false;
            ALTER TABLE calendar_events ADD COLUMN IF NOT EXISTS capacity integer;
            ALTER TABLE calendar_events ADD COLUMN IF NOT EXISTS registration_closes_at timestamptz;
            ALTER TABLE calendar_events ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'scheduled' CHECK (status IN ('scheduled','cancelled'));

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_posts_previous_post_id') THEN
                ALTER TABLE posts ADD CONSTRAINT fk_posts_previous_post_id FOREIGN KEY (tenant_id, previous_post_id) REFERENCES posts (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_posts_reviewed_by_user_id') THEN
                ALTER TABLE posts ADD CONSTRAINT fk_posts_reviewed_by_user_id FOREIGN KEY (tenant_id, reviewed_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_post_audiences_job_profile_id') THEN
                ALTER TABLE post_audiences ADD CONSTRAINT fk_post_audiences_job_profile_id FOREIGN KEY (tenant_id, job_profile_id) REFERENCES job_profiles (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_post_audiences_manager_employment_id') THEN
                ALTER TABLE post_audiences ADD CONSTRAINT fk_post_audiences_manager_employment_id FOREIGN KEY (tenant_id, manager_employment_id) REFERENCES employments (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_post_audiences_employment_id') THEN
                ALTER TABLE post_audiences ADD CONSTRAINT fk_post_audiences_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_post_reads_employment_id') THEN
                ALTER TABLE post_reads ADD CONSTRAINT fk_post_reads_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_post_reads_registered_by_user_id') THEN
                ALTER TABLE post_reads ADD CONSTRAINT fk_post_reads_registered_by_user_id FOREIGN KEY (tenant_id, registered_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
            END $$;

            CREATE TABLE IF NOT EXISTS post_ack_reminders (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              post_id uuid NOT NULL,
              user_id uuid NOT NULL,
              stage text NOT NULL CHECK (stage IN ('recipient','manager')),
              sent_at timestamptz NOT NULL,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_post_ack_reminders_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_post_ack_reminders_post_id_user_id_stage UNIQUE (tenant_id, post_id, user_id, stage),
              CONSTRAINT fk_post_ack_reminders_post_id FOREIGN KEY (tenant_id, post_id) REFERENCES posts (tenant_id, id),
              CONSTRAINT fk_post_ack_reminders_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE post_ack_reminders IS 'Recordatorios de confirmación pendiente (RN-CIN-07): primero al destinatario y luego a su jefe.';
            CREATE INDEX IF NOT EXISTS ix_post_ack_reminders_user_id ON post_ack_reminders (tenant_id, user_id);

            CREATE TABLE IF NOT EXISTS celebration_templates (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              kind text NOT NULL CHECK (kind IN ('birthday','anniversary')),
              title_template text NOT NULL,
              body_template text NOT NULL,
              is_active boolean NOT NULL DEFAULT true,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              CONSTRAINT uq_celebration_templates_tenant_id UNIQUE (tenant_id, id)
            );
            COMMENT ON TABLE celebration_templates IS 'Plantillas editables de las publicaciones automáticas de cumpleaños y aniversarios (CIN-4).';
            CREATE UNIQUE INDEX IF NOT EXISTS uq_celebration_templates_kind ON celebration_templates (tenant_id, kind) WHERE deleted_at IS NULL;

            CREATE TABLE IF NOT EXISTS event_registrations (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              calendar_event_id uuid NOT NULL,
              user_id uuid NOT NULL,
              employment_id uuid,
              status text NOT NULL DEFAULT 'registered' CHECK (status IN ('registered','cancelled','attended','no_show')),
              registered_at timestamptz NOT NULL,
              cancelled_at timestamptz,
              attendance_marked_at timestamptz,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_event_registrations_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_event_registrations_calendar_event_id_user_id UNIQUE (tenant_id, calendar_event_id, user_id),
              CONSTRAINT fk_event_registrations_calendar_event_id FOREIGN KEY (tenant_id, calendar_event_id) REFERENCES calendar_events (tenant_id, id),
              CONSTRAINT fk_event_registrations_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id),
              CONSTRAINT fk_event_registrations_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id)
            );
            COMMENT ON TABLE event_registrations IS 'Inscripciones y asistencia a eventos de RRHH (CIN-4).';
            CREATE INDEX IF NOT EXISTS ix_event_registrations_user_id ON event_registrations (tenant_id, user_id);
            CREATE INDEX IF NOT EXISTS ix_event_registrations_employment_id ON event_registrations (tenant_id, employment_id);

            DO $$
            DECLARE t text;
            BEGIN
              FOREACH t IN ARRAY ARRAY['post_ack_reminders', 'celebration_templates', 'event_registrations'] LOOP
                EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
                EXECUTE format('ALTER TABLE %I FORCE ROW LEVEL SECURITY', t);
                IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = t AND policyname = 'tenant_isolation') THEN
                  EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (tenant_id = NULLIF(current_setting(''app.tenant_id'', true), '''')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting(''app.tenant_id'', true), '''')::uuid)', t);
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_'||t||'_touch') THEN
                  EXECUTE format('CREATE TRIGGER %I BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION set_updated_at()', 'trg_'||t||'_touch', t);
                END IF;
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                  EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON %I TO gestia_app', t);
                END IF;
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                  EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON %I TO gestia_platform', t);
                END IF;
              END LOOP;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('comunicaciones.roles_con_aprobacion', 'engagement', 'Publicaciones que requieren aprobación', 'CIN-1 · RN-CIN-05: roles de sistema cuyas publicaciones no salen hasta que RRHH o comunicaciones las aprueba (pasan por «en revisión»). Política de la organización.', 'list', '["manager"]'::jsonb, ARRAY['organization'], NULL),
              ('comunicaciones.plazo_confirmacion_dias', 'engagement', 'Plazo para confirmar la lectura (días)', 'CIN-3 · RN-CIN-07: días desde la publicación de un comunicado con lectura obligatoria en que se recuerda al destinatario que aún no confirma. Política de la organización.', 'integer', '5'::jsonb, ARRAY['organization','legal_entity'], '{"min": 1, "max": 60}'::jsonb),
              ('comunicaciones.escalar_jefe_dias', 'engagement', 'Aviso al jefe por lectura pendiente (días)', 'CIN-3 · RN-CIN-07: días después del recordatorio al destinatario en que, si sigue sin confirmar, se avisa a su jefe. Política de la organización.', 'integer', '3'::jsonb, ARRAY['organization','legal_entity'], '{"min": 1, "max": 60}'::jsonb),
              ('comunicaciones.publicar_celebraciones', 'engagement', 'Publicar cumpleaños y aniversarios', 'CIN-4: con «sí», cada día se publican de forma automática los cumpleaños (solo de quienes los muestran) y los aniversarios de ingreso, con las plantillas editables.', 'boolean', 'true'::jsonb, ARRAY['organization','legal_entity'], NULL),
              ('celebraciones.cumpleanos_visible_por_defecto', 'engagement', 'Cumpleaños visible por defecto', 'CIN-4 · RN-CIN-04: preferencia por defecto de quien no eligió si muestra su cumpleaños. Cada colaborador puede cambiarla desde su portal; solo se muestra el día, nunca el año ni la edad.', 'boolean', 'true'::jsonb, ARRAY['organization'], NULL)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: publicaciones, lecturas e inscripciones son evidencia (regla 2).
    }
};
