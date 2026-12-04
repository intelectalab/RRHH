<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * WEB-8 · WEB-11 · WEB-13 · Lo que la consola configura o modera del sitio: historial de los leads (asignación y
 * estado), popups, suscripciones al boletín con doble confirmación, comentarios moderados y prueba social con el
 * permiso del cliente (RN-WEB-12). Tablas de plataforma: sin organización ni RLS, fuera del alcance de gestia_app.
 *
 * database/schema.sql lo trae para instalaciones nuevas; aquí se agrega en bases existentes (idempotente).
 */
return new class extends Migration
{
    private const TABLES = ['web_lead_events', 'web_popups', 'web_newsletter_subscriptions', 'web_comments', 'web_testimonials'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS web_lead_events (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              web_lead_id uuid NOT NULL,
              action text NOT NULL,
              from_status text,
              to_status text,
              assigned_platform_user_id uuid,
              platform_user_id uuid,
              note text,
              occurred_at timestamptz NOT NULL,
              created_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT fk_web_lead_events_web_lead_id FOREIGN KEY (web_lead_id) REFERENCES web_leads (id),
              CONSTRAINT fk_web_lead_events_assigned_platform_user_id FOREIGN KEY (assigned_platform_user_id) REFERENCES platform_users (id),
              CONSTRAINT fk_web_lead_events_platform_user_id FOREIGN KEY (platform_user_id) REFERENCES platform_users (id)
            );
            COMMENT ON TABLE web_lead_events IS 'WEB-13 · Historial de cada lead: cambios de estado y de responsable, con quién y cuándo.';
            CREATE INDEX IF NOT EXISTS ix_web_lead_events_assigned_platform_user_id ON web_lead_events (assigned_platform_user_id);
            CREATE INDEX IF NOT EXISTS ix_web_lead_events_platform_user_id ON web_lead_events (platform_user_id);
            CREATE INDEX IF NOT EXISTS ix_web_lead_events_web_lead_id_occurred_at ON web_lead_events (web_lead_id, occurred_at);

            CREATE TABLE IF NOT EXISTS web_popups (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              name text NOT NULL,
              trigger text NOT NULL CHECK (trigger IN ('exit','scroll','time')),
              trigger_value integer NOT NULL DEFAULT 0,
              pages text[],
              excluded_pages text[],
              device text NOT NULL DEFAULT 'all' CHECK (device IN ('all','desktop','mobile')),
              frequency_days integer NOT NULL DEFAULT 7,
              locale text,
              title text NOT NULL,
              body text NOT NULL,
              cta_label text,
              cta_href text,
              status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','paused','archived')),
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1
            );
            COMMENT ON TABLE web_popups IS 'WEB-11 · Popups del sitio (salida, desplazamiento o tiempo en página) con reglas de páginas, dispositivo y frecuencia.';
            DROP TRIGGER IF EXISTS trg_web_popups_touch ON web_popups;
            CREATE TRIGGER trg_web_popups_touch BEFORE UPDATE ON web_popups FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();

            CREATE TABLE IF NOT EXISTS web_newsletter_subscriptions (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              email text NOT NULL,
              locale text,
              status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','confirmed','unsubscribed')),
              confirm_token_hash text NOT NULL,
              unsubscribe_token_hash text NOT NULL,
              confirmed_at timestamptz,
              unsubscribed_at timestamptz,
              source_page text,
              utm jsonb,
              consent_purpose text NOT NULL,
              consent_at timestamptz NOT NULL,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_web_newsletter_subscriptions_email UNIQUE (email),
              CONSTRAINT uq_web_newsletter_subscriptions_confirm_token_hash UNIQUE (confirm_token_hash),
              CONSTRAINT uq_web_newsletter_subscriptions_unsubscribe_token_hash UNIQUE (unsubscribe_token_hash)
            );
            COMMENT ON TABLE web_newsletter_subscriptions IS 'WEB-8 · Suscripciones al boletín con doble confirmación y baja en un clic (solo los hashes de los enlaces).';
            DROP TRIGGER IF EXISTS trg_web_newsletter_subscriptions_touch ON web_newsletter_subscriptions;
            CREATE TRIGGER trg_web_newsletter_subscriptions_touch BEFORE UPDATE ON web_newsletter_subscriptions FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();

            CREATE TABLE IF NOT EXISTS web_comments (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              article_slug text NOT NULL,
              locale text,
              author_name text NOT NULL,
              author_email text NOT NULL,
              body text NOT NULL,
              status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected')),
              moderated_by_platform_user_id uuid,
              moderated_at timestamptz,
              consent_at timestamptz NOT NULL,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT fk_web_comments_moderated_by_platform_user_id FOREIGN KEY (moderated_by_platform_user_id) REFERENCES platform_users (id)
            );
            COMMENT ON TABLE web_comments IS 'WEB-8 · Comentarios de los artículos del blog; solo se publican después de moderarlos.';
            CREATE INDEX IF NOT EXISTS ix_web_comments_moderated_by_platform_user_id ON web_comments (moderated_by_platform_user_id);
            CREATE INDEX IF NOT EXISTS ix_web_comments_article_slug_status ON web_comments (article_slug, status);
            DROP TRIGGER IF EXISTS trg_web_comments_touch ON web_comments;
            CREATE TRIGGER trg_web_comments_touch BEFORE UPDATE ON web_comments FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();

            CREATE TABLE IF NOT EXISTS web_testimonials (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              kind text NOT NULL CHECK (kind IN ('testimonial','logo','figure')),
              client_name text NOT NULL,
              quote text,
              author_name text,
              author_role text,
              logo_url text,
              figure_value text,
              figure_label text,
              locale text,
              permission_confirmed boolean NOT NULL DEFAULT false,
              permission_note text,
              permission_confirmed_at timestamptz,
              permission_confirmed_by_platform_user_id uuid,
              status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','published','archived')),
              sort_order integer NOT NULL DEFAULT 0,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT fk_web_testimonials_permission_confirmed_by_platform_user_id FOREIGN KEY (permission_confirmed_by_platform_user_id) REFERENCES platform_users (id)
            );
            COMMENT ON TABLE web_testimonials IS 'WEB-13 · Prueba social del sitio (testimonios, logos y cifras); solo se publica con el permiso del cliente confirmado (RN-WEB-12).';
            CREATE INDEX IF NOT EXISTS ix_web_testimonials_permission_confirmed_by_platform_user_id ON web_testimonials (permission_confirmed_by_platform_user_id);
            DROP TRIGGER IF EXISTS trg_web_testimonials_touch ON web_testimonials;
            CREATE TRIGGER trg_web_testimonials_touch BEFORE UPDATE ON web_testimonials FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();

            -- WEB-12 · Datos que pide la hoja de reclamación (tipo y número de documento, domicilio, menor de edad con
            -- su apoderado, bien contratado y monto reclamado) y la fecha de cierre.
            ALTER TABLE web_complaints
              ADD COLUMN IF NOT EXISTS consumer_doc_type text CHECK (consumer_doc_type IN ('dni','ce','passport','ruc')),
              ADD COLUMN IF NOT EXISTS consumer_address text,
              ADD COLUMN IF NOT EXISTS is_minor boolean NOT NULL DEFAULT false,
              ADD COLUMN IF NOT EXISTS guardian_name text,
              ADD COLUMN IF NOT EXISTS good_type text NOT NULL DEFAULT 'service' CHECK (good_type IN ('product','service')),
              ADD COLUMN IF NOT EXISTS good_description text,
              ADD COLUMN IF NOT EXISTS claimed_amount numeric(14,2),
              ADD COLUMN IF NOT EXISTS claimed_currency char(3),
              ADD COLUMN IF NOT EXISTS locale text,
              ADD COLUMN IF NOT EXISTS closed_at timestamptz,
              ADD COLUMN IF NOT EXISTS idempotency_key text;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'uq_web_complaints_idempotency_key') THEN
                ALTER TABLE web_complaints ADD CONSTRAINT uq_web_complaints_idempotency_key UNIQUE (idempotency_key);
              END IF;
            END $$;

            -- WEB-10 · Idioma, página de origen y consumo del modelo por conversación del chatbot.
            ALTER TABLE web_chat_sessions
              ADD COLUMN IF NOT EXISTS locale text,
              ADD COLUMN IF NOT EXISTS source_page text,
              ADD COLUMN IF NOT EXISTS message_count integer NOT NULL DEFAULT 0,
              ADD COLUMN IF NOT EXISTS input_tokens integer NOT NULL DEFAULT 0,
              ADD COLUMN IF NOT EXISTS output_tokens integer NOT NULL DEFAULT 0,
              ADD COLUMN IF NOT EXISTS model text;
            CREATE INDEX IF NOT EXISTS ix_web_chat_sessions_visitor_ref ON web_chat_sessions (visitor_ref);

            SQL);

        if (DB::selectOne("SELECT 1 AS x FROM pg_roles WHERE rolname = 'gestia_app'") !== null) {
            DB::statement('REVOKE ALL ON '.implode(', ', self::TABLES).' FROM gestia_app');
        }
        if (DB::selectOne("SELECT 1 AS x FROM pg_roles WHERE rolname = 'gestia_platform'") !== null) {
            DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON '.implode(', ', self::TABLES).' TO gestia_platform');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared('DROP TABLE IF EXISTS '.implode(', ', array_reverse(self::TABLES)));
    }
};
