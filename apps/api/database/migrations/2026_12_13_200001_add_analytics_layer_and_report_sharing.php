<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ANA-1 a ANA-6 · Analítica; RPT-1 a RPT-5 · Reportes:
 *  - capa analítica (analytics_headcount_facts, analytics_event_facts), registro de cargas (analytics_load_runs)
 *    y vistas de filtros guardadas (analytics_saved_views);
 *  - metric_definitions: categoría, fuente y orden; catálogo de indicadores (fórmula única, RN-ANA-04);
 *  - bandera analytics_diversity por país (RN-ANA-06) y parámetros analitica.meses_historia y reportes.limite_filas;
 *  - report_shares (compartir con personas o roles, solo ejecución), report_favorites, programación con
 *    periodicidad, canal y dueño, ejecuciones de reportes predefinidos y con el usuario con cuyos permisos corrió.
 *
 * kit/database/schema.sql trae todo para instalaciones nuevas; aquí se agrega en bases existentes (idempotente).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
ALTER TABLE metric_definitions ADD COLUMN IF NOT EXISTS category text;
ALTER TABLE metric_definitions ADD COLUMN IF NOT EXISTS source_description text;
ALTER TABLE metric_definitions ADD COLUMN IF NOT EXISTS sort_order smallint NOT NULL DEFAULT 0;
ALTER TABLE report_schedules ADD COLUMN IF NOT EXISTS owner_user_id uuid;
ALTER TABLE report_schedules ADD COLUMN IF NOT EXISTS frequency text NOT NULL DEFAULT 'weekly' CHECK (frequency IN ('daily','weekly','monthly'));
ALTER TABLE report_schedules ADD COLUMN IF NOT EXISTS run_time text NOT NULL DEFAULT '07:00';
ALTER TABLE report_schedules ADD COLUMN IF NOT EXISTS weekday smallint;
ALTER TABLE report_schedules ADD COLUMN IF NOT EXISTS day_of_month smallint;
ALTER TABLE report_schedules ADD COLUMN IF NOT EXISTS channel text NOT NULL DEFAULT 'email' CHECK (channel IN ('email','notification'));
ALTER TABLE report_schedules ADD COLUMN IF NOT EXISTS parameters jsonb;
CREATE INDEX IF NOT EXISTS ix_report_schedules_owner_user_id ON report_schedules (tenant_id, owner_user_id);
ALTER TABLE report_runs ALTER COLUMN report_definition_id DROP NOT NULL;
ALTER TABLE report_runs ADD COLUMN IF NOT EXISTS executed_as_user_id uuid;
ALTER TABLE report_runs ADD COLUMN IF NOT EXISTS predefined_code text;
ALTER TABLE report_runs ADD COLUMN IF NOT EXISTS deliveries jsonb;
ALTER TABLE report_runs ADD COLUMN IF NOT EXISTS result jsonb;
ALTER TABLE report_runs DROP CONSTRAINT IF EXISTS report_runs_status_check;
ALTER TABLE report_runs ADD CONSTRAINT report_runs_status_check CHECK (status IN ('queued','running','completed','failed','cancelled'));
CREATE INDEX IF NOT EXISTS ix_report_runs_executed_as_user_id ON report_runs (tenant_id, executed_as_user_id);

