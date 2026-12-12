<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PAI-3 · Segundo país de prueba (Colombia, esqueleto sin nómina): país, moneda, un régimen por validar, el paquete
 * co-base en borrador y el tipo de documento nacional neutro (national_id) que declara cada paquete.
 * PAI-1 · Contrato del paquete: el paquete Perú pasa a 1.6.0.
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
INSERT INTO currencies (code, name, symbol) VALUES ('COP', 'Peso colombiano', '$') ON CONFLICT DO NOTHING;
INSERT INTO countries (code, name, default_currency, default_locale) VALUES ('CO', 'Colombia', 'COP', 'es') ON CONFLICT DO NOTHING;
INSERT INTO labor_regimes (code, country_code, name, kind) VALUES ('co_general', 'CO', 'Régimen general (por validar)', 'general') ON CONFLICT DO NOTHING;
ALTER TABLE person_documents DROP CONSTRAINT IF EXISTS person_documents_doc_type_check;
ALTER TABLE person_documents ADD CONSTRAINT person_documents_doc_type_check CHECK (doc_type IN ('dni','ce','passport','ptp','cpp','ruc','refugee_card','foreign_affairs_id','foreign_id','national_id','other'));
INSERT INTO country_packs (country_code, code, name, status, current_version) VALUES ('CO', 'co-base', 'Colombia · esqueleto (prueba de arquitectura)', 'draft', '0.1.0') ON CONFLICT DO NOTHING;
SQL);
    }
};
