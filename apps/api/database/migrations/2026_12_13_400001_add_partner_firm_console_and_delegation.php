<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EST-1 a EST-5 · Modo estudio contable:
 *  - partner_firms: organización propia del estudio (owner_tenant_id) y límite de clientes (RN-EST-07).
 *  - partner_firm_tenants: vigencia del vínculo (ended_on) y si lo creó el estudio.
 *  - partner_access_grants: quién revocó y nombre del estudio visto por el cliente.
 *  - partner_delegated_users, partner_sessions, partner_payroll_approvals, partner_batch_runs.
 *  - audit_events.actor_kind «partner» (RN-EST-06).
 *  - funciones partner_firm_sync, partner_firm_clients, partner_link_firm y partner_unlink_firm.
 *  - permiso partner.portal.approve_payroll y parámetros estudio.*.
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
ALTER TABLE audit_events DROP CONSTRAINT IF EXISTS audit_events_actor_kind_check;
ALTER TABLE audit_events ADD CONSTRAINT audit_events_actor_kind_check CHECK (actor_kind IN ('user','api_token','system','platform_support','ai_assistant','partner'));

ALTER TABLE partner_firms ADD COLUMN IF NOT EXISTS owner_tenant_id uuid;
ALTER TABLE partner_firms ADD COLUMN IF NOT EXISTS max_clients integer;
CREATE INDEX IF NOT EXISTS ix_partner_firms_owner_tenant_id ON partner_firms (owner_tenant_id);
ALTER TABLE partner_firm_tenants ADD COLUMN IF NOT EXISTS ended_on date;
ALTER TABLE partner_firm_tenants ADD COLUMN IF NOT EXISTS created_by_firm boolean NOT NULL DEFAULT false;
ALTER TABLE partner_access_grants ADD COLUMN IF NOT EXISTS revoked_by_user_id uuid;
ALTER TABLE partner_access_grants ADD COLUMN IF NOT EXISTS firm_name text NOT NULL DEFAULT '';
ALTER TABLE partner_access_grants ALTER COLUMN firm_name DROP DEFAULT;
CREATE INDEX IF NOT EXISTS ix_partner_access_grants_revoked_by_user_id ON partner_access_grants (tenant_id, revoked_by_user_id);
DO $$ BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_partner_firms_owner_tenant_id') THEN
    ALTER TABLE partner_firms ADD CONSTRAINT fk_partner_firms_owner_tenant_id FOREIGN KEY (owner_tenant_id) REFERENCES tenants (id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_partner_access_grants_revoked_by_user_id') THEN
    ALTER TABLE partner_access_grants ADD CONSTRAINT fk_partner_access_grants_revoked_by_user_id FOREIGN KEY (tenant_id, revoked_by_user_id) REFERENCES users (tenant_id, id);
  END IF;
END $$;

CREATE TABLE IF NOT EXISTS partner_delegated_users (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  partner_access_grant_id uuid NOT NULL,
  user_id uuid NOT NULL,
  firm_user_id uuid NOT NULL,
  firm_user_name text NOT NULL,
  firm_user_email text,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  lock_version integer NOT NULL DEFAULT 1,
  CONSTRAINT uq_partner_delegated_users_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT uq_partner_delegated_users_partner_access_grant_id_firm_user_id UNIQUE (tenant_id, partner_access_grant_id, firm_user_id),
  CONSTRAINT fk_partner_delegated_users_partner_access_grant_id FOREIGN KEY (tenant_id, partner_access_grant_id) REFERENCES partner_access_grants (tenant_id, id),
  CONSTRAINT fk_partner_delegated_users_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
);
COMMENT ON TABLE partner_delegated_users IS 'Usuario de la organización cliente con el que actúa cada persona del estudio (RN-EST-01, RN-EST-06): rol y alcance de la delegación, nombre y correo reales de la persona del estudio. Se desactiva al revocar.';
CREATE INDEX IF NOT EXISTS ix_partner_delegated_users_user_id ON partner_delegated_users (tenant_id, user_id);
ALTER TABLE partner_delegated_users ENABLE ROW LEVEL SECURITY;
ALTER TABLE partner_delegated_users FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS tenant_isolation ON partner_delegated_users;
CREATE POLICY tenant_isolation ON partner_delegated_users USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
DROP TRIGGER IF EXISTS trg_partner_delegated_users_touch ON partner_delegated_users;
CREATE TRIGGER trg_partner_delegated_users_touch BEFORE UPDATE ON partner_delegated_users FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();

CREATE TABLE IF NOT EXISTS partner_sessions (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  partner_access_grant_id uuid NOT NULL,
  user_id uuid NOT NULL,
  firm_user_id uuid NOT NULL,
  entry_token_hash text,  -- SENSIBLE
  entry_used_at timestamptz,
  user_session_id uuid,
  expires_at timestamptz NOT NULL,
  status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','active','ended','expired')),
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT uq_partner_sessions_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT fk_partner_sessions_partner_access_grant_id FOREIGN KEY (tenant_id, partner_access_grant_id) REFERENCES partner_access_grants (tenant_id, id),
  CONSTRAINT fk_partner_sessions_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
);
COMMENT ON TABLE partner_sessions IS 'Ingreso del estudio a una organización cliente por enlace de un solo uso (EST-1): vence solo y termina al revocar la delegación.';
CREATE INDEX IF NOT EXISTS ix_partner_sessions_partner_access_grant_id ON partner_sessions (tenant_id, partner_access_grant_id);
CREATE INDEX IF NOT EXISTS ix_partner_sessions_user_id ON partner_sessions (tenant_id, user_id);
CREATE INDEX IF NOT EXISTS ix_partner_sessions_expires_at ON partner_sessions (tenant_id, expires_at);
CREATE INDEX IF NOT EXISTS ix_partner_sessions_user_session_id ON partner_sessions (tenant_id, user_session_id);
ALTER TABLE partner_sessions ENABLE ROW LEVEL SECURITY;
ALTER TABLE partner_sessions FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS tenant_isolation ON partner_sessions;
CREATE POLICY tenant_isolation ON partner_sessions USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
DROP TRIGGER IF EXISTS trg_partner_sessions_touch ON partner_sessions;
CREATE TRIGGER trg_partner_sessions_touch BEFORE UPDATE ON partner_sessions FOR EACH ROW EXECUTE FUNCTION set_updated_at();

CREATE TABLE IF NOT EXISTS partner_payroll_approvals (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  payroll_period_id uuid NOT NULL,
  decision text NOT NULL CHECK (decision IN ('approved','rejected')),
  decided_by_user_id uuid NOT NULL,
  comment text,
  decided_at timestamptz NOT NULL DEFAULT now(),
  created_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT uq_partner_payroll_approvals_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT fk_partner_payroll_approvals_payroll_period_id FOREIGN KEY (tenant_id, payroll_period_id) REFERENCES payroll_periods (tenant_id, id),
  CONSTRAINT fk_partner_payroll_approvals_decided_by_user_id FOREIGN KEY (tenant_id, decided_by_user_id) REFERENCES users (tenant_id, id)
);
COMMENT ON TABLE partner_payroll_approvals IS 'Aprobación o rechazo de la planilla del periodo por la empresa cliente del estudio (EST-5), registrada antes del cierre.';
CREATE INDEX IF NOT EXISTS ix_partner_payroll_approvals_decided_by_user_id ON partner_payroll_approvals (tenant_id, decided_by_user_id);
CREATE INDEX IF NOT EXISTS ix_partner_payroll_approvals_payroll_period_id ON partner_payroll_approvals (tenant_id, payroll_period_id);
ALTER TABLE partner_payroll_approvals ENABLE ROW LEVEL SECURITY;
ALTER TABLE partner_payroll_approvals FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS tenant_isolation ON partner_payroll_approvals;
CREATE POLICY tenant_isolation ON partner_payroll_approvals USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);