CREATE TABLE IF NOT EXISTS analytics_headcount_facts (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  snapshot_date date NOT NULL,
  employment_id uuid NOT NULL,
  person_id uuid NOT NULL,
  legal_entity_id uuid NOT NULL,
  site_id uuid,
  org_unit_id uuid,
  job_profile_id uuid,
  manager_employment_id uuid,
  employment_kind text,
  worker_category text,
  hire_date date NOT NULL,
  sex text,  -- SENSIBLE
  birth_year smallint,  -- SENSIBLE
  base_salary numeric(14,2),  -- SENSIBLE
  currency char(3),
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT uq_analytics_headcount_facts_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT uq_analytics_headcount_facts_snapshot_date_employment_id UNIQUE (tenant_id, snapshot_date, employment_id),
  CONSTRAINT fk_analytics_headcount_facts_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id),
  CONSTRAINT fk_analytics_headcount_facts_person_id FOREIGN KEY (tenant_id, person_id) REFERENCES people (tenant_id, id),
  CONSTRAINT fk_analytics_headcount_facts_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
  CONSTRAINT fk_analytics_headcount_facts_site_id FOREIGN KEY (tenant_id, site_id) REFERENCES sites (tenant_id, id),
  CONSTRAINT fk_analytics_headcount_facts_org_unit_id FOREIGN KEY (tenant_id, org_unit_id) REFERENCES org_units (tenant_id, id),
  CONSTRAINT fk_analytics_headcount_facts_job_profile_id FOREIGN KEY (tenant_id, job_profile_id) REFERENCES job_profiles (tenant_id, id),
  CONSTRAINT fk_analytics_headcount_facts_manager_employment_id FOREIGN KEY (tenant_id, manager_employment_id) REFERENCES employments (tenant_id, id)
);
COMMENT ON TABLE analytics_headcount_facts IS 'ANA-1 · Capa analítica: foto de cada relación laboral vigente a una fecha (fin de mes y hoy) con su estructura de esa fecha (RN-ANA-05). Se reconstruye desde las tablas operativas; nunca es fuente de verdad.';
CREATE INDEX IF NOT EXISTS ix_analytics_headcount_facts_employment_id ON analytics_headcount_facts (tenant_id, employment_id);
CREATE INDEX IF NOT EXISTS ix_analytics_headcount_facts_person_id ON analytics_headcount_facts (tenant_id, person_id);
CREATE INDEX IF NOT EXISTS ix_analytics_headcount_facts_legal_entity_id ON analytics_headcount_facts (tenant_id, legal_entity_id);
CREATE INDEX IF NOT EXISTS ix_analytics_headcount_facts_site_id ON analytics_headcount_facts (tenant_id, site_id);
CREATE INDEX IF NOT EXISTS ix_analytics_headcount_facts_org_unit_id ON analytics_headcount_facts (tenant_id, org_unit_id);
CREATE INDEX IF NOT EXISTS ix_analytics_headcount_facts_job_profile_id ON analytics_headcount_facts (tenant_id, job_profile_id);
CREATE INDEX IF NOT EXISTS ix_analytics_headcount_facts_manager_employment_id ON analytics_headcount_facts (tenant_id, manager_employment_id);
CREATE INDEX IF NOT EXISTS ix_analytics_headcount_facts_snapshot_date_legal_entity_id ON analytics_headcount_facts (tenant_id, snapshot_date, legal_entity_id);
ALTER TABLE analytics_headcount_facts ENABLE ROW LEVEL SECURITY;
ALTER TABLE analytics_headcount_facts FORCE ROW LEVEL SECURITY;

