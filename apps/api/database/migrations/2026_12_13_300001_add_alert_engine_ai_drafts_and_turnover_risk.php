<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ALE-1 a ALE-4 · IAR-3 a IAR-8 · IAR-12 · Motor de alertas explicadas (una alerta activa por causa, posponer con
 * tope, descartar con motivo, asignar y retroalimentar), umbrales del catálogo y pesos del riesgo de rotación como
 * parámetros, borradores de IA con su decisión humana y los permisos de redacción y resúmenes asistidos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE alert_rules
              ADD COLUMN IF NOT EXISTS is_estimate boolean NOT NULL DEFAULT false,
              ADD COLUMN IF NOT EXISTS last_evaluated_at timestamptz,
              ADD COLUMN IF NOT EXISTS evaluator text;

            ALTER TABLE alerts
              ADD COLUMN IF NOT EXISTS cause_hash text,
              ADD COLUMN IF NOT EXISTS is_estimate boolean NOT NULL DEFAULT false,
              ADD COLUMN IF NOT EXISTS assigned_to_user_id uuid,
              ADD COLUMN IF NOT EXISTS snoozed_until timestamptz,
              ADD COLUMN IF NOT EXISTS snooze_count integer NOT NULL DEFAULT 0,
              ADD COLUMN IF NOT EXISTS dismiss_reason text,
              ADD COLUMN IF NOT EXISTS dismissed_by_user_id uuid,
              ADD COLUMN IF NOT EXISTS dismissed_at timestamptz,
              ADD COLUMN IF NOT EXISTS last_evaluated_at timestamptz,
              ADD COLUMN IF NOT EXISTS feedback_useful boolean,
              ADD COLUMN IF NOT EXISTS feedback_comment text,
              ADD COLUMN IF NOT EXISTS feedback_by_user_id uuid;
            DO $$
            DECLARE c text;
            BEGIN
              SELECT conname INTO c FROM pg_constraint WHERE conrelid = 'alerts'::regclass AND contype = 'c' AND pg_get_constraintdef(oid) LIKE '%status%acknowledged%';
              IF c IS NOT NULL THEN EXECUTE format('ALTER TABLE alerts DROP CONSTRAINT %I', c); END IF;
            END $$;
            ALTER TABLE alerts ADD CONSTRAINT ck_alerts_status CHECK (status IN ('open','acknowledged','snoozed','resolved','dismissed','expired'));
            DO $$ BEGIN
              ALTER TABLE alerts ADD CONSTRAINT fk_alerts_assigned_to_user_id FOREIGN KEY (tenant_id, assigned_to_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE alerts ADD CONSTRAINT fk_alerts_dismissed_by_user_id FOREIGN KEY (tenant_id, dismissed_by_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE alerts ADD CONSTRAINT fk_alerts_feedback_by_user_id FOREIGN KEY (tenant_id, feedback_by_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            CREATE INDEX IF NOT EXISTS ix_alerts_assigned_to_user_id ON alerts (tenant_id, assigned_to_user_id);
            CREATE INDEX IF NOT EXISTS ix_alerts_dismissed_by_user_id ON alerts (tenant_id, dismissed_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_alerts_feedback_by_user_id ON alerts (tenant_id, feedback_by_user_id);
            CREATE UNIQUE INDEX IF NOT EXISTS ux_alerts_dedupe_active ON alerts (tenant_id, dedupe_key)
              WHERE dedupe_key IS NOT NULL AND status IN ('open','acknowledged','snoozed');

            ALTER TABLE ai_suggestions
              ADD COLUMN IF NOT EXISTS created_by_user_id uuid,
              ADD COLUMN IF NOT EXISTS previous_suggestion_id uuid,
              ADD COLUMN IF NOT EXISTS final_content jsonb,
              ADD COLUMN IF NOT EXISTS decision_reason text;
            DO $$ BEGIN
              ALTER TABLE ai_suggestions ADD CONSTRAINT fk_ai_suggestions_created_by_user_id FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            DO $$ BEGIN
              ALTER TABLE ai_suggestions ADD CONSTRAINT fk_ai_suggestions_previous_suggestion_id FOREIGN KEY (tenant_id, previous_suggestion_id) REFERENCES ai_suggestions (tenant_id, id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            CREATE INDEX IF NOT EXISTS ix_ai_suggestions_created_by_user_id ON ai_suggestions (tenant_id, created_by_user_id);
            CREATE INDEX IF NOT EXISTS ix_ai_suggestions_previous_suggestion_id ON ai_suggestions (tenant_id, previous_suggestion_id);

            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
              ('alertas.max_posposiciones', 'analytics', 'Máximo de posposiciones de una alerta', 'ALE-3 · RN-ALE-04: cuántas veces se puede posponer una misma alerta; después solo se resuelve o se descarta con motivo.', 'integer', '3'::jsonb, ARRAY['organization'], '{"min": 0, "max": 20}'::jsonb),
              ('alertas.firma_pendiente_dias', 'analytics', 'Documentos por firmar: días de espera', 'ALE-2 · Días desde el envío a firma a partir de los cuales un documento pendiente genera alerta.', 'integer', '5'::jsonb, ARRAY['organization','legal_entity'], '{"min": 1, "max": 90}'::jsonb),
              ('alertas.rotacion_aumento_pct', 'analytics', 'Aumento de rotación de un área (%)', 'ALE-2 · Aumento de las salidas de una unidad en los últimos 90 días frente a los 90 anteriores que genera alerta.', 'decimal', '25'::jsonb, ARRAY['organization'], '{"min": 1, "max": 500}'::jsonb),
              ('alertas.ausentismo_aumento_pct', 'analytics', 'Anomalía de ausentismo (%)', 'IAR-7 · Aumento de los días de ausencia de una unidad en el último mes frente al promedio de los tres anteriores que se señala como anomalía a revisar.', 'decimal', '50'::jsonb, ARRAY['organization'], '{"min": 1, "max": 1000}'::jsonb),
              ('alertas.gastos_aumento_pct', 'analytics', 'Anomalía de gastos (%)', 'IAR-7 · Aumento del gasto aprobado de una unidad en el último mes frente al promedio de los tres anteriores que se señala como anomalía a revisar.', 'decimal', '50'::jsonb, ARRAY['organization'], '{"min": 1, "max": 1000}'::jsonb),
              ('alertas.rotacion_meses_sin_aumento', 'careers', 'Riesgo de rotación: meses sin aumento', 'ALE-4 · Meses sin cambio de sueldo desde los que el factor «tiempo sin aumento» alcanza su peso completo.', 'integer', '18'::jsonb, ARRAY['organization'], '{"min": 1, "max": 120}'::jsonb),
              ('alertas.rotacion_peso_sin_aumento', 'careers', 'Riesgo de rotación: peso del tiempo sin aumento', 'ALE-4 · Peso del factor (los pesos de los cinco factores se normalizan para sumar 100).', 'integer', '30'::jsonb, ARRAY['organization'], '{"min": 0, "max": 100}'::jsonb),
              ('alertas.rotacion_peso_banda', 'careers', 'Riesgo de rotación: peso de la posición en banda', 'ALE-4 · Peso del factor «sueldo por debajo del punto medio de su banda».', 'integer', '20'::jsonb, ARRAY['organization'], '{"min": 0, "max": 100}'::jsonb),
              ('alertas.rotacion_peso_ausentismo', 'careers', 'Riesgo de rotación: peso del ausentismo', 'ALE-4 · Peso del factor «días de ausencia en los últimos 90 días».', 'integer', '20'::jsonb, ARRAY['organization'], '{"min": 0, "max": 100}'::jsonb),
              ('alertas.rotacion_peso_clima', 'careers', 'Riesgo de rotación: peso del clima del área', 'ALE-4 · Peso del factor «eNPS bajo en la última medición del área» (solo con respuestas sobre el umbral de anonimato).', 'integer', '15'::jsonb, ARRAY['organization'], '{"min": 0, "max": 100}'::jsonb),
              ('alertas.rotacion_peso_cambio_jefe', 'careers', 'Riesgo de rotación: peso de los cambios de jefe', 'ALE-4 · Peso del factor «cambios de jefe en los últimos 12 meses».', 'integer', '15'::jsonb, ARRAY['organization'], '{"min": 0, "max": 100}'::jsonb)
            ON CONFLICT (code) DO NOTHING;

            INSERT INTO permissions (code, module_code, resource, action, kind, is_sensitive, description) VALUES
              ('alerts.alerts.assign', 'analytics', 'alerts', 'assign', 'action', false, 'Asignar alertas de su alcance a una persona responsable'),
              ('ai.drafts.create', 'ai', 'drafts', 'create', 'action', false, 'Pedir borradores de IA (descripciones de puesto, comunicados, preguntas de entrevista, devoluciones) que una persona revisa'),
              ('ai.summaries.create', 'ai', 'summaries', 'create', 'action', false, 'Pedir resúmenes de IA de CV y de comentarios de encuestas (sin puntuar ni ordenar)')
            ON CONFLICT (code) DO NOTHING;
            INSERT INTO system_role_permissions (role_code, permission_code, scope) VALUES
              ('admin_empresa', 'ai.drafts.create', 'organization'),
              ('admin_empresa', 'ai.summaries.create', 'organization'),
              ('admin_empresa', 'alerts.alerts.assign', 'organization'),
              ('manager', 'ai.drafts.create', 'team'),
              ('manager', 'ai.summaries.create', 'team'),
              ('manager', 'alerts.alerts.assign', 'team'),
              ('payroll', 'ai.drafts.create', 'organization'),
              ('payroll', 'alerts.alerts.assign', 'organization'),
              ('recruiter', 'ai.drafts.create', 'organization'),
              ('recruiter', 'ai.summaries.create', 'organization'),
              ('rrhh', 'ai.drafts.create', 'organization'),
              ('rrhh', 'ai.summaries.create', 'organization'),
              ('rrhh', 'alerts.alerts.assign', 'organization'),
              ('sst', 'ai.drafts.create', 'organization'),
              ('sst', 'alerts.alerts.assign', 'organization')
            ON CONFLICT DO NOTHING;
            INSERT INTO role_permissions (tenant_id, role_id, permission_code, scope)
            SELECT r.tenant_id, r.id, srp.permission_code, srp.scope FROM roles r JOIN system_role_permissions srp ON srp.role_code = r.system_role_code
             WHERE srp.permission_code IN ('alerts.alerts.assign','ai.drafts.create','ai.summaries.create')
               AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.tenant_id = r.tenant_id AND rp.role_id = r.id AND rp.permission_code = srp.permission_code);
            SQL);
    }

    public function down(): void
    {
        // Solo hacia adelante: las columnas y los permisos nuevos no se retiran.
    }
};
