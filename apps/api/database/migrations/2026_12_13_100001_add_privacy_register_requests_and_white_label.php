<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PRI-1 a PRI-7 · WLB-1 a WLB-4 · Protección de datos personales y marca blanca:
 *  - consent_texts: texto de consentimiento versionado por finalidad (PRI-1); consents guarda el texto aceptado;
 *  - data_subject_requests: canal, verificación de identidad, base del plazo, respuesta y exportación (PRI-2);
 *  - data_processors y privacy_officers: encargados, transferencias y oficial de datos (PRI-3);
 *  - privacy_incidents: título, medidas y constancia de la notificación (PRI-4);
 *  - impact_assessments: versión, responsable y evaluación anterior (PRI-5);
 *  - retention_policies y retention_runs: estado, aprobación y simulación previa (PRI-6);
 *  - tenant_brandings y tenant_domains: ocultar la marca del producto, publicación de la marca y verificación de dominio (WLB);
 *  - funciones SECURITY DEFINER de funcionalidades del plan y de dominios de la organización activa;
 *  - parámetros de la organización de privacidad y marca.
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
            ALTER TABLE tenant_domains ADD COLUMN IF NOT EXISTS verification_token text;
            ALTER TABLE tenant_domains ADD COLUMN IF NOT EXISTS last_checked_at timestamptz;

            CREATE TABLE IF NOT EXISTS consent_texts (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              processing_purpose_id uuid NOT NULL,
              version text NOT NULL,
              body text NOT NULL,
              text_hash text NOT NULL,
              status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','published','retired')),
              published_at timestamptz,
              published_by_user_id uuid,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              CONSTRAINT uq_consent_texts_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT ck_consent_texts_1 CHECK (text_hash ~ '^[0-9a-f]{64}$'),
              CONSTRAINT fk_consent_texts_processing_purpose_id FOREIGN KEY (tenant_id, processing_purpose_id) REFERENCES processing_purposes (tenant_id, id),
              CONSTRAINT fk_consent_texts_published_by_user_id FOREIGN KEY (tenant_id, published_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE consent_texts IS 'PRI-1 · Texto de consentimiento versionado por finalidad; publicado no cambia (una corrección es una versión nueva).';
            CREATE UNIQUE INDEX IF NOT EXISTS uq_consent_texts_processing_purpose_id_version ON consent_texts (tenant_id, processing_purpose_id, version) WHERE deleted_at IS NULL;
            CREATE INDEX IF NOT EXISTS ix_consent_texts_published_by_user_id ON consent_texts (tenant_id, published_by_user_id);
            ALTER TABLE consent_texts ENABLE ROW LEVEL SECURITY;
            ALTER TABLE consent_texts FORCE ROW LEVEL SECURITY;
            
            CREATE TABLE IF NOT EXISTS data_processors (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              legal_entity_id uuid,
              name text NOT NULL,
              kind text NOT NULL CHECK (kind IN ('processor','transfer')),
              country_code text,
              integration_code text,
              data_bank_id uuid,
              data_categories text[],
              guarantees text,
              contract_document_id uuid,
              status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','ended')),
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              CONSTRAINT uq_data_processors_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_data_processors_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
              CONSTRAINT fk_data_processors_data_bank_id FOREIGN KEY (tenant_id, data_bank_id) REFERENCES data_banks (tenant_id, id),
              CONSTRAINT fk_data_processors_contract_document_id FOREIGN KEY (tenant_id, contract_document_id) REFERENCES documents (tenant_id, id)
            );
            COMMENT ON TABLE data_processors IS 'PRI-3 · Encargados de tratamiento y transferencias de datos personales (incluye cada integración con datos personales).';
            CREATE INDEX IF NOT EXISTS ix_data_processors_legal_entity_id ON data_processors (tenant_id, legal_entity_id);
            CREATE INDEX IF NOT EXISTS ix_data_processors_data_bank_id ON data_processors (tenant_id, data_bank_id);
            CREATE INDEX IF NOT EXISTS ix_data_processors_contract_document_id ON data_processors (tenant_id, contract_document_id);
            ALTER TABLE data_processors ENABLE ROW LEVEL SECURITY;
            ALTER TABLE data_processors FORCE ROW LEVEL SECURITY;
            
            CREATE TABLE IF NOT EXISTS privacy_officers (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              legal_entity_id uuid,
              user_id uuid,
              full_name text NOT NULL,
              email text NOT NULL,
              appointed_on date NOT NULL,
              ended_on date,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              CONSTRAINT uq_privacy_officers_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_privacy_officers_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
              CONSTRAINT fk_privacy_officers_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE privacy_officers IS 'PRI-3 · Oficial de datos personales de la organización o de una empresa.';
            CREATE INDEX IF NOT EXISTS ix_privacy_officers_legal_entity_id ON privacy_officers (tenant_id, legal_entity_id);
            CREATE INDEX IF NOT EXISTS ix_privacy_officers_user_id ON privacy_officers (tenant_id, user_id);
            ALTER TABLE privacy_officers ENABLE ROW LEVEL SECURITY;
            ALTER TABLE privacy_officers FORCE ROW LEVEL SECURITY;
            
            ALTER TABLE consents ADD COLUMN IF NOT EXISTS consent_text_id uuid;
            ALTER TABLE consents ADD COLUMN IF NOT EXISTS revoke_reason text;
            ALTER TABLE consents ADD COLUMN IF NOT EXISTS revoked_by_user_id uuid;
            CREATE INDEX IF NOT EXISTS ix_consents_consent_text_id ON consents (tenant_id, consent_text_id);
            CREATE INDEX IF NOT EXISTS ix_consents_revoked_by_user_id ON consents (tenant_id, revoked_by_user_id);

            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS legal_entity_id uuid;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS candidate_id uuid;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS channel text NOT NULL DEFAULT 'portal' CHECK (channel IN ('portal','public_form','email','paper'));
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS requester_document_enc text;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS tracking_code_hash text;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS identity_verified_at timestamptz;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS identity_evidence text;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS due_basis text;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS resolution text;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS rejection_reason text;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS retained_parts text;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS export_file_id uuid;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS due_alerted_at timestamptz;
            ALTER TABLE data_subject_requests ADD COLUMN IF NOT EXISTS closed_at timestamptz;
            CREATE INDEX IF NOT EXISTS ix_data_subject_requests_legal_entity_id ON data_subject_requests (tenant_id, legal_entity_id);
            CREATE INDEX IF NOT EXISTS ix_data_subject_requests_candidate_id ON data_subject_requests (tenant_id, candidate_id);
            CREATE INDEX IF NOT EXISTS ix_data_subject_requests_export_file_id ON data_subject_requests (tenant_id, export_file_id);

            ALTER TABLE privacy_incidents ADD COLUMN IF NOT EXISTS title text NOT NULL DEFAULT '';
            ALTER TABLE privacy_incidents ALTER COLUMN title DROP DEFAULT;
            ALTER TABLE privacy_incidents ADD COLUMN IF NOT EXISTS measures text;
            ALTER TABLE privacy_incidents ADD COLUMN IF NOT EXISTS notification_reference text;
            ALTER TABLE privacy_incidents ADD COLUMN IF NOT EXISTS notification_receipt_file_id uuid;
            ALTER TABLE privacy_incidents ADD COLUMN IF NOT EXISTS due_alerted_at timestamptz;
            ALTER TABLE privacy_incidents ADD COLUMN IF NOT EXISTS closed_at timestamptz;
            CREATE INDEX IF NOT EXISTS ix_privacy_incidents_notification_receipt_file_id ON privacy_incidents (tenant_id, notification_receipt_file_id);

            ALTER TABLE impact_assessments ADD COLUMN IF NOT EXISTS version smallint NOT NULL DEFAULT 1;
            ALTER TABLE impact_assessments ADD COLUMN IF NOT EXISTS previous_assessment_id uuid;
            ALTER TABLE impact_assessments ADD COLUMN IF NOT EXISTS owner_user_id uuid;
            ALTER TABLE impact_assessments ADD COLUMN IF NOT EXISTS submitted_at timestamptz;
            ALTER TABLE impact_assessments ADD COLUMN IF NOT EXISTS rejection_reason text;
            CREATE INDEX IF NOT EXISTS ix_impact_assessments_previous_assessment_id ON impact_assessments (tenant_id, previous_assessment_id);
            CREATE INDEX IF NOT EXISTS ix_impact_assessments_owner_user_id ON impact_assessments (tenant_id, owner_user_id);

            ALTER TABLE retention_policies ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','retired'));
            ALTER TABLE retention_policies ADD COLUMN IF NOT EXISTS requires_approval boolean NOT NULL DEFAULT true;
            ALTER TABLE retention_runs ADD COLUMN IF NOT EXISTS simulation_run_id uuid;
            ALTER TABLE retention_runs ADD COLUMN IF NOT EXISTS approved_by_user_id uuid;
            CREATE INDEX IF NOT EXISTS ix_retention_runs_simulation_run_id ON retention_runs (tenant_id, simulation_run_id);
            CREATE INDEX IF NOT EXISTS ix_retention_runs_approved_by_user_id ON retention_runs (tenant_id, approved_by_user_id);

            ALTER TABLE tenant_brandings ADD COLUMN IF NOT EXISTS hide_product_brand boolean NOT NULL DEFAULT false;
            ALTER TABLE tenant_brandings ADD COLUMN IF NOT EXISTS published_at timestamptz;

            DO $$
            DECLARE t text;
            BEGIN
              FOREACH t IN ARRAY ARRAY['consent_texts','data_processors','privacy_officers'] LOOP
                IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = t AND policyname = 'tenant_isolation') THEN
                  EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (tenant_id = NULLIF(current_setting(''app.tenant_id'', true), '''')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting(''app.tenant_id'', true), '''')::uuid)', t);
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_' || t || '_touch') THEN
                  EXECUTE format('CREATE TRIGGER %I BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION set_updated_at()', 'trg_' || t || '_touch', t);
                END IF;
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                  EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON %I TO gestia_app', t);
                END IF;
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                  EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON %I TO gestia_platform', t);
                END IF;
              END LOOP;
            END $$;

            DO $$
            DECLARE r record;
            BEGIN
              FOR r IN SELECT * FROM (VALUES
                ('consents','fk_consents_consent_text_id','(tenant_id, consent_text_id) REFERENCES consent_texts (tenant_id, id)'),
                ('consents','fk_consents_revoked_by_user_id','(tenant_id, revoked_by_user_id) REFERENCES users (tenant_id, id)'),
                ('data_subject_requests','fk_data_subject_requests_legal_entity_id','(tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id)'),
                ('data_subject_requests','fk_data_subject_requests_candidate_id','(tenant_id, candidate_id) REFERENCES candidates (tenant_id, id)'),
                ('data_subject_requests','fk_data_subject_requests_export_file_id','(tenant_id, export_file_id) REFERENCES stored_files (tenant_id, id)'),
                ('privacy_incidents','fk_privacy_incidents_notification_receipt_file_id','(tenant_id, notification_receipt_file_id) REFERENCES stored_files (tenant_id, id)'),
                ('impact_assessments','fk_impact_assessments_previous_assessment_id','(tenant_id, previous_assessment_id) REFERENCES impact_assessments (tenant_id, id)'),
                ('impact_assessments','fk_impact_assessments_owner_user_id','(tenant_id, owner_user_id) REFERENCES users (tenant_id, id)'),
                ('retention_runs','fk_retention_runs_simulation_run_id','(tenant_id, simulation_run_id) REFERENCES retention_runs (tenant_id, id)'),
                ('retention_runs','fk_retention_runs_approved_by_user_id','(tenant_id, approved_by_user_id) REFERENCES users (tenant_id, id)')
              ) AS v(tbl, con, def) LOOP
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = r.con) THEN
                  EXECUTE format('ALTER TABLE %I ADD CONSTRAINT %I FOREIGN KEY %s', r.tbl, r.con, r.def);
                END IF;
              END LOOP;
            END $$;

            -- WLB-4 · Funcionalidades del plan de la organización activa (plan_features y complementos de tipo funcionalidad
            -- vigentes). La aplicación no ve los planes: solo recibe los códigos habilitados.
            CREATE OR REPLACE FUNCTION current_plan_features() RETURNS TABLE (feature_code text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
              SELECT DISTINCT f.feature_code
                FROM subscriptions s JOIN plan_features f ON f.plan_id = s.plan_id
               WHERE s.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                 AND s.status NOT IN ('cancelled', 'expired') AND f.enabled
              UNION
              SELECT a.code
                FROM subscriptions s JOIN subscription_addons sa ON sa.subscription_id = s.id JOIN addons a ON a.id = sa.addon_id
               WHERE s.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                 AND s.status NOT IN ('cancelled', 'expired') AND a.kind = 'feature' AND a.deleted_at IS NULL
                 AND sa.starts_on <= current_date AND (sa.ends_on IS NULL OR sa.ends_on >= current_date)
            $$;
            REVOKE ALL ON FUNCTION current_plan_features() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION current_plan_features() TO gestia_app;
            
            -- WLB-2 · Dominios de la organización activa. La aplicación no escribe tenant_domains (tabla de plataforma): lo hace
            -- solo por estas funciones, que nunca tocan dominios de otra organización. Un dominio propio nace sin verificar y
            -- solo resuelve la organización cuando se verifica (RN-WLB-03).
            CREATE OR REPLACE FUNCTION current_tenant_domains() RETURNS TABLE (id uuid, domain text, kind text, verified_at timestamptz, is_primary boolean, verification_token text, last_checked_at timestamptz)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
              SELECT d.id, d.domain, d.kind, d.verified_at, d.is_primary, d.verification_token, d.last_checked_at
                FROM tenant_domains d WHERE d.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
               ORDER BY d.is_primary DESC NULLS LAST, d.domain
            $$;
            CREATE OR REPLACE FUNCTION add_current_tenant_domain(p_domain text, p_token text) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
            DECLARE v_tenant uuid := NULLIF(current_setting('app.tenant_id', true), '')::uuid; v_id uuid;
            BEGIN
              IF v_tenant IS NULL THEN RAISE EXCEPTION 'Sin organización activa'; END IF;
              INSERT INTO tenant_domains (tenant_id, domain, kind, is_primary, verification_token)
              VALUES (v_tenant, lower(p_domain), 'custom', false, p_token) RETURNING id INTO v_id;
              RETURN v_id;
            END $$;
            CREATE OR REPLACE FUNCTION check_current_tenant_domain(p_id uuid, p_verified boolean) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
            BEGIN
              UPDATE tenant_domains SET last_checked_at = now(), verified_at = CASE WHEN p_verified THEN COALESCE(verified_at, now()) ELSE verified_at END
               WHERE id = p_id AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND kind = 'custom';
            END $$;
            CREATE OR REPLACE FUNCTION set_current_tenant_primary_domain(p_id uuid) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
            DECLARE v_tenant uuid := NULLIF(current_setting('app.tenant_id', true), '')::uuid;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM tenant_domains WHERE id = p_id AND tenant_id = v_tenant AND (kind = 'subdomain' OR verified_at IS NOT NULL)) THEN
                RAISE EXCEPTION 'Dominio no verificado o de otra organización';
              END IF;
              UPDATE tenant_domains SET is_primary = (id = p_id) WHERE tenant_id = v_tenant;
            END $$;
            CREATE OR REPLACE FUNCTION remove_current_tenant_domain(p_id uuid) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
            BEGIN
              DELETE FROM tenant_domains WHERE id = p_id AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                 AND kind = 'custom' AND is_primary IS NOT TRUE;
            END $$;
            REVOKE ALL ON FUNCTION current_tenant_domains(), add_current_tenant_domain(text, text), check_current_tenant_domain(uuid, boolean),
              set_current_tenant_primary_domain(uuid), remove_current_tenant_domain(uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION current_tenant_domains(), add_current_tenant_domain(text, text), check_current_tenant_domain(uuid, boolean),
              set_current_tenant_primary_domain(uuid), remove_current_tenant_domain(uuid) TO gestia_app;
            
            -- WLB-2 · Dominio principal de la organización dueña de un dominio (para redirigir los anteriores). Solo nombres de dominio.
            CREATE OR REPLACE FUNCTION primary_domain_for(p_domain text) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
              SELECT p.domain FROM tenant_domains d JOIN tenant_domains p ON p.tenant_id = d.tenant_id AND p.is_primary
               WHERE d.domain = lower(p_domain) LIMIT 1
            $$;
            REVOKE ALL ON FUNCTION primary_domain_for(text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION primary_domain_for(text) TO gestia_app;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
            ('privacidad.plazo_interno_dias_habiles', 'compliance', 'Plazo interno de respuesta a solicitudes de derechos (días hábiles)', 'PRI-2 · RN-PRI-03 · Plazo que se usa mientras el plazo legal del tipo de derecho no esté confirmado en el paquete de país. Por validar con el especialista en datos personales.', 'integer', '10'::jsonb, ARRAY['organization'], NULL),
            ('privacidad.aviso_vencimiento_dias', 'compliance', 'Aviso antes del vencimiento de una solicitud de derechos (días)', 'PRI-2 · Días antes de la fecha límite en que se avisa al responsable de la solicitud.', 'integer', '3'::jsonb, ARRAY['organization'], NULL),
            ('privacidad.incidente_aviso_horas', 'compliance', 'Aviso antes del plazo de notificación de un incidente (horas)', 'PRI-4 · Horas antes del vencimiento del plazo de notificación a la autoridad en que se alerta al responsable.', 'integer', '12'::jsonb, ARRAY['organization'], NULL),
            ('privacidad.retencion_excolaboradores_anios', 'compliance', 'Conservación de datos de contacto de ex colaboradores (años)', 'PRI-6 · Años desde el cese tras los que se anonimizan los datos de contacto que no exige la ley (dirección, teléfono, correo personal). No toca planilla, asistencia ni SST, que se conservan por su plazo legal. Por validar con el especialista en datos personales.', 'integer', '5'::jsonb, ARRAY['organization'], NULL),
            ('marca.contraste_minimo', 'white_label', 'Contraste mínimo del color de marca', 'WLB-1 · RN-WLB-02 · Relación de contraste mínima (WCAG 2.1 AA) del color principal frente al texto blanco del armazón y al fondo oscuro. Valor de accesibilidad, no legal.', 'decimal', '4.5'::jsonb, ARRAY['organization'], NULL)
            ON CONFLICT (code) DO NOTHING;

            UPDATE permissions SET description = 'Configurar textos y versiones de consentimiento, y registrar o revocar consentimientos en papel' WHERE code = 'privacy.consents.configure';
            INSERT INTO permissions (code, module_code, resource, action, kind, is_sensitive, description) VALUES
              ('privacy.people.view_access_log', 'compliance', 'people', 'view_access_log', 'action', false, 'Ver el historial de accesos a los datos de una persona'),
              ('privacy.retention_policies.execute', 'compliance', 'retention_policies', 'execute', 'action', false, 'Simular y aprobar corridas de retención'),
              ('privacy.impact_assessments.view', 'compliance', 'impact_assessments', 'view', 'action', false, 'Ver evaluaciones de impacto'),
              ('privacy.impact_assessments.approve', 'compliance', 'impact_assessments', 'approve', 'action', false, 'Aprobar o rechazar evaluaciones de impacto')
            ON CONFLICT (code) DO NOTHING;
            UPDATE system_role_permissions SET scope = 'organization' WHERE role_code IN ('admin_empresa','rrhh') AND permission_code = 'privacy.subject_requests.create';
            UPDATE role_permissions rp SET scope = 'organization' FROM roles r
             WHERE r.id = rp.role_id AND r.system_role_code IN ('admin_empresa','rrhh') AND rp.permission_code = 'privacy.subject_requests.create' AND rp.scope = 'assigned';
            INSERT INTO system_role_permissions (role_code, permission_code, scope) VALUES
              ('admin_empresa', 'privacy.people.view_access_log', 'organization'),
              ('admin_empresa', 'privacy.retention_policies.execute', 'organization'),
              ('admin_empresa', 'privacy.impact_assessments.view', 'organization'),
              ('admin_empresa', 'privacy.impact_assessments.approve', 'organization'),
              ('rrhh', 'privacy.impact_assessments.view', 'organization'),
              ('auditor', 'privacy.people.view_access_log', 'organization'),
              ('auditor', 'privacy.impact_assessments.view', 'organization')
            ON CONFLICT DO NOTHING;
            INSERT INTO role_permissions (tenant_id, role_id, permission_code, scope)
            SELECT r.tenant_id, r.id, srp.permission_code, srp.scope
              FROM roles r
              JOIN system_role_permissions srp ON srp.role_code = r.system_role_code
             WHERE srp.permission_code IN ('privacy.people.view_access_log', 'privacy.retention_policies.execute', 'privacy.impact_assessments.view', 'privacy.impact_assessments.approve')
               AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.tenant_id = r.tenant_id AND rp.role_id = r.id AND rp.permission_code = srp.permission_code);
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: consentimientos, solicitudes de derechos, incidentes y corridas de retención son evidencia legal (regla 2).
    }
};