CREATE TABLE IF NOT EXISTS analytics_event_facts (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  fact_date date NOT NULL,
  kind text NOT NULL,
  employment_id uuid,
  legal_entity_id uuid,
  site_id uuid,
  org_unit_id uuid,
  job_profile_id uuid,
  manager_employment_id uuid,
  quantity numeric(18,4) NOT NULL DEFAULT 1,
  currency char(3),
  source_type text,
  source_id uuid,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT uq_analytics_event_facts_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT uq_analytics_event_facts_kind_source_type_source_id_fact_date UNIQUE (tenant_id, kind, source_type, source_id, fact_date),
  CONSTRAINT fk_analytics_event_facts_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id),
  CONSTRAINT fk_analytics_event_facts_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id),
  CONSTRAINT fk_analytics_event_facts_site_id FOREIGN KEY (tenant_id, site_id) REFERENCES sites (tenant_id, id),
  CONSTRAINT fk_analytics_event_facts_org_unit_id FOREIGN KEY (tenant_id, org_unit_id) REFERENCES org_units (tenant_id, id),
  CONSTRAINT fk_analytics_event_facts_job_profile_id FOREIGN KEY (tenant_id, job_profile_id) REFERENCES job_profiles (tenant_id, id),
  CONSTRAINT fk_analytics_event_facts_manager_employment_id FOREIGN KEY (tenant_id, manager_employment_id) REFERENCES employments (tenant_id, id)
);
COMMENT ON TABLE analytics_event_facts IS 'ANA-1 · Capa analítica: hechos con fecha (altas, bajas, traslados, promociones, días de ausencia, tardanzas, horas extra, costo de planilla, capacitaciones, accidentes, vacantes) con la estructura vigente a esa fecha.';
CREATE INDEX IF NOT EXISTS ix_analytics_event_facts_employment_id ON analytics_event_facts (tenant_id, employment_id);
CREATE INDEX IF NOT EXISTS ix_analytics_event_facts_legal_entity_id ON analytics_event_facts (tenant_id, legal_entity_id);
CREATE INDEX IF NOT EXISTS ix_analytics_event_facts_site_id ON analytics_event_facts (tenant_id, site_id);
CREATE INDEX IF NOT EXISTS ix_analytics_event_facts_org_unit_id ON analytics_event_facts (tenant_id, org_unit_id);
CREATE INDEX IF NOT EXISTS ix_analytics_event_facts_job_profile_id ON analytics_event_facts (tenant_id, job_profile_id);
CREATE INDEX IF NOT EXISTS ix_analytics_event_facts_manager_employment_id ON analytics_event_facts (tenant_id, manager_employment_id);
CREATE INDEX IF NOT EXISTS ix_analytics_event_facts_kind_fact_date ON analytics_event_facts (tenant_id, kind, fact_date);
ALTER TABLE analytics_event_facts ENABLE ROW LEVEL SECURITY;
ALTER TABLE analytics_event_facts FORCE ROW LEVEL SECURITY;

CREATE TABLE IF NOT EXISTS analytics_load_runs (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  mode text NOT NULL CHECK (mode IN ('full','incremental')),
  trigger text NOT NULL CHECK (trigger IN ('schedule','event','manual','on_demand')),
  employment_id uuid,
  started_at timestamptz NOT NULL,
  finished_at timestamptz,
  status text NOT NULL DEFAULT 'running' CHECK (status IN ('running','succeeded','failed')),
  rows_written integer NOT NULL DEFAULT 0,
  error text,
  created_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT uq_analytics_load_runs_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT fk_analytics_load_runs_employment_id FOREIGN KEY (tenant_id, employment_id) REFERENCES employments (tenant_id, id)
);
COMMENT ON TABLE analytics_load_runs IS 'ANA-1 · Cada carga de la capa analítica con su hora, alcance y resultado.';
CREATE INDEX IF NOT EXISTS ix_analytics_load_runs_employment_id ON analytics_load_runs (tenant_id, employment_id);
ALTER TABLE analytics_load_runs ENABLE ROW LEVEL SECURITY;
ALTER TABLE analytics_load_runs FORCE ROW LEVEL SECURITY;

CREATE TABLE IF NOT EXISTS analytics_saved_views (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  owner_user_id uuid NOT NULL,
  name text NOT NULL,
  filters jsonb NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  deleted_at timestamptz,
  lock_version integer NOT NULL DEFAULT 1,
  CONSTRAINT uq_analytics_saved_views_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT fk_analytics_saved_views_owner_user_id FOREIGN KEY (tenant_id, owner_user_id) REFERENCES users (tenant_id, id)
);
COMMENT ON TABLE analytics_saved_views IS 'ANA-4 · Combinación de filtros guardada como vista por un usuario.';
CREATE INDEX IF NOT EXISTS ix_analytics_saved_views_owner_user_id ON analytics_saved_views (tenant_id, owner_user_id);
ALTER TABLE analytics_saved_views ENABLE ROW LEVEL SECURITY;
ALTER TABLE analytics_saved_views FORCE ROW LEVEL SECURITY;

