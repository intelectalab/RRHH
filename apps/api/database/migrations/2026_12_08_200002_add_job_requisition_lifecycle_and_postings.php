<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATS-1 a ATS-3 · Vacantes ligadas a posiciones (ME-05) con equipo de selección y trazas de aprobación; publicación en
 * canales (portal propio, interno y bolsas externas por adaptador) con fechas de apertura y cierre, y dirección propia
 * de cada oferta en el portal público de empleos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE job_requisitions
              ADD COLUMN IF NOT EXISTS selection_team jsonb,
              ADD COLUMN IF NOT EXISTS submitted_at timestamptz,
              ADD COLUMN IF NOT EXISTS approved_at timestamptz,
              ADD COLUMN IF NOT EXISTS approved_by_user_id uuid,
              ADD COLUMN IF NOT EXISTS return_reason text,
              ADD COLUMN IF NOT EXISTS cancellation_reason text,
              ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            DO $$ BEGIN
              ALTER TABLE job_requisitions ADD CONSTRAINT fk_job_requisitions_approved_by_user_id FOREIGN KEY (tenant_id, approved_by_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE job_requisitions ADD CONSTRAINT fk_job_requisitions_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            CREATE INDEX IF NOT EXISTS ix_job_requisitions_approved_by_user_id ON job_requisitions (tenant_id, approved_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_job_requisitions_created_by_user_id ON job_requisitions (tenant_id, created_by_user_id);
            ALTER TABLE job_postings
              ADD COLUMN IF NOT EXISTS job_board_code text,
              ADD COLUMN IF NOT EXISTS opens_at timestamptz;
            CREATE INDEX IF NOT EXISTS ix_job_postings_slug ON job_postings (tenant_id, slug);
SQL);
    }

    public function down(): void {}
};
