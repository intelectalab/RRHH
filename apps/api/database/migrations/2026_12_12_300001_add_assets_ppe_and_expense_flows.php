<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ACT-1 a ACT-6 · Activos, EPP y uniformes y GAS-1 a GAS-6 · Gastos, viáticos y reembolsos:
 *  - assets: motivo y fecha del último cambio de estado (RN-ACT-05); asset_assignments: quién asigna y recibe, firma
 *    simple del acta de entrega y de devolución (RN-ACT-03) y destino al devolver.
 *  - ppe_deliveries: sede, firma con canal (web, móvil o kiosko) y evidencia; ppe_delivery_items: reposición y aviso.
 *  - expense_policies: manejo del exceso (justificar o reembolsar hasta el tope, RN-GAS-02), plazo de rendición y estado;
 *    travel_requests: zona de destino, días y monto sugerido; expense_advances: decisión, plazo, rendición, saldo y
 *    autorización de descuento (RN-GAS-06); expense_reports: etapas jefe y finanzas, observación, canal de pago, lote y
 *    asiento; expense_items: serie, justificación, tope, exceso, duplicado (RN-GAS-03) y excepción de plazo.
 *  - parámetros gastos.* y activos.*.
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
ALTER TABLE assets ADD COLUMN IF NOT EXISTS status_reason text;
ALTER TABLE assets ADD COLUMN IF NOT EXISTS status_changed_on date;
ALTER TABLE asset_assignments ADD COLUMN IF NOT EXISTS assigned_by_user_id uuid;
ALTER TABLE asset_assignments ADD COLUMN IF NOT EXISTS returned_by_user_id uuid;
ALTER TABLE asset_assignments ADD COLUMN IF NOT EXISTS delivery_signed_at timestamptz;
ALTER TABLE asset_assignments ADD COLUMN IF NOT EXISTS delivery_signature jsonb;
ALTER TABLE asset_assignments ADD COLUMN IF NOT EXISTS return_signed_at timestamptz;
ALTER TABLE asset_assignments ADD COLUMN IF NOT EXISTS return_signature jsonb;
ALTER TABLE asset_assignments ADD COLUMN IF NOT EXISTS return_outcome text CHECK (return_outcome IN ('available','maintenance','retired'));
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_asset_assignments_assigned_by_user_id') THEN ALTER TABLE asset_assignments ADD CONSTRAINT fk_asset_assignments_assigned_by_user_id FOREIGN KEY (tenant_id, assigned_by_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_asset_assignments_returned_by_user_id') THEN ALTER TABLE asset_assignments ADD CONSTRAINT fk_asset_assignments_returned_by_user_id FOREIGN KEY (tenant_id, returned_by_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
ALTER TABLE ppe_deliveries ADD COLUMN IF NOT EXISTS site_id uuid;
ALTER TABLE ppe_deliveries ADD COLUMN IF NOT EXISTS signed_at timestamptz;
ALTER TABLE ppe_deliveries ADD COLUMN IF NOT EXISTS signature_channel text CHECK (signature_channel IN ('web','mobile','kiosk'));
ALTER TABLE ppe_deliveries ADD COLUMN IF NOT EXISTS signature_evidence jsonb;
ALTER TABLE ppe_deliveries ADD COLUMN IF NOT EXISTS notes text;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_ppe_deliveries_site_id') THEN ALTER TABLE ppe_deliveries ADD CONSTRAINT fk_ppe_deliveries_site_id FOREIGN KEY (tenant_id, site_id) REFERENCES sites (tenant_id, id); END IF; END $$;
ALTER TABLE ppe_delivery_items ADD COLUMN IF NOT EXISTS replaced_on date;
ALTER TABLE ppe_delivery_items ADD COLUMN IF NOT EXISTS reminder_sent_on date;
ALTER TABLE expense_policies ADD COLUMN IF NOT EXISTS excess_handling text NOT NULL DEFAULT 'justify' CHECK (excess_handling IN ('justify','cap'));
ALTER TABLE expense_policies ADD COLUMN IF NOT EXISTS settlement_deadline_days integer;
ALTER TABLE expense_policies ADD COLUMN IF NOT EXISTS status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived'));
ALTER TABLE travel_requests ADD COLUMN IF NOT EXISTS destination_zone text;
ALTER TABLE travel_requests ADD COLUMN IF NOT EXISTS days smallint;
ALTER TABLE travel_requests ADD COLUMN IF NOT EXISTS suggested_amount numeric(14,2);
ALTER TABLE travel_requests ADD COLUMN IF NOT EXISTS expense_policy_id uuid;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_travel_requests_expense_policy_id') THEN ALTER TABLE travel_requests ADD CONSTRAINT fk_travel_requests_expense_policy_id FOREIGN KEY (tenant_id, expense_policy_id) REFERENCES expense_policies (tenant_id, id); END IF; END $$;
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS approved_by_user_id uuid;
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS approved_at timestamptz;
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS decision_reason text;
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS due_on date;
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS expense_report_id uuid;
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS balance numeric(14,2);
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS settlement_outcome text CHECK (settlement_outcome IN ('return_to_company','reimburse_employee','none'));
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS deduction_authorized_at timestamptz;
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS overdue_notified_at timestamptz;
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS closed_at timestamptz;
ALTER TABLE expense_advances ADD COLUMN IF NOT EXISTS paid_by_user_id uuid;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_expense_advances_approved_by_user_id') THEN ALTER TABLE expense_advances ADD CONSTRAINT fk_expense_advances_approved_by_user_id FOREIGN KEY (tenant_id, approved_by_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_expense_advances_paid_by_user_id') THEN ALTER TABLE expense_advances ADD CONSTRAINT fk_expense_advances_paid_by_user_id FOREIGN KEY (tenant_id, paid_by_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
ALTER TABLE expense_reports ADD COLUMN IF NOT EXISTS legal_entity_id uuid;
ALTER TABLE expense_reports ADD COLUMN IF NOT EXISTS manager_user_id uuid;
ALTER TABLE expense_reports ADD COLUMN IF NOT EXISTS manager_decided_at timestamptz;
ALTER TABLE expense_reports ADD COLUMN IF NOT EXISTS finance_user_id uuid;
ALTER TABLE expense_reports ADD COLUMN IF NOT EXISTS finance_decided_at timestamptz;
ALTER TABLE expense_reports ADD COLUMN IF NOT EXISTS observation text;
ALTER TABLE expense_reports ADD COLUMN IF NOT EXISTS decision_reason text;
ALTER TABLE expense_reports ADD COLUMN IF NOT EXISTS payment_channel text CHECK (payment_channel IN ('treasury','payroll'));
ALTER TABLE expense_reports ADD COLUMN IF NOT EXISTS journal_entry_id uuid;
ALTER TABLE expense_reports ADD COLUMN IF NOT EXISTS payroll_payment_batch_id uuid;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_expense_reports_legal_entity_id') THEN ALTER TABLE expense_reports ADD CONSTRAINT fk_expense_reports_legal_entity_id FOREIGN KEY (tenant_id, legal_entity_id) REFERENCES legal_entities (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_expense_reports_manager_user_id') THEN ALTER TABLE expense_reports ADD CONSTRAINT fk_expense_reports_manager_user_id FOREIGN KEY (tenant_id, manager_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_expense_reports_finance_user_id') THEN ALTER TABLE expense_reports ADD CONSTRAINT fk_expense_reports_finance_user_id FOREIGN KEY (tenant_id, finance_user_id) REFERENCES users (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_expense_reports_journal_entry_id') THEN ALTER TABLE expense_reports ADD CONSTRAINT fk_expense_reports_journal_entry_id FOREIGN KEY (tenant_id, journal_entry_id) REFERENCES journal_entries (tenant_id, id); END IF; END $$;
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_expense_reports_payroll_payment_batch_id') THEN ALTER TABLE expense_reports ADD CONSTRAINT fk_expense_reports_payroll_payment_batch_id FOREIGN KEY (tenant_id, payroll_payment_batch_id) REFERENCES payroll_payment_batches (tenant_id, id); END IF; END $$;
ALTER TABLE expense_items ADD COLUMN IF NOT EXISTS receipt_series text;
ALTER TABLE expense_items ADD COLUMN IF NOT EXISTS justification text;
ALTER TABLE expense_items ADD COLUMN IF NOT EXISTS policy_limit numeric(14,2);
ALTER TABLE expense_items ADD COLUMN IF NOT EXISTS excess_amount numeric(14,2);
ALTER TABLE expense_items ADD COLUMN IF NOT EXISTS reimbursable_amount numeric(14,2);
ALTER TABLE expense_items ADD COLUMN IF NOT EXISTS possible_duplicate boolean NOT NULL DEFAULT false;
ALTER TABLE expense_items ADD COLUMN IF NOT EXISTS late_exception text;
ALTER TABLE expense_items ADD COLUMN IF NOT EXISTS observation text;
CREATE INDEX IF NOT EXISTS ix_asset_assignments_assigned_by_user_id ON asset_assignments (tenant_id, assigned_by_user_id);
CREATE INDEX IF NOT EXISTS ix_asset_assignments_returned_by_user_id ON asset_assignments (tenant_id, returned_by_user_id);
CREATE INDEX IF NOT EXISTS ix_ppe_deliveries_site_id ON ppe_deliveries (tenant_id, site_id);
CREATE INDEX IF NOT EXISTS ix_travel_requests_expense_policy_id ON travel_requests (tenant_id, expense_policy_id);
CREATE INDEX IF NOT EXISTS ix_expense_advances_approved_by_user_id ON expense_advances (tenant_id, approved_by_user_id);
CREATE INDEX IF NOT EXISTS ix_expense_advances_expense_report_id ON expense_advances (tenant_id, expense_report_id);
CREATE INDEX IF NOT EXISTS ix_expense_advances_paid_by_user_id ON expense_advances (tenant_id, paid_by_user_id);
CREATE INDEX IF NOT EXISTS ix_expense_reports_legal_entity_id ON expense_reports (tenant_id, legal_entity_id);
CREATE INDEX IF NOT EXISTS ix_expense_reports_manager_user_id ON expense_reports (tenant_id, manager_user_id);
CREATE INDEX IF NOT EXISTS ix_expense_reports_finance_user_id ON expense_reports (tenant_id, finance_user_id);
CREATE INDEX IF NOT EXISTS ix_expense_reports_journal_entry_id ON expense_reports (tenant_id, journal_entry_id);
CREATE INDEX IF NOT EXISTS ix_expense_reports_payroll_payment_batch_id ON expense_reports (tenant_id, payroll_payment_batch_id);
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_expense_advances_expense_report_id') THEN ALTER TABLE expense_advances ADD CONSTRAINT fk_expense_advances_expense_report_id FOREIGN KEY (tenant_id, expense_report_id) REFERENCES expense_reports (tenant_id, id); END IF; END $$;

INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
  ('gastos.bloquear_anticipos_vencidos', 'expenses', 'Bloquear anticipos con rendiciones vencidas', 'GAS-4 · RN-GAS-05: con «sí», quien tiene un anticipo vencido sin rendir no puede pedir otro hasta rendirlo. Política de la organización.', 'boolean', 'true'::jsonb, ARRAY['organization','legal_entity'], NULL),
  ('gastos.cuenta_por_pagar_personal', 'expenses', 'Cuenta contable por pagar al personal (gastos)', 'GAS-6: código de la cuenta del haber en el asiento de reembolsos de gastos (el debe es la cuenta de cada categoría). Sin valor, el asiento queda con regla faltante. Plan contable de la organización.', 'text', 'null'::jsonb, ARRAY['organization','legal_entity'], NULL),
  ('gastos.tope_viatico_diario_referencial', 'expenses', 'Tope diario referencial de viáticos (tributario)', 'GAS-4 · Por validar: monto diario que la norma tributaria admite como gasto de viaje sustentado (se compara la sugerencia de la política y se avisa si la supera). Sin valor no se compara. No es un tope de la política interna.', 'decimal', 'null'::jsonb, ARRAY['organization','legal_entity'], '{"min": 0}'::jsonb),
  ('activos.aviso_reposicion_epp_dias', 'assets', 'Aviso de reposición de EPP (días antes)', 'ACT-5 · RN-ACT-06: días antes del fin de la vida útil en que se crea la tarea de reposición del EPP entregado. Política de la organización.', 'integer', '15'::jsonb, ARRAY['organization','legal_entity'], '{"min": 0, "max": 180}'::jsonb)
ON CONFLICT (code) DO NOTHING;
SQL);
    }

    public function down(): void
    {
        // Solo hacia adelante (docs/16 §4).
    }
};
