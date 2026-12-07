<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * NOM-12 · Régimen agrario: opción del trabajador sobre la gratificación y la CTS con vigencia y documento
 * (RN-PE-AGR-02) y convocatorias de temporada a los extrabajadores con derecho preferencial (RN-PE-AGR-09), con sus permisos.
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
            CREATE TABLE IF NOT EXISTS pe_agrarian_benefit_options (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              employment_id uuid NOT NULL,
              benefit_payment text NOT NULL CHECK (benefit_payment IN ('prorated_daily','semiannual')),
              document_id uuid,
              reason text,
              recorded_by_user_id uuid,
              valid_from date NOT NULL,
              valid_to date,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_pe_agrarian_benefit_options_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT ck_pe_agrarian_benefit_options_vigencia CHECK (valid_to IS NULL OR valid_to >= valid_from),
              CONSTRAINT ex_pe_agrarian_benefit_options_vigencia EXCLUDE USING gist (tenant_id WITH =, employment_id WITH =, daterange(valid_from, valid_to, '[]') WITH &&) DEFERRABLE INITIALLY IMMEDIATE,
              CONSTRAINT fk_pe_agrarian_benefit_options_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id),
              CONSTRAINT fk_pe_agrarian_benefit_options_document_id FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
              CONSTRAINT fk_pe_agrarian_benefit_options_recorded_by_user_id FOREIGN KEY (tenant_id, recorded_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE pe_agrarian_benefit_options IS 'NOM-12 · RN-PE-AGR-02 · Opción del trabajador agrario sobre la gratificación y la CTS (prorrateadas en la remuneración diaria o en las oportunidades del régimen general), con vigencia y el documento de elección; el cambio rige desde el periodo siguiente.';
            CREATE INDEX IF NOT EXISTS ix_pe_agrarian_benefit_options_document_id ON pe_agrarian_benefit_options (tenant_id, document_id);
            CREATE INDEX IF NOT EXISTS ix_pe_agrarian_benefit_options_recorded_by_user_id ON pe_agrarian_benefit_options (tenant_id, recorded_by_user_id);
            ALTER TABLE pe_agrarian_benefit_options ENABLE ROW LEVEL SECURITY;
            ALTER TABLE pe_agrarian_benefit_options FORCE ROW LEVEL SECURITY;
            DO $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'pe_agrarian_benefit_options' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON pe_agrarian_benefit_options USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_pe_agrarian_benefit_options_touch') THEN
                CREATE TRIGGER trg_pe_agrarian_benefit_options_touch BEFORE UPDATE ON pe_agrarian_benefit_options FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON pe_agrarian_benefit_options TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON pe_agrarian_benefit_options TO gestia_platform;
              END IF;
            END $$;
            CREATE TABLE IF NOT EXISTS pe_agrarian_season_calls (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              legal_entity_id uuid NOT NULL,
              season_name text NOT NULL,
              season_starts_on date NOT NULL,
              call_deadline date,
              status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','sent','closed')),
              sent_at timestamptz,
              closed_at timestamptz,
              created_by_user_id uuid,
              sent_by_user_id uuid,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_pe_agrarian_season_calls_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_pe_agrarian_season_calls_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
              CONSTRAINT fk_pe_agrarian_season_calls_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id),
              CONSTRAINT fk_pe_agrarian_season_calls_sent_by_user_id FOREIGN KEY (tenant_id, sent_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE pe_agrarian_season_calls IS 'NOM-12 · RN-PE-AGR-09 · Convocatoria de una temporada agraria a los extrabajadores con derecho preferencial de contratación, con constancia de envío.';
            CREATE INDEX IF NOT EXISTS ix_pe_agrarian_season_calls_legal_entity_id ON pe_agrarian_season_calls (tenant_id, legal_entity_id);
            CREATE INDEX IF NOT EXISTS ix_pe_agrarian_season_calls_created_by_user_id ON pe_agrarian_season_calls (tenant_id, created_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_pe_agrarian_season_calls_sent_by_user_id ON pe_agrarian_season_calls (tenant_id, sent_by_user_id);
            ALTER TABLE pe_agrarian_season_calls ENABLE ROW LEVEL SECURITY;
            ALTER TABLE pe_agrarian_season_calls FORCE ROW LEVEL SECURITY;
            DO $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'pe_agrarian_season_calls' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON pe_agrarian_season_calls USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_pe_agrarian_season_calls_touch') THEN
                CREATE TRIGGER trg_pe_agrarian_season_calls_touch BEFORE UPDATE ON pe_agrarian_season_calls FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON pe_agrarian_season_calls TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON pe_agrarian_season_calls TO gestia_platform;
              END IF;
            END $$;
            CREATE TABLE IF NOT EXISTS pe_agrarian_season_call_invitees (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              season_call_id uuid NOT NULL,
              person_id uuid NOT NULL,
              previous_hires smallint NOT NULL,
              last_employment_id uuid,
              notified_at timestamptz,
              notification_channel text,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_pe_agrarian_season_call_invitees_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_pe_agrarian_season_call_invitees_season_call_id_person_id UNIQUE (tenant_id, season_call_id, person_id),
              CONSTRAINT fk_pe_agrarian_season_call_invitees_season_call_id FOREIGN KEY (tenant_id, season_call_id) REFERENCES pe_agrarian_season_calls (tenant_id, id),
              CONSTRAINT fk_pe_agrarian_season_call_invitees_person_id FOREIGN KEY (tenant_id, person_id) REFERENCES people (tenant_id, id),
              CONSTRAINT fk_pe_agrarian_season_call_invitees_last_employment_id FOREIGN KEY (tenant_id, last_employment_id) REFERENCES employments (tenant_id, id)
            );
            COMMENT ON TABLE pe_agrarian_season_call_invitees IS 'NOM-12 · Extrabajador convocado a una temporada agraria: contrataciones previas que dan la preferencia y constancia del aviso.';
            CREATE INDEX IF NOT EXISTS ix_pe_agrarian_season_call_invitees_person_id ON pe_agrarian_season_call_invitees (tenant_id, person_id);
            CREATE INDEX IF NOT EXISTS ix_pe_agrarian_season_call_invitees_last_employment_id ON pe_agrarian_season_call_invitees (tenant_id, last_employment_id);
            ALTER TABLE pe_agrarian_season_call_invitees ENABLE ROW LEVEL SECURITY;
            ALTER TABLE pe_agrarian_season_call_invitees FORCE ROW LEVEL SECURITY;
            DO $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'pe_agrarian_season_call_invitees' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON pe_agrarian_season_call_invitees USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_pe_agrarian_season_call_invitees_touch') THEN
                CREATE TRIGGER trg_pe_agrarian_season_call_invitees_touch BEFORE UPDATE ON pe_agrarian_season_call_invitees FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON pe_agrarian_season_call_invitees TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON pe_agrarian_season_call_invitees TO gestia_platform;
              END IF;
            END $$;
            INSERT INTO permissions (code, module_code, resource, action, kind, is_sensitive, description) VALUES
              ('payroll.agrarian_benefit_options.view', 'payroll', 'agrarian_benefit_options', 'view', 'action', false, 'Ver la opción del trabajador agrario sobre gratificación y CTS'),
              ('payroll.agrarian_benefit_options.create', 'payroll', 'agrarian_benefit_options', 'create', 'action', false, 'Registrar la opción del trabajador agrario sobre gratificación y CTS'),
              ('payroll.agrarian_season_calls.view', 'payroll', 'agrarian_season_calls', 'view', 'action', false, 'Ver convocatorias de temporada agraria y extrabajadores con derecho preferencial'),
              ('payroll.agrarian_season_calls.create', 'payroll', 'agrarian_season_calls', 'create', 'action', false, 'Crear convocatorias de temporada agraria'),
              ('payroll.agrarian_season_calls.send', 'payroll', 'agrarian_season_calls', 'send', 'action', false, 'Enviar convocatorias de temporada agraria'),
              ('payroll.agrarian_season_calls.close', 'payroll', 'agrarian_season_calls', 'close', 'action', false, 'Cerrar convocatorias de temporada agraria')
            ON CONFLICT (code) DO NOTHING;
            INSERT INTO system_role_permissions (role_code, permission_code, scope) VALUES
              ('admin_empresa', 'payroll.agrarian_benefit_options.view', 'organization'),
              ('admin_empresa', 'payroll.agrarian_benefit_options.create', 'organization'),
              ('admin_empresa', 'payroll.agrarian_season_calls.view', 'organization'),
              ('admin_empresa', 'payroll.agrarian_season_calls.create', 'organization'),
              ('admin_empresa', 'payroll.agrarian_season_calls.send', 'organization'),
              ('admin_empresa', 'payroll.agrarian_season_calls.close', 'organization'),
              ('rrhh', 'payroll.agrarian_benefit_options.view', 'organization'),
              ('rrhh', 'payroll.agrarian_benefit_options.create', 'organization'),
              ('rrhh', 'payroll.agrarian_season_calls.view', 'organization'),
              ('payroll', 'payroll.agrarian_benefit_options.view', 'organization'),
              ('payroll', 'payroll.agrarian_benefit_options.create', 'organization'),
              ('payroll', 'payroll.agrarian_season_calls.view', 'organization'),
              ('payroll', 'payroll.agrarian_season_calls.create', 'organization'),
              ('payroll', 'payroll.agrarian_season_calls.send', 'organization'),
              ('payroll', 'payroll.agrarian_season_calls.close', 'organization'),
              ('auditor', 'payroll.agrarian_benefit_options.view', 'organization'),
              ('auditor', 'payroll.agrarian_season_calls.view', 'organization'),
              ('contador', 'payroll.agrarian_season_calls.view', 'organization')
            ON CONFLICT DO NOTHING;
            INSERT INTO role_permissions (tenant_id, role_id, permission_code, scope)
            SELECT r.tenant_id, r.id, srp.permission_code, srp.scope
            FROM roles r
            JOIN system_role_permissions srp ON srp.role_code = r.system_role_code
            WHERE srp.permission_code LIKE 'payroll.agrarian_%'
            AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.tenant_id = r.tenant_id AND rp.role_id = r.id AND rp.permission_code = srp.permission_code);
            SQL);
    }

    public function down(): void
    {
        // Sin reversión: son datos laborales con vigencia (regla 2).
    }
};