CREATE TABLE IF NOT EXISTS report_shares (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  report_definition_id uuid NOT NULL,
  user_id uuid,
  role_id uuid,
  can_edit boolean NOT NULL DEFAULT false,
  shared_by_user_id uuid,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  lock_version integer NOT NULL DEFAULT 1,
  CONSTRAINT uq_report_shares_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT ck_report_shares_1 CHECK ((user_id IS NULL) <> (role_id IS NULL)),
  CONSTRAINT fk_report_shares_report_definition_id FOREIGN KEY (tenant_id, report_definition_id) REFERENCES report_definitions (tenant_id, id),
  CONSTRAINT fk_report_shares_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id),
  CONSTRAINT fk_report_shares_role_id FOREIGN KEY (tenant_id, role_id) REFERENCES roles (tenant_id, id),
  CONSTRAINT fk_report_shares_shared_by_user_id FOREIGN KEY (tenant_id, shared_by_user_id) REFERENCES users (tenant_id, id)
);
COMMENT ON TABLE report_shares IS 'RPT-4 · Reporte compartido con una persona o un rol; puede ser de solo ejecución.';
CREATE INDEX IF NOT EXISTS ix_report_shares_report_definition_id ON report_shares (tenant_id, report_definition_id);
CREATE INDEX IF NOT EXISTS ix_report_shares_user_id ON report_shares (tenant_id, user_id);
CREATE INDEX IF NOT EXISTS ix_report_shares_role_id ON report_shares (tenant_id, role_id);
CREATE INDEX IF NOT EXISTS ix_report_shares_shared_by_user_id ON report_shares (tenant_id, shared_by_user_id);
ALTER TABLE report_shares ENABLE ROW LEVEL SECURITY;
ALTER TABLE report_shares FORCE ROW LEVEL SECURITY;

CREATE TABLE IF NOT EXISTS report_favorites (
  id uuid PRIMARY KEY DEFAULT uuid_v7(),
  tenant_id uuid NOT NULL REFERENCES tenants (id),
  user_id uuid NOT NULL,
  report_key text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT uq_report_favorites_tenant_id UNIQUE (tenant_id, id),
  CONSTRAINT uq_report_favorites_user_id_report_key UNIQUE (tenant_id, user_id, report_key),
  CONSTRAINT fk_report_favorites_user_id FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
);
COMMENT ON TABLE report_favorites IS 'RPT-1 · Reportes marcados como favoritos por cada usuario (predefinidos por código o guardados por id).';
ALTER TABLE report_favorites ENABLE ROW LEVEL SECURITY;
ALTER TABLE report_favorites FORCE ROW LEVEL SECURITY;

DO $$ BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'analytics_headcount_facts' AND policyname = 'tenant_isolation') THEN
    CREATE POLICY tenant_isolation ON analytics_headcount_facts USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_analytics_headcount_facts_touch') THEN
    CREATE TRIGGER trg_analytics_headcount_facts_touch BEFORE UPDATE ON analytics_headcount_facts FOR EACH ROW EXECUTE FUNCTION set_updated_at();
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'analytics_event_facts' AND policyname = 'tenant_isolation') THEN
    CREATE POLICY tenant_isolation ON analytics_event_facts USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_analytics_event_facts_touch') THEN
    CREATE TRIGGER trg_analytics_event_facts_touch BEFORE UPDATE ON analytics_event_facts FOR EACH ROW EXECUTE FUNCTION set_updated_at();
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'analytics_load_runs' AND policyname = 'tenant_isolation') THEN
    CREATE POLICY tenant_isolation ON analytics_load_runs USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'analytics_saved_views' AND policyname = 'tenant_isolation') THEN
    CREATE POLICY tenant_isolation ON analytics_saved_views USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_analytics_saved_views_touch') THEN
    CREATE TRIGGER trg_analytics_saved_views_touch BEFORE UPDATE ON analytics_saved_views FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'report_shares' AND policyname = 'tenant_isolation') THEN
    CREATE POLICY tenant_isolation ON report_shares USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_report_shares_touch') THEN
    CREATE TRIGGER trg_report_shares_touch BEFORE UPDATE ON report_shares FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'report_favorites' AND policyname = 'tenant_isolation') THEN
    CREATE POLICY tenant_isolation ON report_favorites USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_report_favorites_touch') THEN
    CREATE TRIGGER trg_report_favorites_touch BEFORE UPDATE ON report_favorites FOR EACH ROW EXECUTE FUNCTION set_updated_at();
  END IF;
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
    GRANT SELECT, INSERT, UPDATE, DELETE ON analytics_headcount_facts, analytics_event_facts, analytics_load_runs, analytics_saved_views, report_shares, report_favorites TO gestia_app;
  END IF;
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
    GRANT SELECT, INSERT, UPDATE, DELETE ON analytics_headcount_facts, analytics_event_facts, analytics_load_runs, analytics_saved_views, report_shares, report_favorites TO gestia_platform;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_report_schedules_owner_user_id') THEN
    ALTER TABLE report_schedules ADD CONSTRAINT fk_report_schedules_owner_user_id FOREIGN KEY (tenant_id, owner_user_id) REFERENCES users (tenant_id, id);
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_report_runs_executed_as_user_id') THEN
    ALTER TABLE report_runs ADD CONSTRAINT fk_report_runs_executed_as_user_id FOREIGN KEY (tenant_id, executed_as_user_id) REFERENCES users (tenant_id, id);
  END IF;