CREATE TABLE IF NOT EXISTS partner_batch_runs (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  action text NOT NULL CHECK (action IN ('open_period','calculate','generate_files')),
  requested_by_user_id uuid NOT NULL,
  params jsonb,
  results jsonb,
  succeeded integer NOT NULL DEFAULT 0,
  failed integer NOT NULL DEFAULT 0,
  created_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT uq_partner_batch_runs_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT fk_partner_batch_runs_requested_by_user_id FOREIGN KEY (tenant_id, requested_by_user_id) REFERENCES users (tenant_id, id)
);
COMMENT ON TABLE partner_batch_runs IS 'Acciones en lote del estudio sobre sus clientes (EST-3, RN-EST-03): una fila por ejecución con el resultado separado de cada cliente.';
CREATE INDEX IF NOT EXISTS ix_partner_batch_runs_requested_by_user_id ON partner_batch_runs (tenant_id, requested_by_user_id);
ALTER TABLE partner_batch_runs ENABLE ROW LEVEL SECURITY;
ALTER TABLE partner_batch_runs FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS tenant_isolation ON partner_batch_runs;
CREATE POLICY tenant_isolation ON partner_batch_runs USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);

DROP FUNCTION IF EXISTS partner_link_firm(text);
DROP FUNCTION IF EXISTS partner_unlink_firm(uuid);
-- EST-1/EST-2 · Modo estudio contable. Estudios y vínculos estudio–cliente son tablas de la plataforma (el rol de
-- aplicación no las toca): estas funciones exponen solo lo de la organización activa. Desde la organización del
-- estudio: su ficha y la lista de clientes que lo autorizaron. Desde la organización cliente: vincular o desvincular
-- un estudio. Los datos de cada cliente se leen siempre dentro del contexto de ese cliente, nunca desde aquí.
CREATE OR REPLACE FUNCTION partner_firm_sync(p_name text, p_tax_id text, p_country text, p_email text, p_max integer) RETURNS uuid
  LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE t uuid := app_tenant_id(); v uuid;
