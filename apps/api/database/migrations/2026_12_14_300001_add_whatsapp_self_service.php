<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * WHA-1 a WHA-5 · Autoservicio por WhatsApp:
 *  - whatsapp_contacts: estado de la vinculación (pendiente, vinculado, revocado) con motivo y autor de la revocación;
 *  - whatsapp_conversations: paso del menú en curso (context), última reverificación, derivación e intentos fallidos;
 *  - whatsapp_messages: el id del proveedor es único (el webhook repetido no se procesa dos veces);
 *  - whatsapp_document_links: enlaces de un solo uso a boletas y constancias (solo el hash del token);
 *  - vacation_requests.channel: origen de la solicitud (portal o WhatsApp, RN-WHA-04);
 *  - attendance_punches.method admite «whatsapp» (WHA-5) y asistencia.metodos_permitidos lo ofrece;
 *  - user_tokens admite los códigos de vinculación y de reverificación por WhatsApp;
 *  - parámetros de la organización del canal (reverificación, sesión, entrega de documentos y caducidad del enlace).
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
            ALTER TABLE whatsapp_contacts ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'pending';
            ALTER TABLE whatsapp_contacts ADD COLUMN IF NOT EXISTS revoked_at timestamptz;
            ALTER TABLE whatsapp_contacts ADD COLUMN IF NOT EXISTS revoke_reason text;
            ALTER TABLE whatsapp_contacts ADD COLUMN IF NOT EXISTS revoked_by_user_id uuid;
            ALTER TABLE whatsapp_contacts DROP CONSTRAINT IF EXISTS whatsapp_contacts_status_check;
            ALTER TABLE whatsapp_contacts ADD CONSTRAINT whatsapp_contacts_status_check CHECK (status IN ('pending','linked','revoked'));
            DO $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_whatsapp_contacts_revoked_by_user_id') THEN
                ALTER TABLE whatsapp_contacts ADD CONSTRAINT fk_whatsapp_contacts_revoked_by_user_id FOREIGN KEY (tenant_id, revoked_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
            END $$;
            DROP INDEX IF EXISTS ix_whatsapp_contacts_person_id;
            CREATE INDEX IF NOT EXISTS ix_whatsapp_contacts_revoked_by_user_id ON whatsapp_contacts (tenant_id, revoked_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_whatsapp_contacts_person_id_status ON whatsapp_contacts (tenant_id, person_id, status);
            COMMENT ON TABLE whatsapp_contacts IS 'Número de WhatsApp de una persona (E-11). WHA-1: el número queda vinculado (linked) solo tras verificar el documento y un código enviado por otro medio; sin vincular no recibe ningún dato (RN-WHA-01). Desvincular desde el portal, por RRHH o por cese lo deja revocado (RN-WHA-06); el mismo número puede volver a vincularse con una verificación nueva.';

            ALTER TABLE whatsapp_conversations ADD COLUMN IF NOT EXISTS context jsonb;
            ALTER TABLE whatsapp_conversations ADD COLUMN IF NOT EXISTS step_up_at timestamptz;
            ALTER TABLE whatsapp_conversations ADD COLUMN IF NOT EXISTS handoff_requested_at timestamptz;
            ALTER TABLE whatsapp_conversations ADD COLUMN IF NOT EXISTS failed_attempts integer NOT NULL DEFAULT 0;
            COMMENT ON TABLE whatsapp_conversations IS 'Conversación de autoservicio. WHA-2: intent y context guardan el paso del menú guiado en curso (fechas por confirmar, tipo de marca); step_up_at es la última reverificación con código (RN-WHA-02); handoff_requested_at marca la derivación a RRHH (RN-WHA-07).';

            DO $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'uq_whatsapp_messages_provider_message_id') THEN
                ALTER TABLE whatsapp_messages ADD CONSTRAINT uq_whatsapp_messages_provider_message_id UNIQUE (tenant_id, provider_message_id);
              END IF;
            END $$;
            COMMENT ON TABLE whatsapp_messages IS 'Mensajes entrantes y salientes y la acción que ejecutaron (boleta, vacaciones, constancia, marcación). El id del proveedor es único: un mensaje entregado dos veces por el webhook se procesa una sola vez.';

            CREATE TABLE IF NOT EXISTS whatsapp_document_links (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              whatsapp_contact_id uuid NOT NULL,
              user_id uuid NOT NULL,
              kind text NOT NULL CHECK (kind IN ('payslip','certificate')),
              ref_id uuid NOT NULL,
              token_hash text NOT NULL,
              expires_at timestamptz NOT NULL,
              used_at timestamptz,
              used_ip text,
              created_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT uq_whatsapp_document_links_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_whatsapp_document_links_token_hash UNIQUE (tenant_id, token_hash),
              CONSTRAINT fk_whatsapp_document_links_whatsapp_contact_id FOREIGN KEY (tenant_id, whatsapp_contact_id) REFERENCES whatsapp_contacts (tenant_id, id),
              CONSTRAINT fk_whatsapp_document_links_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE whatsapp_document_links IS 'WHA-3 · Enlace de un solo uso para abrir una boleta o una constancia pedida por WhatsApp (RN-WHA-03): solo se guarda el hash del token; caduca (parámetro whatsapp.enlace_minutos) y al usarse queda registrado como acceso del trabajador. Nunca viajan montos por el chat.';
            CREATE INDEX IF NOT EXISTS ix_whatsapp_document_links_whatsapp_contact_id ON whatsapp_document_links (tenant_id, whatsapp_contact_id);
            CREATE INDEX IF NOT EXISTS ix_whatsapp_document_links_user_id ON whatsapp_document_links (tenant_id, user_id);
            ALTER TABLE whatsapp_document_links ENABLE ROW LEVEL SECURITY;
            ALTER TABLE whatsapp_document_links FORCE ROW LEVEL SECURITY;
            DO $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'whatsapp_document_links' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON whatsapp_document_links USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON whatsapp_document_links TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON whatsapp_document_links TO gestia_platform;
              END IF;
            END $$;

            ALTER TABLE vacation_requests ADD COLUMN IF NOT EXISTS channel text NOT NULL DEFAULT 'portal';
            ALTER TABLE vacation_requests DROP CONSTRAINT IF EXISTS vacation_requests_channel_check;
            ALTER TABLE vacation_requests ADD CONSTRAINT vacation_requests_channel_check CHECK (channel IN ('portal','whatsapp'));

            ALTER TABLE user_tokens DROP CONSTRAINT IF EXISTS user_tokens_purpose_check;
            ALTER TABLE user_tokens ADD CONSTRAINT user_tokens_purpose_check CHECK (purpose IN ('invite','otp_login','password_reset','email_verify','phone_verify','signature_otp','whatsapp_link','whatsapp_step_up'));

            ALTER TABLE attendance_punches DROP CONSTRAINT IF EXISTS attendance_punches_method_check;
            ALTER TABLE attendance_punches ADD CONSTRAINT attendance_punches_method_check CHECK (method IN ('web','app','qr','kiosk','pin','biometric','crew','api','import','manual','whatsapp'));

            UPDATE parameter_definitions SET description = 'Métodos de marcación habilitados (whatsapp: WHA-5, con ubicación compartida).',
              options = '["web", "app", "qr", "kiosk", "pin", "biometric", "crew", "api", "whatsapp"]'::jsonb
             WHERE code = 'asistencia.metodos_permitidos';

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
            ('whatsapp.reverificacion_minutos', 'whatsapp', 'Reverificación por WhatsApp (minutos)', 'WHA-1 · RN-WHA-02 · Minutos que vale la última verificación con código: pasado ese tiempo se pide un código nuevo antes de entregar una boleta o constancia, crear una solicitud o aprobar.', 'integer', '15'::jsonb, ARRAY['organization'], '{"min": 1, "max": 1440}'::jsonb),
            ('whatsapp.sesion_minutos', 'whatsapp', 'Sesión de conversación por WhatsApp (minutos)', 'WHA-1 · Minutos sin mensajes tras los que se olvida el paso en curso del menú (fechas por confirmar, tipo de marca) y se vuelve al menú.', 'integer', '30'::jsonb, ARRAY['organization'], '{"min": 5, "max": 1440}'::jsonb),
            ('whatsapp.entrega_documentos', 'whatsapp', 'Entrega de boletas y constancias por WhatsApp', 'WHA-3 · RN-WHA-03 · link: enlace de un solo uso que caduca; portal: solo se indica que el documento está en el portal, sin enlace. Nunca se envían montos ni el archivo en el chat.', 'select', '"link"'::jsonb, ARRAY['organization'], '["link", "portal"]'::jsonb),
            ('whatsapp.enlace_minutos', 'whatsapp', 'Caducidad del enlace de documentos (minutos)', 'WHA-3 · Minutos que dura el enlace de un solo uso a una boleta o constancia.', 'integer', '30'::jsonb, ARRAY['organization'], '{"min": 5, "max": 1440}'::jsonb)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin vuelta atrás: los datos del canal y el origen de las solicitudes son historia.
    }
};
