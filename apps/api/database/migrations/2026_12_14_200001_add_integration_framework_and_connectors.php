<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * INT-1 a INT-7 · Integraciones:
 *  - integrations: fallos seguidos, última prueba, motivo de pausa y quién la instaló (INT-1, RN-INT-06);
 *  - integration_connectors: catálogo de conectores con adaptador falso (ERP, contabilidad, bancos, relojes, calendarios,
 *    evaluaciones y cursos externos);
 *  - payroll_payment_batches: envío por conexión directa del banco con doble aprobación (INT-3);
 *  - sso_connections: dominios que obligan SSO, mapeo de grupos y última sincronización del directorio (INT-5);
 *  - calendar_links: calendario corporativo que conecta cada usuario (INT-6);
 *  - permisos y el parámetro integraciones.fallos_para_pausar.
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
            ALTER TABLE integrations ADD COLUMN IF NOT EXISTS consecutive_failures integer NOT NULL DEFAULT 0;
            ALTER TABLE integrations ADD COLUMN IF NOT EXISTS last_test_at timestamptz;
            ALTER TABLE integrations ADD COLUMN IF NOT EXISTS last_test_ok boolean;
            ALTER TABLE integrations ADD COLUMN IF NOT EXISTS paused_reason text;
            ALTER TABLE integrations ADD COLUMN IF NOT EXISTS installed_by_user_id uuid;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_integrations_installed_by_user_id') THEN
                ALTER TABLE integrations ADD CONSTRAINT fk_integrations_installed_by_user_id FOREIGN KEY (tenant_id, installed_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
            END $$;
            CREATE INDEX IF NOT EXISTS ix_integrations_installed_by_user_id ON integrations (tenant_id, installed_by_user_id);

            ALTER TABLE payroll_payment_batches ADD COLUMN IF NOT EXISTS integration_id uuid;
            ALTER TABLE payroll_payment_batches ADD COLUMN IF NOT EXISTS transmission_status text CHECK (transmission_status IN ('pending_approval','approved','sent','failed','reconciled'));
            ALTER TABLE payroll_payment_batches ADD COLUMN IF NOT EXISTS transmission_requested_by_user_id uuid;
            ALTER TABLE payroll_payment_batches ADD COLUMN IF NOT EXISTS transmission_requested_at timestamptz;
            ALTER TABLE payroll_payment_batches ADD COLUMN IF NOT EXISTS transmission_approved_by_user_id uuid;
            ALTER TABLE payroll_payment_batches ADD COLUMN IF NOT EXISTS transmission_approved_at timestamptz;
            ALTER TABLE payroll_payment_batches ADD COLUMN IF NOT EXISTS transmission_error text;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_payroll_payment_batches_integration_id') THEN
                ALTER TABLE payroll_payment_batches ADD CONSTRAINT fk_payroll_payment_batches_integration_id FOREIGN KEY (tenant_id, integration_id) REFERENCES integrations (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_payroll_payment_batches_transmission_requested_by_user_id') THEN
                ALTER TABLE payroll_payment_batches ADD CONSTRAINT fk_payroll_payment_batches_transmission_requested_by_user_id FOREIGN KEY (tenant_id, transmission_requested_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_payroll_payment_batches_transmission_approved_by_user_id') THEN
                ALTER TABLE payroll_payment_batches ADD CONSTRAINT fk_payroll_payment_batches_transmission_approved_by_user_id FOREIGN KEY (tenant_id, transmission_approved_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
            END $$;
            CREATE INDEX IF NOT EXISTS ix_payroll_payment_batches_integration_id ON payroll_payment_batches (tenant_id, integration_id);
            CREATE INDEX IF NOT EXISTS ix_payroll_payment_batches_transmission_requested_by_user_id ON payroll_payment_batches (tenant_id, transmission_requested_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_payroll_payment_batches_transmission_approved_by_user_id ON payroll_payment_batches (tenant_id, transmission_approved_by_user_id);

            ALTER TABLE sso_connections ADD COLUMN IF NOT EXISTS enforced boolean NOT NULL DEFAULT false;
            ALTER TABLE sso_connections ADD COLUMN IF NOT EXISTS group_role_map jsonb;
            ALTER TABLE sso_connections ADD COLUMN IF NOT EXISTS last_directory_sync_at timestamptz;

            CREATE TABLE IF NOT EXISTS calendar_links (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              user_id uuid NOT NULL,
              integration_id uuid NOT NULL,
              account_email_enc text,  -- SENSIBLE (cifrado en la aplicación)
              block_absences boolean NOT NULL DEFAULT true,
              sync_meetings boolean NOT NULL DEFAULT true,
              status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','revoked')),
              revoked_at timestamptz,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_calendar_links_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_calendar_links_user_id_integration_id UNIQUE (tenant_id, user_id, integration_id),
              CONSTRAINT fk_calendar_links_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id),
              CONSTRAINT fk_calendar_links_integration_id FOREIGN KEY (tenant_id, integration_id) REFERENCES integrations (tenant_id, id)
            );
            COMMENT ON TABLE calendar_links IS 'Calendario corporativo que un usuario conecta para recibir entrevistas, reuniones, capacitaciones y bloqueos por ausencia (INT-6).';
            CREATE INDEX IF NOT EXISTS ix_calendar_links_integration_id ON calendar_links (tenant_id, integration_id);
            ALTER TABLE calendar_links ENABLE ROW LEVEL SECURITY;
            ALTER TABLE calendar_links FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'calendar_links' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON calendar_links USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_calendar_links_touch') THEN
                CREATE TRIGGER trg_calendar_links_touch BEFORE UPDATE ON calendar_links FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON calendar_links TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON calendar_links TO gestia_platform;
              END IF;
            END $$;

            INSERT INTO integration_connectors (code, name, category, has_fake_adapter, config_schema) VALUES
              ('sap_business_one', 'SAP Business One', 'erp', true, '{"fields": [{"key": "base_url", "label": "URL de la API", "secret": false, "required": true}, {"key": "api_key", "label": "Clave de API", "secret": true, "required": true}, {"key": "company_code", "label": "Código de empresa en el ERP", "secret": false, "required": false}], "reads": ["plan de cuentas", "centros de costo", "respuesta del asiento"], "writes": ["asientos de planilla y gastos"], "resources": ["accounts", "cost_centers"]}'::jsonb),
              ('odoo', 'Odoo', 'erp', true, '{"fields": [{"key": "base_url", "label": "URL de la API", "secret": false, "required": true}, {"key": "api_key", "label": "Clave de API", "secret": true, "required": true}, {"key": "company_code", "label": "Código de empresa en el ERP", "secret": false, "required": false}], "reads": ["plan de cuentas", "centros de costo", "respuesta del asiento"], "writes": ["asientos de planilla y gastos"], "resources": ["accounts", "cost_centers"]}'::jsonb),
              ('contabilidad_api', 'Sistema contable por API', 'accounting', true, '{"fields": [{"key": "base_url", "label": "URL de la API", "secret": false, "required": true}, {"key": "api_key", "label": "Clave de API", "secret": true, "required": true}, {"key": "company_code", "label": "Código de empresa en el ERP", "secret": false, "required": false}], "reads": ["plan de cuentas", "centros de costo", "respuesta del asiento"], "writes": ["asientos de planilla y gastos"], "resources": ["accounts", "cost_centers"]}'::jsonb),
              ('bcp_conexion_directa', 'BCP · conexión directa', 'bank', true, '{"fields": [{"key": "client_id", "label": "Identificador del cliente", "secret": false, "required": true}, {"key": "client_secret", "label": "Secreto del cliente", "secret": true, "required": true}, {"key": "debit_account", "label": "Cuenta de cargo", "secret": false, "required": true}], "reads": ["resultado del pago por abono"], "writes": ["lotes de pago (cuenta, monto y titular)"], "resources": ["payment_results"]}'::jsonb),
              ('bbva_conexion_directa', 'BBVA · conexión directa', 'bank', true, '{"fields": [{"key": "client_id", "label": "Identificador del cliente", "secret": false, "required": true}, {"key": "client_secret", "label": "Secreto del cliente", "secret": true, "required": true}, {"key": "debit_account", "label": "Cuenta de cargo", "secret": false, "required": true}], "reads": ["resultado del pago por abono"], "writes": ["lotes de pago (cuenta, monto y titular)"], "resources": ["payment_results"]}'::jsonb),
              ('interbank_conexion_directa', 'Interbank · conexión directa', 'bank', true, '{"fields": [{"key": "client_id", "label": "Identificador del cliente", "secret": false, "required": true}, {"key": "client_secret", "label": "Secreto del cliente", "secret": true, "required": true}, {"key": "debit_account", "label": "Cuenta de cargo", "secret": false, "required": true}], "reads": ["resultado del pago por abono"], "writes": ["lotes de pago (cuenta, monto y titular)"], "resources": ["payment_results"]}'::jsonb),
              ('zkteco', 'ZKTeco', 'biometric', true, '{"fields": [{"key": "host", "label": "Dirección del reloj o del servidor del fabricante", "secret": false, "required": true}, {"key": "port", "label": "Puerto", "secret": false, "required": false}, {"key": "comm_key", "label": "Clave de comunicación", "secret": true, "required": false}], "reads": ["marcaciones"], "writes": ["trabajadores habilitados en el reloj (código y nombre)"], "resources": ["workers", "punches"]}'::jsonb),
              ('hikvision', 'Hikvision', 'biometric', true, '{"fields": [{"key": "host", "label": "Dirección del reloj o del servidor del fabricante", "secret": false, "required": true}, {"key": "port", "label": "Puerto", "secret": false, "required": false}, {"key": "comm_key", "label": "Clave de comunicación", "secret": true, "required": false}], "reads": ["marcaciones"], "writes": ["trabajadores habilitados en el reloj (código y nombre)"], "resources": ["workers", "punches"]}'::jsonb),
              ('suprema', 'Suprema', 'biometric', true, '{"fields": [{"key": "host", "label": "Dirección del reloj o del servidor del fabricante", "secret": false, "required": true}, {"key": "port", "label": "Puerto", "secret": false, "required": false}, {"key": "comm_key", "label": "Clave de comunicación", "secret": true, "required": false}], "reads": ["marcaciones"], "writes": ["trabajadores habilitados en el reloj (código y nombre)"], "resources": ["workers", "punches"]}'::jsonb),
              ('anviz', 'Anviz', 'biometric', true, '{"fields": [{"key": "host", "label": "Dirección del reloj o del servidor del fabricante", "secret": false, "required": true}, {"key": "port", "label": "Puerto", "secret": false, "required": false}, {"key": "comm_key", "label": "Clave de comunicación", "secret": true, "required": false}], "reads": ["marcaciones"], "writes": ["trabajadores habilitados en el reloj (código y nombre)"], "resources": ["workers", "punches"]}'::jsonb),
              ('google_calendar', 'Google Calendar', 'calendar', true, '{"fields": [{"key": "tenant_domain", "label": "Dominio de la organización en el proveedor", "secret": false, "required": true}, {"key": "client_id", "label": "Identificador de la aplicación", "secret": false, "required": true}, {"key": "client_secret", "label": "Secreto de la aplicación", "secret": true, "required": true}], "reads": ["disponibilidad"], "writes": ["entrevistas, reuniones 1:1, capacitaciones y bloqueos por ausencia"], "resources": []}'::jsonb),
              ('microsoft_365', 'Microsoft 365 (Outlook)', 'calendar', true, '{"fields": [{"key": "tenant_domain", "label": "Dominio de la organización en el proveedor", "secret": false, "required": true}, {"key": "client_id", "label": "Identificador de la aplicación", "secret": false, "required": true}, {"key": "client_secret", "label": "Secreto de la aplicación", "secret": true, "required": true}], "reads": ["disponibilidad"], "writes": ["entrevistas, reuniones 1:1, capacitaciones y bloqueos por ausencia"], "resources": []}'::jsonb),
              ('evaluaciones_psicometricas', 'Evaluaciones psicométricas', 'ats', true, '{"fields": [{"key": "base_url", "label": "URL de la API", "secret": false, "required": true}, {"key": "api_key", "label": "Clave de API", "secret": true, "required": true}], "reads": ["resultado de la evaluación o verificación"], "writes": ["datos del candidato necesarios para la evaluación"], "resources": ["assessment_results"]}'::jsonb),
              ('verificacion_antecedentes', 'Verificación de antecedentes', 'ats', true, '{"fields": [{"key": "base_url", "label": "URL de la API", "secret": false, "required": true}, {"key": "api_key", "label": "Clave de API", "secret": true, "required": true}], "reads": ["resultado de la evaluación o verificación"], "writes": ["datos del candidato necesarios para la evaluación"], "resources": ["assessment_results"]}'::jsonb),
              ('catalogo_cursos_externo', 'Catálogo de cursos externo', 'lms', true, '{"fields": [{"key": "base_url", "label": "URL de la API", "secret": false, "required": true}, {"key": "api_key", "label": "Clave de API", "secret": true, "required": true}], "reads": ["catálogo de cursos", "avance y finalización"], "writes": ["inscripciones (correo y nombre del colaborador)"], "resources": ["course_catalog", "enrollments", "course_completions"]}'::jsonb)
            ON CONFLICT (code) DO UPDATE SET name = EXCLUDED.name, category = EXCLUDED.category, config_schema = EXCLUDED.config_schema;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('integraciones.fallos_para_pausar', 'integrations', 'Fallos seguidos antes de pausar una integración', 'RN-INT-06 · Número de sincronizaciones fallidas seguidas tras el cual la integración se pausa y se avisa al administrador.', 'integer', '5'::jsonb, ARRAY['organization'], '{"min": 1, "max": 50}'::jsonb)
            ON CONFLICT (code) DO NOTHING;

            INSERT INTO permissions (code, module_code, resource, action, kind, is_sensitive, description) VALUES
              ('integrations.connections.activate', 'integrations', 'connections', 'activate', 'action', false, 'Activar o reanudar conectores'),
              ('integrations.connections.pause', 'integrations', 'connections', 'pause', 'action', false, 'Pausar conectores'),
              ('integrations.sso.view', 'integrations', 'sso', 'view', 'action', false, 'Ver conexiones de inicio de sesión único'),
              ('integrations.sso.create', 'integrations', 'sso', 'create', 'action', false, 'Crear conexiones de inicio de sesión único'),
              ('integrations.sso.update', 'integrations', 'sso', 'update', 'action', false, 'Editar conexiones de inicio de sesión único (dominios obligados, aprovisionamiento y mapeo de grupos)'),
              ('integrations.sso.activate', 'integrations', 'sso', 'activate', 'action', false, 'Activar conexiones de inicio de sesión único'),
              ('integrations.sso.deactivate', 'integrations', 'sso', 'deactivate', 'action', false, 'Desactivar conexiones de inicio de sesión único'),
              ('integrations.sso.sync_directory', 'integrations', 'sso', 'sync_directory', 'action', false, 'Sincronizar el directorio del proveedor de identidad (bajas)'),
              ('integrations.bank.request_transmission', 'integrations', 'bank', 'request_transmission', 'action', false, 'Pedir el envío de un lote de pago por la conexión directa del banco'),
              ('integrations.bank.approve_transmission', 'integrations', 'bank', 'approve_transmission', 'action', false, 'Aprobar el envío de un lote de pago al banco (segunda persona, distinta de quien lo pidió)'),
              ('integrations.assessments.view', 'integrations', 'assessments', 'view', 'action', true, 'Ver evaluaciones externas y verificaciones de antecedentes del candidato con su resultado'),
              ('integrations.assessments.request', 'integrations', 'assessments', 'request', 'action', false, 'Pedir evaluaciones externas y verificaciones de antecedentes de un candidato')
            ON CONFLICT (code) DO NOTHING;
            INSERT INTO system_role_permissions (role_code, permission_code, scope) VALUES
              ('admin_empresa', 'integrations.connections.activate', 'organization'),
              ('admin_empresa', 'integrations.connections.pause', 'organization'),
              ('admin_empresa', 'integrations.sso.view', 'organization'),
              ('admin_empresa', 'integrations.sso.create', 'organization'),
              ('admin_empresa', 'integrations.sso.update', 'organization'),
              ('admin_empresa', 'integrations.sso.activate', 'organization'),
              ('admin_empresa', 'integrations.sso.deactivate', 'organization'),
              ('admin_empresa', 'integrations.sso.sync_directory', 'organization'),
              ('admin_empresa', 'integrations.bank.request_transmission', 'organization'),
              ('admin_empresa', 'integrations.bank.approve_transmission', 'organization'),
              ('admin_empresa', 'integrations.assessments.view', 'organization'),
              ('admin_empresa', 'integrations.assessments.request', 'organization'),
              ('rrhh', 'integrations.assessments.view', 'organization'),
              ('rrhh', 'integrations.assessments.request', 'organization'),
              ('payroll', 'integrations.bank.request_transmission', 'organization'),
              ('payroll', 'integrations.bank.approve_transmission', 'organization'),
              ('recruiter', 'integrations.assessments.view', 'organization'),
              ('recruiter', 'integrations.assessments.request', 'organization'),
              ('auditor', 'integrations.sso.view', 'organization')
            ON CONFLICT DO NOTHING;
            INSERT INTO role_permissions (tenant_id, role_id, permission_code, scope)
            SELECT r.tenant_id, r.id, srp.permission_code, srp.scope
              FROM roles r
              JOIN system_role_permissions srp ON srp.role_code = r.system_role_code
             WHERE srp.permission_code IN ('integrations.connections.activate', 'integrations.connections.pause', 'integrations.sso.view', 'integrations.sso.create', 'integrations.sso.update', 'integrations.sso.activate', 'integrations.sso.deactivate', 'integrations.sso.sync_directory', 'integrations.bank.request_transmission', 'integrations.bank.approve_transmission', 'integrations.assessments.view', 'integrations.assessments.request')
               AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.tenant_id = r.tenant_id AND rp.role_id = r.id AND rp.permission_code = srp.permission_code);
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: las ejecuciones de sincronización y los envíos al banco son evidencia de lo enviado (regla 2).
    }
};
