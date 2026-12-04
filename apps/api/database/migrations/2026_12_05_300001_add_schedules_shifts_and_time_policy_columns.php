<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * TUR-1 a TUR-6 · Horarios y turnos:
 *  - work_schedules: estado activo/archivado y franja de entrada del horario flexible.
 *  - shifts: estado, sede a la que pertenece el turno y si genera horas nocturnas.
 *  - shift_patterns: estado (los patrones son plantillas reutilizables).
 *  - shift_assignments: quién y cuándo publicó y cuándo cambió después de publicar (RN-TUR-04, RN-TUR-05).
 *  - shift_swap_requests: quién lo pidió, motivo, aceptación del compañero y decisión.
 *  - time_policies: horario por defecto del nivel (RN-TUR-07), si los límites advierten o bloquean
 *    (RN-TUR-01, RN-TUR-02) y la cobertura mínima por turno (RN-TUR-06).
 *
 * kit/database/schema.sql lo trae para instalaciones nuevas; aquí se agrega en bases existentes (idempotente).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE work_schedules
              ADD COLUMN IF NOT EXISTS flex_window_minutes smallint,
              ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active',
              ADD COLUMN IF NOT EXISTS archived_at timestamptz;
            ALTER TABLE shifts
              ADD COLUMN IF NOT EXISTS site_id uuid,
              ADD COLUMN IF NOT EXISTS generates_night_hours boolean NOT NULL DEFAULT false,
              ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active',
              ADD COLUMN IF NOT EXISTS archived_at timestamptz;
            ALTER TABLE shift_patterns
              ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active';
            ALTER TABLE shift_assignments
              ADD COLUMN IF NOT EXISTS published_at timestamptz,
              ADD COLUMN IF NOT EXISTS published_by_user_id uuid,
              ADD COLUMN IF NOT EXISTS changed_at timestamptz;
            ALTER TABLE shift_swap_requests
              ADD COLUMN IF NOT EXISTS requested_by_user_id uuid,
              ADD COLUMN IF NOT EXISTS reason text,
              ADD COLUMN IF NOT EXISTS accepted_at timestamptz,
              ADD COLUMN IF NOT EXISTS decided_at timestamptz,
              ADD COLUMN IF NOT EXISTS decision_reason text;
            ALTER TABLE time_policies
              ADD COLUMN IF NOT EXISTS work_schedule_id uuid,
              ADD COLUMN IF NOT EXISTS limits_mode text NOT NULL DEFAULT 'warn',
              ADD COLUMN IF NOT EXISTS min_coverage smallint;
            DO $$
            DECLARE r record;
            BEGIN
              FOR r IN SELECT * FROM (VALUES
                ('work_schedules_status_check', 'work_schedules', 'status IN (''active'',''archived'')'),
                ('shifts_status_check', 'shifts', 'status IN (''active'',''archived'')'),
                ('shift_patterns_status_check', 'shift_patterns', 'status IN (''active'',''archived'')'),
                ('time_policies_limits_mode_check', 'time_policies', 'limits_mode IN (''warn'',''block'')')) AS t(name, tbl, expr)
              LOOP
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = r.name) THEN
                  EXECUTE format('ALTER TABLE %I ADD CONSTRAINT %I CHECK (%s)', r.tbl, r.name, r.expr);
                END IF;
              END LOOP;
              FOR r IN SELECT * FROM (VALUES
                ('shifts', 'site_id', 'sites'), ('shift_assignments', 'published_by_user_id', 'users'),
                ('shift_swap_requests', 'requested_by_user_id', 'users'), ('time_policies', 'work_schedule_id', 'work_schedules')) AS t(tbl, col, ref)
              LOOP
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_' || r.tbl || '_' || r.col) THEN
                  EXECUTE format('ALTER TABLE %I ADD CONSTRAINT %I FOREIGN KEY (tenant_id, %I) REFERENCES %I (tenant_id, id)', r.tbl, 'fk_' || r.tbl || '_' || r.col, r.col, r.ref);
                END IF;
                EXECUTE format('CREATE INDEX IF NOT EXISTS %I ON %I (tenant_id, %I)', 'ix_' || r.tbl || '_' || r.col, r.tbl, r.col);
              END LOOP;
            END $$;
        SQL);
    }

    public function down(): void
    {
        // Columnas aditivas: no se quitan para no perder datos.
    }
};
