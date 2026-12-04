<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ASI-1, ASI-2, ASI-4, ASI-7 · Asistencia: observaciones y duplicados en la marca, redes permitidas para la
 * marcación web, PIN de kiosko (con hash), mapeo de usuarios de reloj, bandeja de marcas sin mapear,
 * conector del dispositivo y parámetros de organización de la marcación.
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
            ALTER TABLE attendance_devices ADD COLUMN IF NOT EXISTS connector text NOT NULL DEFAULT 'api_json' CHECK (connector IN ('generic_csv','zk_attlog','api_json'));
            ALTER TABLE attendance_devices ADD COLUMN IF NOT EXISTS token_rotated_at timestamptz;
            ALTER TABLE attendance_punches ADD COLUMN IF NOT EXISTS observations text[];
            ALTER TABLE attendance_punches ADD COLUMN IF NOT EXISTS is_duplicate boolean NOT NULL DEFAULT false;
            ALTER TABLE attendance_punches ADD COLUMN IF NOT EXISTS source_ref text;
            CREATE TABLE IF NOT EXISTS attendance_allowed_networks (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              legal_entity_id uuid,
              site_id uuid,
              name text NOT NULL,
              cidr text NOT NULL,
              is_active boolean NOT NULL DEFAULT true,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              CONSTRAINT uq_attendance_allowed_networks_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_attendance_allowed_networks_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
              CONSTRAINT fk_attendance_allowed_networks_site_id FOREIGN KEY (tenant_id, site_id) REFERENCES sites (tenant_id, id)
            );
            COMMENT ON TABLE attendance_allowed_networks IS 'Redes desde las que se acepta la marcación web (ASI-2): por empresa o sede; fuera de ellas la marca queda observada.';
            CREATE INDEX IF NOT EXISTS ix_attendance_allowed_networks_legal_entity_id ON attendance_allowed_networks (tenant_id, legal_entity_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_allowed_networks_site_id ON attendance_allowed_networks (tenant_id, site_id);
            ALTER TABLE attendance_allowed_networks ENABLE ROW LEVEL SECURITY;
            ALTER TABLE attendance_allowed_networks FORCE ROW LEVEL SECURITY;
            CREATE TABLE IF NOT EXISTS attendance_pins (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              employment_id uuid NOT NULL,
              pin_hash text NOT NULL,
              failed_attempts smallint NOT NULL DEFAULT 0,
              locked_until timestamptz,
              set_at timestamptz NOT NULL DEFAULT now(),
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_attendance_pins_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_attendance_pins_employment_id UNIQUE (tenant_id, employment_id),
              CONSTRAINT fk_attendance_pins_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id)
            );
            COMMENT ON TABLE attendance_pins IS 'PIN personal para marcar en el kiosko (ASI-4): guardado con hash; se bloquea tras intentos fallidos (parámetros asistencia.pin_intentos_maximos y asistencia.pin_bloqueo_minutos).';
            ALTER TABLE attendance_pins ENABLE ROW LEVEL SECURITY;
            ALTER TABLE attendance_pins FORCE ROW LEVEL SECURITY;
            CREATE TABLE IF NOT EXISTS attendance_device_user_maps (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              attendance_device_id uuid NOT NULL,
              device_user_id text NOT NULL,
              employment_id uuid NOT NULL,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_attendance_device_user_maps_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT uq_attendance_device_user_maps_attendance_device_id_de_da08561c UNIQUE (tenant_id, attendance_device_id, device_user_id),
              CONSTRAINT fk_attendance_device_user_maps_attendance_device_id FOREIGN KEY (tenant_id, attendance_device_id) REFERENCES attendance_devices (tenant_id, id),
              CONSTRAINT fk_attendance_device_user_maps_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id)
            );
            COMMENT ON TABLE attendance_device_user_maps IS 'Mapeo del identificador de un reloj biométrico a la relación laboral (ASI-7).';
            CREATE INDEX IF NOT EXISTS ix_attendance_device_user_maps_employment_id ON attendance_device_user_maps (tenant_id, employment_id);
            ALTER TABLE attendance_device_user_maps ENABLE ROW LEVEL SECURITY;
            ALTER TABLE attendance_device_user_maps FORCE ROW LEVEL SECURITY;
            CREATE TABLE IF NOT EXISTS attendance_unmatched_punches (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              attendance_device_id uuid,
              device_user_id text NOT NULL,
              punched_at timestamptz NOT NULL,
              kind text,
              source text NOT NULL CHECK (source IN ('api','file','import')),
              raw_payload jsonb,
              client_id text,
              status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','resolved','discarded')),
              resolved_employment_id uuid,
              resolved_punch_id uuid,
              resolved_by_user_id uuid,
              resolved_at timestamptz,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_attendance_unmatched_punches_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_attendance_unmatched_punches_attendance_device_id FOREIGN KEY (tenant_id, attendance_device_id) REFERENCES attendance_devices (tenant_id, id),
              CONSTRAINT fk_attendance_unmatched_punches_resolved_employment_id FOREIGN KEY (tenant_id, resolved_employment_id) REFERENCES employments (tenant_id, id),
              CONSTRAINT fk_attendance_unmatched_punches_resolved_by_user_id FOREIGN KEY (tenant_id, resolved_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE attendance_unmatched_punches IS 'Bandeja de marcas de reloj o archivo con identificador sin mapear (ASI-7): se resuelven asignando la relación laboral o se descartan.';
            CREATE INDEX IF NOT EXISTS ix_attendance_unmatched_punches_resolved_employment_id ON attendance_unmatched_punches (tenant_id, resolved_employment_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_unmatched_punches_resolved_punch_id ON attendance_unmatched_punches (tenant_id, resolved_punch_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_unmatched_punches_resolved_by_user_id ON attendance_unmatched_punches (tenant_id, resolved_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_attendance_unmatched_punches_attendance_device_id_status ON attendance_unmatched_punches (tenant_id, attendance_device_id, status);
            ALTER TABLE attendance_unmatched_punches ENABLE ROW LEVEL SECURITY;
            ALTER TABLE attendance_unmatched_punches FORCE ROW LEVEL SECURITY;
            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'attendance_allowed_networks' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON attendance_allowed_networks USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_attendance_allowed_networks_touch') THEN
                CREATE TRIGGER trg_attendance_allowed_networks_touch BEFORE UPDATE ON attendance_allowed_networks FOR EACH ROW EXECUTE FUNCTION set_updated_at();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_allowed_networks TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_allowed_networks TO gestia_platform;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'attendance_pins' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON attendance_pins USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_attendance_pins_touch') THEN
                CREATE TRIGGER trg_attendance_pins_touch BEFORE UPDATE ON attendance_pins FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_pins TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_pins TO gestia_platform;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'attendance_device_user_maps' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON attendance_device_user_maps USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_attendance_device_user_maps_touch') THEN
                CREATE TRIGGER trg_attendance_device_user_maps_touch BEFORE UPDATE ON attendance_device_user_maps FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_device_user_maps TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_device_user_maps TO gestia_platform;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'attendance_unmatched_punches' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON attendance_unmatched_punches USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_attendance_unmatched_punches_touch') THEN
                CREATE TRIGGER trg_attendance_unmatched_punches_touch BEFORE UPDATE ON attendance_unmatched_punches FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_unmatched_punches TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON attendance_unmatched_punches TO gestia_platform;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_attendance_unmatched_punches_resolved_punch_id') THEN
                ALTER TABLE attendance_unmatched_punches ADD CONSTRAINT fk_attendance_unmatched_punches_resolved_punch_id FOREIGN KEY (tenant_id, resolved_punch_id) REFERENCES attendance_punches (tenant_id, id);
              END IF;
            END $$;
            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('asistencia.ventana_duplicado_segundos', 'attendance', 'Ventana de marca duplicada (s)', 'Dos marcas del mismo tipo dentro de esta ventana: la segunda queda como duplicada y no entra al cálculo (RN-ASI-14).', 'integer', '60'::jsonb, ARRAY['organization','legal_entity'], NULL),
              ('asistencia.tolerancia_reloj_minutos', 'attendance', 'Tolerancia del reloj del dispositivo (min)', 'Diferencia máxima entre la hora del dispositivo y la del servidor; si se supera, la marca queda observada.', 'integer', '5'::jsonb, ARRAY['organization','legal_entity'], NULL),
              ('asistencia.qr_vigencia_segundos', 'attendance', 'Vigencia del QR personal (s)', 'Segundos que dura el QR personal para marcar en el kiosko; cada código sirve una sola vez.', 'integer', '30'::jsonb, ARRAY['organization'], NULL),
              ('asistencia.pin_intentos_maximos', 'attendance', 'Intentos de PIN antes del bloqueo', 'PIN incorrectos seguidos antes de bloquear la marcación con PIN en el kiosko.', 'integer', '5'::jsonb, ARRAY['organization'], NULL),
              ('asistencia.pin_bloqueo_minutos', 'attendance', 'Bloqueo del PIN (min)', 'Minutos que el PIN queda bloqueado tras superar los intentos.', 'integer', '15'::jsonb, ARRAY['organization'], NULL)
            ON CONFLICT (code) DO NOTHING;
SQL);
    }

    public function down(): void
    {
        // Marcaciones y su configuración: no se borran en la reversión.
    }
};