END $$;
SQL);

        // Catálogos de plataforma (el rol de la aplicación no los escribe).
        DB::unprepared(<<<'SQL'
INSERT INTO metric_definitions (code, name, description, module_code, unit, formula_description, is_sensitive, required_permission_code, category, source_description, sort_order) VALUES
  ('headcount', 'Dotación', 'Relaciones laborales de tipo trabajador vigentes al cierre del periodo (último día del mes o hoy). No cuenta practicantes ni locadores (RN-ANA-08).', 'core', 'count', 'Relaciones laborales de tipo trabajador vigentes al cierre del periodo (último día del mes o hoy). No cuenta practicantes ni locadores (RN-ANA-08).', false, NULL, 'workforce', 'Foto de cierre de la capa analítica (employments y asignación vigente a la fecha).', 1),
  ('average_headcount', 'Dotación promedio', 'Promedio de la dotación al cierre del mes anterior al periodo y al cierre de cada mes del periodo.', 'core', 'count', 'Promedio de la dotación al cierre del mes anterior al periodo y al cierre de cada mes del periodo.', false, NULL, 'workforce', 'Fotos de cierre de mes de la capa analítica.', 2),
  ('hires', 'Altas', 'Relaciones laborales de tipo trabajador con fecha de ingreso dentro del periodo.', 'core', 'count', 'Relaciones laborales de tipo trabajador con fecha de ingreso dentro del periodo.', false, NULL, 'workforce', 'employments.hire_date.', 3),
  ('terminations', 'Bajas', 'Relaciones laborales de tipo trabajador con fecha de cese dentro del periodo.', 'core', 'count', 'Relaciones laborales de tipo trabajador con fecha de cese dentro del periodo.', false, NULL, 'workforce', 'employments.termination_date.', 4),
  ('turnover_rate', 'Rotación', 'Bajas del periodo ÷ dotación promedio del periodo × 100 (RN-ANA-04).', 'core', 'pct', 'Bajas del periodo ÷ dotación promedio del periodo × 100 (RN-ANA-04).', false, NULL, 'workforce', 'Bajas y fotos de cierre de mes de la capa analítica.', 5),
  ('avg_tenure_years', 'Antigüedad promedio', 'Promedio de años desde la fecha de ingreso hasta el cierre del periodo, de la dotación al cierre.', 'core', 'years', 'Promedio de años desde la fecha de ingreso hasta el cierre del periodo, de la dotación al cierre.', false, NULL, 'workforce', 'Foto de cierre de la capa analítica.', 6),
  ('trainees_headcount', 'Practicantes', 'Practicantes y aprendices vigentes al cierre del periodo; se reportan aparte de la dotación (RN-ANA-08).', 'core', 'count', 'Practicantes y aprendices vigentes al cierre del periodo; se reportan aparte de la dotación (RN-ANA-08).', false, NULL, 'workforce', 'Foto de cierre de la capa analítica.', 7),
  ('promotions', 'Promociones', 'Movimientos de personal de tipo promoción aplicados con fecha efectiva dentro del periodo.', 'core', 'count', 'Movimientos de personal de tipo promoción aplicados con fecha efectiva dentro del periodo.', false, NULL, 'mobility', 'personnel_actions (kind promotion, aplicado).', 8),
  ('transfers', 'Traslados', 'Movimientos de personal de tipo traslado aplicados con fecha efectiva dentro del periodo.', 'core', 'count', 'Movimientos de personal de tipo traslado aplicados con fecha efectiva dentro del periodo.', false, NULL, 'mobility', 'personnel_actions (kind transfer, aplicado).', 9),
  ('internal_mobility_rate', 'Movilidad interna', '(Promociones + traslados del periodo) ÷ dotación promedio del periodo × 100.', 'core', 'pct', '(Promociones + traslados del periodo) ÷ dotación promedio del periodo × 100.', false, NULL, 'mobility', 'Movimientos de personal y fotos de cierre de mes.', 10),
  ('absence_days', 'Días de ausencia', 'Suma de días de las ausencias aprobadas o en curso que empiezan dentro del periodo.', 'time_off', 'days', 'Suma de días de las ausencias aprobadas o en curso que empiezan dentro del periodo.', false, NULL, 'time', 'absence_requests.', 11),
  ('absence_days_per_employee', 'Ausentismo por persona', 'Días de ausencia del periodo ÷ dotación promedio del periodo.', 'time_off', 'days', 'Días de ausencia del periodo ÷ dotación promedio del periodo.', false, NULL, 'time', 'absence_requests y fotos de cierre de mes.', 12),
  ('late_days', 'Tardanzas', 'Días del periodo con minutos de tardanza mayores que cero.', 'attendance', 'count', 'Días del periodo con minutos de tardanza mayores que cero.', false, NULL, 'time', 'attendance_days.late_minutes.', 13),
  ('overtime_hours', 'Horas extra', 'Suma de minutos de sobretiempo del periodo ÷ 60.', 'attendance', 'hours', 'Suma de minutos de sobretiempo del periodo ÷ 60.', false, NULL, 'time', 'attendance_days.overtime_minutes.', 14),
  ('labor_cost', 'Costo laboral', 'Ingresos brutos + aportes del empleador de las boletas no anuladas de periodos que terminan dentro del periodo, por moneda.', 'payroll', 'money', 'Ingresos brutos + aportes del empleador de las boletas no anuladas de periodos que terminan dentro del periodo, por moneda.', true, 'analytics.metrics.labor_cost.view', 'cost', 'payslips (gross_amount, employer_contributions).', 15),
  ('salary_distribution', 'Distribución salarial', 'Cuartiles y mediana del sueldo base vigente al cierre, por moneda; solo agregado y con el mínimo de confidencialidad (RN-ANA-03).', 'core', 'distribution', 'Cuartiles y mediana del sueldo base vigente al cierre, por moneda; solo agregado y con el mínimo de confidencialidad (RN-ANA-03).', true, 'analytics.metrics.labor_cost.view', 'cost', 'employment_compensations vigente al cierre (capa analítica).', 16),
  ('training_completions', 'Capacitaciones completadas', 'Inscripciones completadas dentro del periodo.', 'learning', 'count', 'Inscripciones completadas dentro del periodo.', false, NULL, 'talent', 'enrollments.completed_at.', 17),
  ('sst_accidents', 'Accidentes de trabajo', 'Accidentes de trabajo ocurridos dentro del periodo, por empresa y sede.', 'sst', 'count', 'Accidentes de trabajo ocurridos dentro del periodo, por empresa y sede.', false, NULL, 'sst', 'sst_incidents (kind work_accident).', 18),
  ('open_requisitions', 'Vacantes abiertas', 'Vacantes abiertas o en pausa al cierre del periodo.', 'recruiting', 'count', 'Vacantes abiertas o en pausa al cierre del periodo.', false, NULL, 'recruiting', 'job_requisitions (opened_at, closed_at).', 19),
  ('requisitions_filled', 'Vacantes cubiertas', 'Vacantes cubiertas con fecha de cierre dentro del periodo.', 'recruiting', 'count', 'Vacantes cubiertas con fecha de cierre dentro del periodo.', false, NULL, 'recruiting', 'job_requisitions (status filled).', 20),
  ('time_to_fill_days', 'Tiempo de cobertura', 'Promedio de días entre la apertura y el cierre de las vacantes cubiertas dentro del periodo (mismo criterio que ATS-9).', 'recruiting', 'days', 'Promedio de días entre la apertura y el cierre de las vacantes cubiertas dentro del periodo (mismo criterio que ATS-9).', false, NULL, 'recruiting', 'job_requisitions (opened_at, closed_at).', 21),
  ('diversity_sex', 'Diversidad por sexo', 'Distribución de la dotación al cierre por sexo registrado; solo agregado, con el mínimo de confidencialidad y donde la bandera analytics_diversity lo permite (RN-ANA-06).', 'core', 'distribution', 'Distribución de la dotación al cierre por sexo registrado; solo agregado, con el mínimo de confidencialidad y donde la bandera analytics_diversity lo permite (RN-ANA-06).', true, 'analytics.metrics.diversity.view', 'diversity', 'people.sex (capa analítica).', 22),
  ('diversity_age', 'Diversidad por edad', 'Distribución de la dotación al cierre por tramo de edad (menos de 30, 30 a 44, 45 a 59, 60 o más); solo agregado y con el mínimo de confidencialidad (RN-ANA-06).', 'core', 'distribution', 'Distribución de la dotación al cierre por tramo de edad (menos de 30, 30 a 44, 45 a 59, 60 o más); solo agregado y con el mínimo de confidencialidad (RN-ANA-06).', true, 'analytics.metrics.diversity.view', 'diversity', 'people.birth_date (año, capa analítica).', 23)
ON CONFLICT (code) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description, module_code = EXCLUDED.module_code, unit = EXCLUDED.unit,
  formula_description = EXCLUDED.formula_description, is_sensitive = EXCLUDED.is_sensitive, required_permission_code = EXCLUDED.required_permission_code,
  category = EXCLUDED.category, source_description = EXCLUDED.source_description, sort_order = EXCLUDED.sort_order;
INSERT INTO feature_flags (code, name, description, default_enabled, is_beta) VALUES ('analytics_diversity', 'Indicadores de diversidad', 'ANA-6 · Muestra indicadores de diversidad agregados donde la norma del país permite tratar el dato para esa finalidad (RN-ANA-06). Por validar por país.', false, false)
ON CONFLICT (code) DO NOTHING;
INSERT INTO feature_flag_rules (feature_flag_id, target_kind, target_value, enabled) SELECT id, 'country', 'PE', true FROM feature_flags WHERE code = 'analytics_diversity'
ON CONFLICT (feature_flag_id, target_kind, target_value) DO NOTHING;
INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
  ('analitica.meses_historia', 'analytics', 'Meses de historia de la capa analítica', 'ANA-1 · Meses hacia atrás que la carga completa reconstruye con la estructura vigente a cada cierre de mes (RN-ANA-05).', 'integer', '24'::jsonb, ARRAY['organization'], '{"min": 3, "max": 120}'::jsonb),
  ('reportes.limite_filas', 'analytics', 'Límite de filas de un reporte en línea', 'RPT-2 · RN-RPT-07 · Un reporte con más filas se ejecuta en segundo plano y avisa con un enlace cuando termina.', 'integer', '2000'::jsonb, ARRAY['organization'], '{"min": 100, "max": 100000}'::jsonb)
ON CONFLICT (code) DO NOTHING;
UPDATE parameter_definitions SET description = 'ANA-6 · RN-ANA-03 · Mínimo de confidencialidad: un segmento con menos personas no muestra indicadores sensibles (costo, distribución salarial, diversidad); se agrupa en «otros».' WHERE code = 'analitica.tamano_minimo_segmento';
SQL);
    }

    public function down(): void
    {
        // Sin reversa: la capa analítica se reconstruye y los reportes compartidos son datos del cliente.
    }
};
