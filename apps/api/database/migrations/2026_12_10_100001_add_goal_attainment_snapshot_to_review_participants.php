<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * OKR-5 · Objetivos en la evaluación de desempeño: el cumplimiento de los objetivos del periodo de cada evaluado se
 * lee del módulo de objetivos mientras la campaña está abierta y queda congelado al cerrarla.
 *  - performance_cycle_participants.goals_snapshot / goals_frozen_at.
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
            ALTER TABLE performance_cycle_participants ADD COLUMN IF NOT EXISTS goals_snapshot jsonb;
            ALTER TABLE performance_cycle_participants ADD COLUMN IF NOT EXISTS goals_frozen_at timestamptz;
            SQL);
    }

    public function down(): void
    {
        // Sin reversa: el cumplimiento congelado es parte del resultado de la campaña (regla 2).
    }
};