BEGIN
  IF t IS NULL THEN
    RAISE EXCEPTION 'sin organización activa';
  END IF;
  SELECT id INTO v FROM partner_firms WHERE owner_tenant_id = t AND deleted_at IS NULL LIMIT 1;
  IF v IS NULL THEN
    INSERT INTO partner_firms (name, tax_id, country_code, contact_email, owner_tenant_id, max_clients)
      VALUES (left(p_name, 200), p_tax_id, p_country, p_email, t, p_max) RETURNING id INTO v;
  ELSE
    UPDATE partner_firms SET name = left(p_name, 200), tax_id = COALESCE(p_tax_id, tax_id), country_code = COALESCE(p_country, country_code),
      contact_email = COALESCE(p_email, contact_email), max_clients = p_max, updated_at = now() WHERE id = v;
  END IF;
  RETURN v;
END
$$;
CREATE OR REPLACE FUNCTION partner_firm_clients() RETURNS TABLE (tenant_id uuid, slug text, name text, status text, since date, ended_on date, created_by_firm boolean)
  LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
  SELECT l.tenant_id, t.slug, t.name, l.status, l.since, l.ended_on, l.created_by_firm
    FROM partner_firm_tenants l JOIN partner_firms f ON f.id = l.partner_firm_id JOIN tenants t ON t.id = l.tenant_id
   WHERE f.owner_tenant_id = app_tenant_id() AND f.deleted_at IS NULL AND f.status = 'active' AND t.deleted_at IS NULL
   ORDER BY t.name
$$;
CREATE OR REPLACE FUNCTION partner_link_firm(p_firm_tax_id text, p_on date) RETURNS jsonb
  LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE t uuid := app_tenant_id(); f partner_firms%ROWTYPE; n integer;
BEGIN
  IF t IS NULL THEN
    RAISE EXCEPTION 'sin organización activa';
  END IF;
  SELECT * INTO f FROM partner_firms WHERE tax_id = p_firm_tax_id AND deleted_at IS NULL AND status = 'active' AND owner_tenant_id IS NOT NULL LIMIT 1;
  IF f.id IS NULL OR f.owner_tenant_id = t THEN
    RETURN NULL;
  END IF;
  SELECT count(*) INTO n FROM partner_firm_tenants WHERE partner_firm_id = f.id AND status = 'active' AND tenant_id <> t;
  IF f.max_clients IS NOT NULL AND n >= f.max_clients THEN
    RAISE EXCEPTION 'partner_client_limit' USING ERRCODE = 'P0001';
  END IF;
  INSERT INTO partner_firm_tenants (partner_firm_id, tenant_id, status, since) VALUES (f.id, t, 'active', p_on)
    ON CONFLICT (partner_firm_id, tenant_id) DO UPDATE SET status = 'active', since = CASE WHEN partner_firm_tenants.status = 'active' THEN partner_firm_tenants.since ELSE p_on END, ended_on = NULL, updated_at = now();
  RETURN jsonb_build_object('firm_id', f.id, 'name', f.name, 'tax_id', f.tax_id);
