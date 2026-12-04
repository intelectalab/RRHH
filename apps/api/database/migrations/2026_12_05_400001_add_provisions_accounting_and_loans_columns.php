<?php

use App\Modules\Platform\Application\Help\ProductHelpArticles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PRV-1 a PRV-4 · Provisiones mensuales (acumulado anterior, pagado y ajuste por línea; una corrida por empresa y
 * mes), asiento contable con cuadre, reglas faltantes, referencia del ERP, reenvío y reversa, y formatos de
 * exportación contable definidos sin programar. PRE-1 a PRE-3 · Préstamos con refinanciación y cierre, cuotas con
 * descuento parcial y reprogramación, adelantos con periodo indicado y decisión.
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
            ALTER TABLE loans ADD COLUMN IF NOT EXISTS purpose text;
            ALTER TABLE loans ADD COLUMN IF NOT EXISTS requested_by_user_id uuid;
            ALTER TABLE loans ADD COLUMN IF NOT EXISTS refinanced_from_loan_id uuid;
            ALTER TABLE loans ADD COLUMN IF NOT EXISTS closed_on date;
            ALTER TABLE loans ADD COLUMN IF NOT EXISTS closed_reason text;
            ALTER TABLE loan_installments ADD COLUMN IF NOT EXISTS deducted_amount numeric(14,2);
            ALTER TABLE loan_installments ADD COLUMN IF NOT EXISTS rescheduled_from_installment_id uuid;
            ALTER TABLE loan_installments ADD COLUMN IF NOT EXISTS notes text;
            ALTER TABLE salary_advances ADD COLUMN IF NOT EXISTS period_code text;
            ALTER TABLE salary_advances ADD COLUMN IF NOT EXISTS requested_by_user_id uuid;
            ALTER TABLE salary_advances ADD COLUMN IF NOT EXISTS decided_by_user_id uuid;
            ALTER TABLE salary_advances ADD COLUMN IF NOT EXISTS decided_at timestamptz;
            ALTER TABLE salary_advances ADD COLUMN IF NOT EXISTS decision_reason text;
            ALTER TABLE salary_advances ADD COLUMN IF NOT EXISTS payment_reference text;
            ALTER TABLE provision_runs ADD COLUMN IF NOT EXISTS currency char(3);
            ALTER TABLE provision_runs ADD COLUMN IF NOT EXISTS totals jsonb;
            ALTER TABLE provision_runs ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            ALTER TABLE provision_lines ADD COLUMN IF NOT EXISTS previous_accumulated numeric(14,2);
            ALTER TABLE provision_lines ADD COLUMN IF NOT EXISTS paid_amount numeric(14,2);
            ALTER TABLE provision_lines ADD COLUMN IF NOT EXISTS adjustment_amount numeric(14,2);
            ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS balanced boolean NOT NULL DEFAULT false;
            ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS missing_rules jsonb;
            ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS external_reference text;
            ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS resend_required boolean NOT NULL DEFAULT false;
            ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS exported_at timestamptz;
            ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS posted_at timestamptz;
            ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS reverses_entry_id uuid;
            ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS created_by_user_id uuid;
            ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS void_reason text;
            ALTER TABLE journal_entries DROP CONSTRAINT IF EXISTS journal_entries_status_check;
            ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_status_check CHECK (status IN ('draft','approved','exported','posted','voided'));

            CREATE TABLE IF NOT EXISTS accounting_export_templates (
              id uuid PRIMARY KEY DEFAULT uuid_v7(),
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              legal_entity_id uuid,
              name text NOT NULL,
              format text NOT NULL DEFAULT 'csv' CHECK (format IN ('csv','txt')),
              delimiter text NOT NULL,
              decimal_separator text NOT NULL,
              date_format text NOT NULL,
              include_header boolean NOT NULL DEFAULT true,
              layout text NOT NULL DEFAULT 'summary' CHECK (layout IN ('detail','summary')),
              columns jsonb NOT NULL,
              is_default boolean NOT NULL DEFAULT false,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              deleted_at timestamptz,
              lock_version integer NOT NULL DEFAULT 1,
              CONSTRAINT uq_accounting_export_templates_tenant_id UNIQUE (tenant_id, id),
              CONSTRAINT fk_accounting_export_templates_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id)
            );
            COMMENT ON TABLE accounting_export_templates IS 'Formato de exportación contable definido sin programar (PRV-3): columnas, separador, decimales, fechas y nivel de detalle.';
            CREATE INDEX IF NOT EXISTS ix_accounting_export_templates_legal_entity_id ON accounting_export_templates (tenant_id, legal_entity_id);
            ALTER TABLE accounting_export_templates ENABLE ROW LEVEL SECURITY;
            ALTER TABLE accounting_export_templates FORCE ROW LEVEL SECURITY;

            ALTER TABLE accounting_exports ADD COLUMN IF NOT EXISTS accounting_export_template_id uuid;
            ALTER TABLE accounting_exports ADD COLUMN IF NOT EXISTS channel text NOT NULL DEFAULT 'file';
            ALTER TABLE accounting_exports ADD COLUMN IF NOT EXISTS idempotency_key text;
            ALTER TABLE accounting_exports ADD COLUMN IF NOT EXISTS entry_snapshot_hash text;

            CREATE INDEX IF NOT EXISTS ix_loans_requested_by_user_id ON loans (tenant_id, requested_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_loans_refinanced_from_loan_id ON loans (tenant_id, refinanced_from_loan_id);
            CREATE INDEX IF NOT EXISTS ix_loan_installments_rescheduled_from_installment_id ON loan_installments (tenant_id, rescheduled_from_installment_id);
            CREATE INDEX IF NOT EXISTS ix_salary_advances_requested_by_user_id ON salary_advances (tenant_id, requested_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_salary_advances_decided_by_user_id ON salary_advances (tenant_id, decided_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_provision_runs_created_by_user_id ON provision_runs (tenant_id, created_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_journal_entries_reverses_entry_id ON journal_entries (tenant_id, reverses_entry_id);
            CREATE INDEX IF NOT EXISTS ix_journal_entries_created_by_user_id ON journal_entries (tenant_id, created_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_accounting_exports_accounting_export_template_id ON accounting_exports (tenant_id, accounting_export_template_id);

            DO $$ BEGIN
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_loans_requested_by_user_id') THEN
                ALTER TABLE loans ADD CONSTRAINT fk_loans_requested_by_user_id FOREIGN KEY (tenant_id, requested_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_loans_refinanced_from_loan_id') THEN
                ALTER TABLE loans ADD CONSTRAINT fk_loans_refinanced_from_loan_id FOREIGN KEY (tenant_id, refinanced_from_loan_id) REFERENCES loans (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_loan_installments_rescheduled_from_installment_id') THEN
                ALTER TABLE loan_installments ADD CONSTRAINT fk_loan_installments_rescheduled_from_installment_id FOREIGN KEY (tenant_id, rescheduled_from_installment_id) REFERENCES loan_installments (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_salary_advances_requested_by_user_id') THEN
                ALTER TABLE salary_advances ADD CONSTRAINT fk_salary_advances_requested_by_user_id FOREIGN KEY (tenant_id, requested_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_salary_advances_decided_by_user_id') THEN
                ALTER TABLE salary_advances ADD CONSTRAINT fk_salary_advances_decided_by_user_id FOREIGN KEY (tenant_id, decided_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'uq_provision_runs_legal_entity_id_period_code') THEN
                ALTER TABLE provision_runs ADD CONSTRAINT uq_provision_runs_legal_entity_id_period_code UNIQUE (tenant_id, legal_entity_id, period_code);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_provision_runs_created_by_user_id') THEN
                ALTER TABLE provision_runs ADD CONSTRAINT fk_provision_runs_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_journal_entries_reverses_entry_id') THEN
                ALTER TABLE journal_entries ADD CONSTRAINT fk_journal_entries_reverses_entry_id FOREIGN KEY (tenant_id, reverses_entry_id) REFERENCES journal_entries (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_journal_entries_created_by_user_id') THEN
                ALTER TABLE journal_entries ADD CONSTRAINT fk_journal_entries_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'accounting_exports_channel_check') THEN
                ALTER TABLE accounting_exports ADD CONSTRAINT accounting_exports_channel_check CHECK (channel IN ('file','api'));
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_accounting_exports_accounting_export_template_id') THEN
                ALTER TABLE accounting_exports ADD CONSTRAINT fk_accounting_exports_accounting_export_template_id FOREIGN KEY (tenant_id, accounting_export_template_id) REFERENCES accounting_export_templates (tenant_id, id);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_policies WHERE tablename = 'accounting_export_templates' AND policyname = 'tenant_isolation') THEN
                CREATE POLICY tenant_isolation ON accounting_export_templates USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid) WITH CHECK (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid);
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trg_accounting_export_templates_touch') THEN
                CREATE TRIGGER trg_accounting_export_templates_touch BEFORE UPDATE ON accounting_export_templates FOR EACH ROW EXECUTE FUNCTION set_updated_at_and_lock();
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_app') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON accounting_export_templates TO gestia_app;
              END IF;
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gestia_platform') THEN
                GRANT SELECT, INSERT, UPDATE, DELETE ON accounting_export_templates TO gestia_platform;
              END IF;
            END $$;
            SQL);

        if (Schema::hasTable('help_articles') && Schema::hasTable('help_article_versions')) {
            app(ProductHelpArticles::class)->syncBundled();
        }
    }

    public function down(): void
    {
        // Migración aditiva sobre datos laborales: no se revierte.
    }
};
