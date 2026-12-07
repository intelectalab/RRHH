<?php

use App\Modules\Platform\Application\Help\ProductHelpArticles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LOC-1 a LOC-4 · Locadores: datos del prestador (domicilio fiscal, cuenta de pago, cese), contrato de servicios con
 * responsable, indicios de laboralidad y renovación enlazada; constancias de suspensión de retenciones con vigencia
 * (sin solapes por prestador); recibos por honorarios únicos por prestador, serie y número, con conformidad, retención
 * calculada con su traza y pago por los mismos lotes de la planilla; reglas configurables de indicios y estructuras
 * de la PLAME para prestadores (por confirmar).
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
            ALTER TABLE contractors ADD COLUMN IF NOT EXISTS is_tax_resident boolean NOT NULL DEFAULT true;
            ALTER TABLE contractors ADD COLUMN IF NOT EXISTS bank_code text;
            ALTER TABLE contractors ADD COLUMN IF NOT EXISTS bank_account_type text;
            ALTER TABLE contractors ADD COLUMN IF NOT EXISTS bank_account_number_enc text;
            ALTER TABLE contractors ADD COLUMN IF NOT EXISTS bank_interbank_code_enc text;
            ALTER TABLE contractors ADD COLUMN IF NOT EXISTS bank_currency char(3);
            ALTER TABLE contractors ADD COLUMN IF NOT EXISTS ended_on date;
            ALTER TABLE contractors ADD COLUMN IF NOT EXISTS end_reason text;
            ALTER TABLE contractors ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            ALTER TABLE contractor_engagements ADD COLUMN IF NOT EXISTS description text;
            ALTER TABLE contractor_engagements ADD COLUMN IF NOT EXISTS responsible_user_id uuid;
            ALTER TABLE contractor_engagements ADD COLUMN IF NOT EXISTS is_exclusive boolean NOT NULL DEFAULT false;
            ALTER TABLE contractor_engagements ADD COLUMN IF NOT EXISTS has_fixed_schedule boolean NOT NULL DEFAULT false;
            ALTER TABLE contractor_engagements ADD COLUMN IF NOT EXISTS renewal_of_engagement_id uuid;
            ALTER TABLE contractor_engagements ADD COLUMN IF NOT EXISTS end_reason text;
            ALTER TABLE contractor_engagements ADD COLUMN IF NOT EXISTS activated_at timestamptz;
            ALTER TABLE contractor_engagements ADD COLUMN IF NOT EXISTS ended_at timestamptz;
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS contractor_id uuid;
            UPDATE contractor_invoices i SET contractor_id = e.contractor_id FROM contractor_engagements e WHERE e.id = i.contractor_engagement_id AND i.contractor_id IS NULL;
            ALTER TABLE contractor_invoices ALTER COLUMN contractor_id SET NOT NULL;
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS service_from date;
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS service_to date;
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS description text;
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS withholding_rate numeric(7,4);
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS withholding_detail jsonb;
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS approved_at timestamptz;
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS rejection_reason text;
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS void_reason text;
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS payment_reference text;
            ALTER TABLE contractor_invoices ADD COLUMN IF NOT EXISTS registered_by_user_id uuid;
            ALTER TABLE payroll_payment_items ADD COLUMN IF NOT EXISTS contractor_invoice_id uuid;

            CREATE TABLE IF NOT EXISTS contractor_withholding_suspensions (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              contractor_id uuid NOT NULL,
              fiscal_year integer NOT NULL,
              reference text NOT NULL,
              document_id uuid,
              status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','revoked')),
              revoked_reason text,
              revoked_at timestamptz,
              registered_by_user_id uuid,
              valid_from date NOT NULL,
              valid_to date,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_contractor_withholding_suspensions_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT ck_contractor_withholding_suspensions_vigencia CHECK (valid_to IS NULL OR valid_to >= valid_from),
              CONSTRAINT ex_contractor_withholding_suspensions_vigencia EXCLUDE USING gist (tenant_id WITH =, contractor_id WITH =, daterange(valid_from, valid_to, '[]') WITH &&) WHERE (status = 'active') DEFERRABLE INITIALLY IMMEDIATE,
              CONSTRAINT fk_contractor_withholding_suspensions_contractor_id FOREIGN KEY (tenant_id, contractor_id) REFERENCES contractors (tenant_id, id),
              CONSTRAINT fk_contractor_withholding_suspensions_document_id FOREIGN KEY (tenant_id, document_id) REFERENCES documents (tenant_id, id),
              CONSTRAINT fk_contractor_withholding_suspensions_registered_by_user_id FOREIGN KEY (tenant_id, registered_by_user_id) REFERENCES users (tenant_id, id)
            );
            COMMENT ON TABLE contractor_withholding_suspensions IS 'LOC-3 · Constancia de suspensión de retenciones de cuarta categoría del prestador para un ejercicio, con su vigencia (sin solapes por prestador) y el documento del legajo. Revocarla cierra su efecto con motivo; nada se borra.';
            CREATE INDEX IF NOT EXISTS ix_contractor_withholding_suspensions_document_id ON contractor_withholding_suspensions (tenant_id, document_id);
            CREATE INDEX IF NOT EXISTS ix_contractor_withholding_suspensions_registered_by_user_id ON contractor_withholding_suspensions (tenant_id, registered_by_user_id);
            ALTER TABLE contractor_withholding_suspensions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE contractor_withholding_suspensions FORCE ROW LEVEL SECURITY;

            DROP INDEX IF EXISTS ix_contractors_legal_entity_id;
            CREATE UNIQUE INDEX IF NOT EXISTS uq_contractors_legal_entity_id_tax_id_hash ON contractors (tenant_id, legal_entity_id, tax_id_hash) WHERE deleted_at IS NULL;
            CREATE INDEX IF NOT EXISTS ix_contractors_created_by_user_id ON contractors (tenant_id, created_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_contractor_engagements_responsible_user_id ON contractor_engagements (tenant_id, responsible_user_id);
            CREATE INDEX IF NOT EXISTS ix_contractor_engagements_renewal_of_engagement_id ON contractor_engagements (tenant_id, renewal_of_engagement_id);
            CREATE INDEX IF NOT EXISTS ix_contractor_invoices_contractor_id ON contractor_invoices (tenant_id, contractor_id);
            CREATE INDEX IF NOT EXISTS ix_contractor_invoices_registered_by_user_id ON contractor_invoices (tenant_id, registered_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_payroll_payment_items_contractor_invoice_id ON payroll_payment_items (tenant_id, contractor_invoice_id);

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'contractors_bank_account_type_check') THEN
                ALTER TABLE contractors ADD CONSTRAINT contractors_bank_account_type_check CHECK (bank_account_type IN ('savings','checking'));
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_contractors_created_by_user_id') THEN
                ALTER TABLE contractors ADD CONSTRAINT fk_contractors_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_contractor_engagements_responsible_user_id') THEN
                ALTER TABLE contractor_engagements ADD CONSTRAINT fk_contractor_engagements_responsible_user_id FOREIGN KEY (tenant_id, responsible_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_contractor_engagements_renewal_of_engagement_id') THEN
                ALTER TABLE contractor_engagements ADD CONSTRAINT fk_contractor_engagements_renewal_of_engagement_id FOREIGN KEY (tenant_id, renewal_of_engagement_id) REFERENCES contractor_engagements (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'uq_contractor_invoices_r1') THEN
                ALTER TABLE contractor_invoices ADD CONSTRAINT uq_contractor_invoices_r1 UNIQUE NULLS NOT DISTINCT (tenant_id, contractor_id, invoice_series, invoice_number);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_contractor_invoices_contractor_id') THEN
                ALTER TABLE contractor_invoices ADD CONSTRAINT fk_contractor_invoices_contractor_id FOREIGN KEY (tenant_id, contractor_id) REFERENCES contractors (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_contractor_invoices_registered_by_user_id') THEN
                ALTER TABLE contractor_invoices ADD CONSTRAINT fk_contractor_invoices_registered_by_user_id FOREIGN KEY (tenant_id, registered_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_payroll_payment_items_contractor_invoice_id') THEN
                ALTER TABLE payroll_payment_items ADD CONSTRAINT fk_payroll_payment_items_contractor_invoice_id FOREIGN KEY (tenant_id, contractor_invoice_id) REFERENCES contractor_invoices (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'contractor_withholding_suspensions' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON contractor_withholding_suspensions USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_contractor_withholding_suspensions_touch') THEN
                CREATE TRIGGER trg_contractor_withholding_suspensions_touch BEFORE UPDATE ON contractor_withholding_suspensions FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON contractor_withholding_suspensions TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON contractor_withholding_suspensions TO gestia_platform;
              END IF;
            END $$;

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
                ('locadores.indicio_continuidad_meses', 'contractors', 'Continuidad que cuenta como indicio de laboralidad (meses)', 'LOC-4 · RN-LOC-05: meses seguidos de servicio con la misma empresa desde los que la continuidad cuenta como indicio. La decisión es humana.', 'integer', '12'::jsonb, ARRAY['organization','legal_entity'], NULL),
                ('locadores.indicio_exclusividad', 'contractors', 'Contar la exclusividad como indicio', 'LOC-4 · RN-LOC-05: el contrato de servicios marcado como exclusivo cuenta como indicio de relación laboral.', 'boolean', 'true'::jsonb, ARRAY['organization','legal_entity'], NULL),
                ('locadores.indicio_horario_fijo', 'contractors', 'Contar el horario fijo como indicio', 'LOC-4 · RN-LOC-05: el contrato de servicios con horario fijo cuenta como indicio de relación laboral.', 'boolean', 'true'::jsonb, ARRAY['organization','legal_entity'], NULL),
                ('locadores.indicio_pagos_mensuales_seguidos', 'contractors', 'Pagos mensuales seguidos que cuentan como indicio', 'LOC-4 · RN-LOC-05: recibos pagados en meses consecutivos por montos similares (remuneración encubierta); 0 = no se evalúa.', 'integer', '6'::jsonb, ARRAY['organization','legal_entity'], NULL),
                ('locadores.indicios_para_alertar', 'contractors', 'Indicios para alertar', 'LOC-4 · RN-LOC-05: cantidad de indicios desde la que el reporte alerta a RRHH con su explicación.', 'integer', '2'::jsonb, ARRAY['organization','legal_entity'], NULL)
            ON CONFLICT (code) DO NOTHING;
            SQL);

        // LOC-4 · Estructuras de la PLAME para prestadores de servicios (sin verificar: el archivo sale como borrador).
        $path = base_path('packages/country-pe/data/estructuras_archivos_pe.json');
        if (is_file($path)) {
            /** @var array{estructuras: list<array<string, mixed>>} $data */
            $data = json_decode((string) file_get_contents($path), true);
            foreach ($data['estructuras'] as $e) {
                $exists = DB::table('statutory_file_layouts')->where('country_code', 'PE')->where('filing_kind', $e['filing_kind'])
                    ->where('structure_code', $e['structure_code'])->where('valid_from', $e['valid_from'])->exists();
                if ($exists) {
                    continue;
                }
                DB::table('statutory_file_layouts')->insert([
                    'country_code' => 'PE', 'filing_kind' => $e['filing_kind'], 'structure_code' => $e['structure_code'], 'name' => $e['name'],
                    'file_name_pattern' => $e['file_name_pattern'], 'file_extension' => $e['file_extension'], 'layout_version' => $e['layout_version'],
                    'field_separator' => $e['field_separator'], 'encoding' => $e['encoding'], 'line_ending' => $e['line_ending'],
                    'has_header' => $e['has_header'], 'trailing_separator' => $e['trailing_separator'],
                    'fields' => json_encode($e['fields'], JSON_UNESCAPED_UNICODE), 'source' => $e['source'], 'verified' => false, 'valid_from' => $e['valid_from'],
                ]);
            }
        }

        if (Schema::hasTable('help_articles') && Schema::hasTable('help_article_versions')) {
            app(ProductHelpArticles::class)->syncBundled();
        }
    }

    public function down(): void
    {
        // Migración aditiva sobre datos de locadores y pagos: no se revierte.
    }
};
