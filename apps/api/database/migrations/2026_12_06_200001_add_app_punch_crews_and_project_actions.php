<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ASI-3 · ASI-5 · TSH-1 · Marcación desde la app y cuadrillas: radio positivo en las geocercas, cuadrillas de campo y
 * sus integrantes con vigencia, parámetros de geocerca, selfie y detección de vida (ADR 0036), y los permisos de
 * cuadrillas, de restaurar geocercas y de activar y pausar proyectos.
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
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_attendance_geofences_1') THEN
                ALTER TABLE attendance_geofences ADD CONSTRAINT ck_attendance_geofences_1 CHECK (radius_m > 0);
              END IF;
            END $$;
            COMMENT ON TABLE attendance_geofences IS 'Geocercas válidas para marcar desde la app (ASI-3): las de la sede del colaborador; sin sede son puntos de trabajo que se asignan a una cuadrilla.';
            CREATE TABLE IF NOT EXISTS attendance_crews (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              name text NOT NULL,
              supervisor_employment_id uuid NOT NULL,
              site_id uuid,
              geofence_id uuid,
              status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_attendance_crews_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_attendance_crews_supervisor_employment_id FOREIGN KEY (tenant_id, supervisor_employment_id) REFERENCES employments (tenant_id, id),
              CONSTRAINT fk_attendance_crews_site_id FOREIGN KEY (tenant_id, site_id) REFERENCES sites (tenant_id, id),
              CONSTRAINT fk_attendance_crews_geofence_id FOREIGN KEY (tenant_id, geofence_id) REFERENCES attendance_geofences (tenant_id, id)
            );
            COMMENT ON TABLE attendance_crews IS 'Cuadrillas de campo (ASI-5): un supervisor marca la entrada y salida de sus integrantes; el punto de trabajo es la geocerca de la cuadrilla.';
            CREATE INDEX IF NOT EXISTS ix_attendance_crews_site_id ON attendance_crews (tenant_id, site_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_crews_geofence_id ON attendance_crews (tenant_id, geofence_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_crews_supervisor_employment_id ON attendance_crews (tenant_id, supervisor_employment_id);
            ALTER TABLE attendance_crews ENABLE ROW LEVEL SECURITY;
            ALTER TABLE attendance_crews FORCE ROW LEVEL SECURITY;
            CREATE TABLE IF NOT EXISTS attendance_crew_members (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              attendance_crew_id uuid NOT NULL,
              employment_id uuid NOT NULL,
              valid_from date NOT NULL,
              valid_to date,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_attendance_crew_members_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT ck_attendance_crew_members_vigencia CHECK (valid_to IS NULL OR valid_to >= valid_from),
              CONSTRAINT ex_attendance_crew_members_vigencia EXCLUDE USING gist (tenant_id WITH =, employment_id WITH =, daterange(valid_from, valid_to, '[]') WITH &&) DEFERRABLE INITIALLY IMMEDIATE,
              CONSTRAINT fk_attendance_crew_members_attendance_crew_id FOREIGN KEY (tenant_id, attendance_crew_id) REFERENCES attendance_crews (tenant_id, id),
              CONSTRAINT fk_attendance_crew_members_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id)
            );
            COMMENT ON TABLE attendance_crew_members IS 'Integrantes de una cuadrilla con vigencia (ASI-5): una persona está en una sola cuadrilla a la vez; cambiar es cerrar la fila e insertar otra.';
            CREATE INDEX IF NOT EXISTS ix_attendance_crew_members_attendance_crew_id ON attendance_crew_members (tenant_id, attendance_crew_id);
            ALTER TABLE attendance_crew_members ENABLE ROW LEVEL SECURITY;
            ALTER TABLE attendance_crew_members FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'attendance_crews' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON attendance_crews USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_attendance_crews_touch') THEN
                CREATE TRIGGER trg_attendance_crews_touch BEFORE UPDATE ON attendance_crews FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_crews TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_crews TO gestia_platform;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'attendance_crew_members' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON attendance_crew_members USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_attendance_crew_members_touch') THEN
                CREATE TRIGGER trg_attendance_crew_members_touch BEFORE UPDATE ON attendance_crew_members FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_crew_members TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_crew_members TO gestia_platform;
              END IF;
            END $$;
            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('asistencia.geocerca_fuera', 'attendance', 'Marca fuera de la geocerca', 'ASI-3 · RN-ASI-07: una marca de la app fuera de la geocerca se acepta observada (y avisa al jefe) o se rechaza.', 'select', '"observe"'::jsonb, ARRAY['organization','legal_entity','site'], '["observe", "reject"]'::jsonb),
              ('asistencia.verificacion_facial', 'attendance', 'Detección de vida en la selfie', 'ASI-3 · ADR 0036 (D-16): comprueba con el proveedor que la selfie es de una persona presente. Solo actúa con evaluación de impacto biométrica aprobada y consentimiento vigente del colaborador; sin consentimiento la selfie queda solo como evidencia.', 'boolean', 'false'::jsonb, ARRAY['organization'], NULL),
              ('asistencia.umbral_deteccion_vida', 'attendance', 'Umbral de detección de vida', 'ASI-3 · Puntaje mínimo (0 a 1) del proveedor de detección de vida; por debajo, la marca queda observada.', 'decimal', '0.8'::jsonb, ARRAY['organization'], NULL),
              ('asistencia.selfie_retencion_dias', 'attendance', 'Conservación de la selfie de marcación (días)', 'ASI-3 · Días que se conserva la foto de evidencia de una marca; luego se elimina por la política de retención. Por validar con el especialista en datos personales.', 'integer', '90'::jsonb, ARRAY['organization'], NULL)
            ON CONFLICT (code) DO NOTHING;
            INSERT INTO permissions (code, module_code, resource, action, kind, is_sensitive, description) VALUES
              ('time.geofences.restore', 'attendance', 'geofences', 'restore', 'action', false, 'Restaurar geocercas archivadas'),
              ('time.crews.view', 'attendance', 'crews', 'view', 'action', false, 'Ver cuadrillas de campo y sus integrantes'),
              ('time.crews.create', 'attendance', 'crews', 'create', 'action', false, 'Crear cuadrillas de campo'),
              ('time.crews.update', 'attendance', 'crews', 'update', 'action', false, 'Editar cuadrillas y asignar sus integrantes'),
              ('time.crews.archive', 'attendance', 'crews', 'archive', 'action', false, 'Archivar cuadrillas'),
              ('time.crews.restore', 'attendance', 'crews', 'restore', 'action', false, 'Restaurar cuadrillas archivadas'),
              ('time.projects.activate', 'timesheets', 'projects', 'activate', 'action', false, 'Activar proyectos (planificados o en pausa)'),
              ('time.projects.hold', 'timesheets', 'projects', 'hold', 'action', false, 'Pausar proyectos activos')
            ON CONFLICT (code) DO NOTHING;
            INSERT INTO system_role_permissions (role_code, permission_code, scope) VALUES
              ('admin_empresa', 'time.geofences.restore', 'organization'),
              ('admin_empresa', 'time.crews.view', 'organization'),
              ('admin_empresa', 'time.crews.create', 'organization'),
              ('admin_empresa', 'time.crews.update', 'organization'),
              ('admin_empresa', 'time.crews.archive', 'organization'),
              ('admin_empresa', 'time.crews.restore', 'organization'),
              ('admin_empresa', 'time.projects.activate', 'organization'),
              ('admin_empresa', 'time.projects.hold', 'organization'),
              ('rrhh', 'time.geofences.restore', 'organization'),
              ('rrhh', 'time.crews.view', 'organization'),
              ('rrhh', 'time.crews.create', 'organization'),
              ('rrhh', 'time.crews.update', 'organization'),
              ('rrhh', 'time.crews.archive', 'organization'),
              ('rrhh', 'time.crews.restore', 'organization'),
              ('rrhh', 'time.projects.activate', 'organization'),
              ('rrhh', 'time.projects.hold', 'organization'),
              ('manager', 'time.projects.activate', 'team'),
              ('manager', 'time.projects.hold', 'team'),
              ('auditor', 'time.crews.view', 'organization')
            ON CONFLICT DO NOTHING;
            INSERT INTO role_permissions (tenant_id, role_id, permission_code, scope)
            SELECT r.tenant_id, r.id, srp.permission_code, srp.scope
              FROM roles r
              JOIN system_role_permissions srp ON srp.role_code = r.system_role_code
             WHERE (srp.permission_code LIKE 'time.crews.%' OR srp.permission_code IN ('time.geofences.restore', 'time.projects.activate', 'time.projects.hold'))
               AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.tenant_id = r.tenant_id AND rp.role_id = r.id AND rp.permission_code = srp.permission_code);
SQL);
    }

    public function down(): void
    {
        // Cuadrillas y su configuración: no se borran en la reversión.
    }
};
