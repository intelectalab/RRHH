<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * HSD-1 a HSD-7 · Mesa de ayuda de RRHH:
 *  - colas con agentes, modo de asignación y supervisor (ticket_queues, ticket_queue_members);
 *  - plazos de SLA por prioridad (sla_policy_targets) y aviso por vencer en la política;
 *  - respuestas predefinidas (ticket_response_templates);
 *  - en tickets: cola, datos del formulario, reloj del SLA (pausa, incumplimientos, aviso, escalamiento),
 *    valoración y solicitud de origen; en ticket_categories: cola y prioridad por defecto;
 *  - en ticket_messages: artículo insertado y eventos de escalamiento, cambio de cola y valoración;
 *  - en la base de conocimiento: preguntas frecuentes (kb_articles.kind) y estado y descripción de categorías;
 *  - parámetros de cierre automático, horario hábil y aviso de SLA.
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
            CREATE TABLE IF NOT EXISTS sla_policy_targets (
            id uuid PRIMARY KEY DEFAULT uuid_v7(),
            tenant_id uuid NOT NULL REFERENCES tenants (id),
            sla_policy_id uuid NOT NULL,
            priority text NOT NULL DEFAULT 'normal' CHECK (priority IN ('low','normal','high','urgent')),
            first_response_hours integer NOT NULL,
            resolution_hours integer NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            CONSTRAINT uq_sla_policy_targets_tenant_id UNIQUE (tenant_id, id),
            CONSTRAINT uq_sla_policy_targets_sla_policy_id_priority UNIQUE (tenant_id, sla_policy_id, priority),
            CONSTRAINT fk_sla_policy_targets_sla_policy_id FOREIGN KEY (tenant_id, sla_policy_id) REFERENCES sla_policies (tenant_id, id)
            );
            COMMENT ON TABLE sla_policy_targets IS 'Plazos de una política de SLA por prioridad (HSD-3).';
            ALTER TABLE sla_policy_targets ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sla_policy_targets FORCE ROW LEVEL SECURITY;
            CREATE TABLE IF NOT EXISTS ticket_queues (
            id uuid PRIMARY KEY DEFAULT uuid_v7(),
            tenant_id uuid NOT NULL REFERENCES tenants (id),
            name text NOT NULL,
            description text,
            assignment_mode text NOT NULL DEFAULT 'manual' CHECK (assignment_mode IN ('manual','round_robin')),
            supervisor_user_id uuid,
            is_confidential boolean NOT NULL DEFAULT false,
            last_assigned_user_id uuid,
            status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            deleted_at timestamptz,
            lock_version integer NOT NULL DEFAULT 1,
            CONSTRAINT uq_ticket_queues_tenant_id UNIQUE (tenant_id, id),
            CONSTRAINT fk_ticket_queues_supervisor_user_id FOREIGN KEY (tenant_id, supervisor_user_id) REFERENCES users (tenant_id, id),
            CONSTRAINT fk_ticket_queues_last_assigned_user_id FOREIGN KEY (tenant_id, last_assigned_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE ticket_queues IS 'Cola de atención de la mesa de ayuda con su modo de asignación y supervisor (HSD-4).';
            CREATE UNIQUE INDEX IF NOT EXISTS uq_ticket_queues_name ON ticket_queues (tenant_id, name) WHERE deleted_at IS NULL;
            CREATE INDEX IF NOT EXISTS ix_ticket_queues_supervisor_user_id ON ticket_queues (tenant_id, supervisor_user_id);
            CREATE INDEX IF NOT EXISTS ix_ticket_queues_last_assigned_user_id ON ticket_queues (tenant_id, last_assigned_user_id);
            ALTER TABLE ticket_queues ENABLE ROW LEVEL SECURITY;
            ALTER TABLE ticket_queues FORCE ROW LEVEL SECURITY;
            CREATE TABLE IF NOT EXISTS ticket_queue_members (
            id uuid PRIMARY KEY DEFAULT uuid_v7(),
            tenant_id uuid NOT NULL REFERENCES tenants (id),
            ticket_queue_id uuid NOT NULL,
            user_id uuid NOT NULL,
            is_active boolean NOT NULL DEFAULT true,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            CONSTRAINT uq_ticket_queue_members_tenant_id UNIQUE (tenant_id, id),
            CONSTRAINT uq_ticket_queue_members_ticket_queue_id_user_id UNIQUE (tenant_id, ticket_queue_id, user_id),
            CONSTRAINT fk_ticket_queue_members_ticket_queue_id FOREIGN KEY (tenant_id, ticket_queue_id) REFERENCES ticket_queues (tenant_id, id),
            CONSTRAINT fk_ticket_queue_members_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE ticket_queue_members IS 'Agentes de una cola (solo ven las colas a las que pertenecen).';
            CREATE INDEX IF NOT EXISTS ix_ticket_queue_members_user_id ON ticket_queue_members (tenant_id, user_id);
            ALTER TABLE ticket_queue_members ENABLE ROW LEVEL SECURITY;
            ALTER TABLE ticket_queue_members FORCE ROW LEVEL SECURITY;
            CREATE TABLE IF NOT EXISTS ticket_response_templates (
            id uuid PRIMARY KEY DEFAULT uuid_v7(),
            tenant_id uuid NOT NULL REFERENCES tenants (id),
            name text NOT NULL,
            body text NOT NULL,
            ticket_queue_id uuid,
            kb_article_id uuid,
            status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            deleted_at timestamptz,
            CONSTRAINT uq_ticket_response_templates_tenant_id UNIQUE (tenant_id, id),
            CONSTRAINT fk_ticket_response_templates_ticket_queue_id FOREIGN KEY (tenant_id, ticket_queue_id) REFERENCES ticket_queues (tenant_id, id),
            CONSTRAINT fk_ticket_response_templates_kb_article_id FOREIGN KEY (tenant_id, kb_article_id) REFERENCES kb_articles (tenant_id, id)
            );
            COMMENT ON TABLE ticket_response_templates IS 'Respuestas predefinidas de la mesa de ayuda, por cola o para todas (HSD-4).';
            CREATE INDEX IF NOT EXISTS ix_ticket_response_templates_ticket_queue_id ON ticket_response_templates (tenant_id, ticket_queue_id);
            CREATE INDEX IF NOT EXISTS ix_ticket_response_templates_kb_article_id ON ticket_response_templates (tenant_id, kb_article_id);
            ALTER TABLE ticket_response_templates ENABLE ROW LEVEL SECURITY;
            ALTER TABLE ticket_response_templates FORCE ROW LEVEL SECURITY;

            DO $$ BEGIN
            IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'sla_policy_targets' AND policyname = 'tenant_isolation') THEN
            CREATE POLICY tenant_isolation ON sla_policy_targets USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_sla_policy_targets_touch') THEN
            CREATE TRIGGER trg_sla_policy_targets_touch BEFORE UPDATE ON sla_policy_targets FOR EACH ROW EXECUTE FUNCTION set_updated_at();
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON sla_policy_targets TO gestia_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON sla_policy_targets TO gestia_platform;
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'ticket_queues' AND policyname = 'tenant_isolation') THEN
            CREATE POLICY tenant_isolation ON ticket_queues USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_ticket_queues_touch') THEN
            CREATE TRIGGER trg_ticket_queues_touch BEFORE UPDATE ON ticket_queues FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON ticket_queues TO gestia_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON ticket_queues TO gestia_platform;
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'ticket_queue_members' AND policyname = 'tenant_isolation') THEN
            CREATE POLICY tenant_isolation ON ticket_queue_members USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_ticket_queue_members_touch') THEN
            CREATE TRIGGER trg_ticket_queue_members_touch BEFORE UPDATE ON ticket_queue_members FOR EACH ROW EXECUTE FUNCTION set_updated_at();
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON ticket_queue_members TO gestia_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON ticket_queue_members TO gestia_platform;
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'ticket_response_templates' AND policyname = 'tenant_isolation') THEN
            CREATE POLICY tenant_isolation ON ticket_response_templates USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
            END IF;
            IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_ticket_response_templates_touch') THEN
            CREATE TRIGGER trg_ticket_response_templates_touch BEFORE UPDATE ON ticket_response_templates FOR EACH ROW EXECUTE FUNCTION set_updated_at();
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON ticket_response_templates TO gestia_app;
            END IF;
            IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
            GRANT SELECT, INSERT, UPDATE, DELETE ON ticket_response_templates TO gestia_platform;
            END IF;
            END $$;

            ALTER TABLE sla_policies ADD COLUMN IF NOT EXISTS warn_before_pct smallint NOT NULL DEFAULT 80;
            ALTER TABLE sla_policies ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived'));
            ALTER TABLE ticket_categories ADD COLUMN IF NOT EXISTS ticket_queue_id uuid;
            ALTER TABLE ticket_categories ADD COLUMN IF NOT EXISTS default_priority text NOT NULL DEFAULT 'normal' CHECK (default_priority IN ('low','normal','high','urgent'));
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS ticket_queue_id uuid;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS form_data jsonb;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS sla_paused_at timestamptz;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS sla_paused_minutes integer NOT NULL DEFAULT 0;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS first_response_breached boolean NOT NULL DEFAULT false;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS resolution_breached boolean NOT NULL DEFAULT false;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS sla_warned_at timestamptz;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS escalated_at timestamptz;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS satisfaction_comment text;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS satisfaction_rated_at timestamptz;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS satisfaction_requested_at timestamptz;
            ALTER TABLE tickets ADD COLUMN IF NOT EXISTS parent_ticket_id uuid;
            ALTER TABLE ticket_messages ADD COLUMN IF NOT EXISTS kb_article_id uuid;
            ALTER TABLE ticket_messages DROP CONSTRAINT IF EXISTS ticket_messages_event_check;
            ALTER TABLE ticket_messages ADD CONSTRAINT ticket_messages_event_check CHECK (event IN ('created','assigned','info_requested','replied','resolved','reopened','closed','comment','escalated','queue_changed','rated'));
            ALTER TABLE kb_categories ADD COLUMN IF NOT EXISTS description text;
            ALTER TABLE kb_categories ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived'));
            ALTER TABLE kb_articles ADD COLUMN IF NOT EXISTS kind text NOT NULL DEFAULT 'article' CHECK (kind IN ('article','faq'));
            CREATE INDEX IF NOT EXISTS ix_ticket_categories_ticket_queue_id ON ticket_categories (tenant_id, ticket_queue_id);
            CREATE INDEX IF NOT EXISTS ix_tickets_parent_ticket_id ON tickets (tenant_id, parent_ticket_id);
            CREATE INDEX IF NOT EXISTS ix_tickets_ticket_queue_id_status ON tickets (tenant_id, ticket_queue_id, status);
            CREATE INDEX IF NOT EXISTS ix_ticket_messages_kb_article_id ON ticket_messages (tenant_id, kb_article_id);

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_ticket_categories_ticket_queue_id') THEN
                ALTER TABLE ticket_categories ADD CONSTRAINT fk_ticket_categories_ticket_queue_id FOREIGN KEY (tenant_id, ticket_queue_id) REFERENCES ticket_queues (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_tickets_ticket_queue_id') THEN
                ALTER TABLE tickets ADD CONSTRAINT fk_tickets_ticket_queue_id FOREIGN KEY (tenant_id, ticket_queue_id) REFERENCES ticket_queues (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_tickets_parent_ticket_id') THEN
                ALTER TABLE tickets ADD CONSTRAINT fk_tickets_parent_ticket_id FOREIGN KEY (tenant_id, parent_ticket_id) REFERENCES tickets (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_ticket_messages_kb_article_id') THEN
                ALTER TABLE ticket_messages ADD CONSTRAINT fk_ticket_messages_kb_article_id FOREIGN KEY (tenant_id, kb_article_id) REFERENCES kb_articles (tenant_id, id);
              END IF;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
            ('mesa_ayuda.cierre_sin_respuesta_dias', 'helpdesk', 'Cierre por falta de respuesta (días hábiles)', 'HSD-2 · RN-HSD-03: días hábiles en «esperando información» sin respuesta del solicitante tras los cuales la solicitud se cierra sola con aviso. Valor de la organización, por validar.', 'integer', '5'::jsonb, ARRAY['organization'], NULL),
            ('mesa_ayuda.cierre_resuelto_dias', 'helpdesk', 'Cierre de resueltas (días hábiles)', 'HSD-2 · RN-HSD-06: días hábiles en «resuelto» sin reapertura tras los cuales la solicitud pasa a «cerrado» y ya no admite reapertura. Valor de la organización, por validar.', 'integer', '3'::jsonb, ARRAY['organization'], NULL),
            ('mesa_ayuda.horario_inicio', 'helpdesk', 'Inicio del horario de atención', 'HSD-3 · RN-HSD-01: hora de inicio del horario hábil (zona horaria de la empresa) sobre el que corre el reloj del SLA; los días de descanso y feriados salen del calendario de la empresa (CFG-8).', 'time', '"09:00"'::jsonb, ARRAY['organization','legal_entity'], NULL),
            ('mesa_ayuda.horario_fin', 'helpdesk', 'Fin del horario de atención', 'HSD-3 · RN-HSD-01: hora de fin del horario hábil sobre el que corre el reloj del SLA.', 'time', '"18:00"'::jsonb, ARRAY['organization','legal_entity'], NULL),
            ('mesa_ayuda.aviso_sla_pct', 'helpdesk', 'Aviso de SLA por vencer (% consumido)', 'HSD-3 · RN-HSD-04: porcentaje del plazo consumido desde el cual se avisa al responsable y al supervisor de la cola, si la política de SLA no define otro.', 'integer', '80'::jsonb, ARRAY['organization'], NULL)
            ON CONFLICT (code) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: las solicitudes, su historial y sus plazos son registro de la atención (regla 2).
    }
};