END
$$;
CREATE OR REPLACE FUNCTION partner_unlink_firm(p_firm_id uuid, p_on date) RETURNS void
  LANGUAGE sql SECURITY DEFINER SET search_path = public AS $$
  UPDATE partner_firm_tenants SET status = 'revoked', ended_on = p_on, updated_at = now()
   WHERE partner_firm_id = p_firm_id AND tenant_id = app_tenant_id() AND status <> 'revoked'
$$;
REVOKE ALL ON FUNCTION partner_firm_sync(text, text, text, text, integer) FROM PUBLIC;
REVOKE ALL ON FUNCTION partner_firm_clients() FROM PUBLIC;
REVOKE ALL ON FUNCTION partner_link_firm(text, date) FROM PUBLIC;
REVOKE ALL ON FUNCTION partner_unlink_firm(uuid, date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION partner_firm_sync(text, text, text, text, integer) TO gestia_app;
GRANT EXECUTE ON FUNCTION partner_firm_clients() TO gestia_app;
GRANT EXECUTE ON FUNCTION partner_link_firm(text, date) TO gestia_app;
GRANT EXECUTE ON FUNCTION partner_unlink_firm(uuid, date) TO gestia_app;

GRANT SELECT, INSERT, UPDATE, DELETE ON partner_delegated_users, partner_sessions, partner_payroll_approvals, partner_batch_runs TO gestia_app, gestia_platform;

INSERT INTO permissions (code, module_code, resource, action, kind, is_sensitive, description) VALUES
  ('partner.portal.approve_payroll', 'payroll', 'portal', 'approve_payroll', 'action', false, '(Cliente) aprobar la planilla del periodo preparada por el estudio')
ON CONFLICT (code) DO NOTHING;
-- La empresa cliente delega sin contratar el módulo del estudio.
UPDATE permissions SET module_code = 'base' WHERE code = 'partner.clients.grant_access';
INSERT INTO system_role_permissions (role_code, permission_code, scope) VALUES
  ('admin_empresa', 'partner.portal.approve_payroll', 'organization')
ON CONFLICT DO NOTHING;
INSERT INTO role_permissions (tenant_id, role_id, permission_code, scope)
SELECT r.tenant_id, r.id, srp.permission_code, srp.scope
  FROM roles r
  JOIN system_role_permissions srp ON srp.role_code = r.system_role_code
 WHERE srp.permission_code = 'partner.portal.approve_payroll'
   AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.tenant_id = r.tenant_id AND rp.role_id = r.id AND rp.permission_code = srp.permission_code);

INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
  ('estudio.max_clientes', 'partner', 'Clientes que puede vincular el estudio', 'RN-EST-07 · Organizaciones cliente que el estudio puede tener vinculadas a la vez según su plan. Superado, no puede vincular otra.', 'integer', '25'::jsonb, ARRAY['organization'], '{"min": 1, "max": 2000}'::jsonb),
  ('estudio.ingreso_minutos', 'partner', 'Duración del enlace de ingreso del estudio (minutos)', 'EST-1 · Minutos que vale el enlace de un solo uso con el que una persona del estudio entra a una organización cliente.', 'integer', '10'::jsonb, ARRAY['organization'], '{"min": 1, "max": 60}'::jsonb),
  ('estudio.sesion_horas', 'partner', 'Duración de la sesión del estudio en el cliente (horas)', 'EST-1 · Horas que dura la sesión de una persona del estudio dentro de una organización cliente; vence sola y termina al revocar la delegación.', 'integer', '8'::jsonb, ARRAY['organization'], '{"min": 1, "max": 24}'::jsonb),
  ('estudio.aprobacion_cliente_obligatoria', 'partner', 'Aprobación de la empresa cliente antes del cierre', 'EST-5 · Con un estudio vinculado, el periodo de planilla no se cierra sin la aprobación registrada de la empresa cliente.', 'boolean', 'true'::jsonb, ARRAY['organization'], NULL)
ON CONFLICT (code) DO NOTHING;
SQL);
    }
};
