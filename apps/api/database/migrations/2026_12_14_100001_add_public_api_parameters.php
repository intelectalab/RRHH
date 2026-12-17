<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * API-1 a API-5 · API pública, webhooks y MCP. Las tablas (api_tokens, oauth_clients, webhook_endpoints,
 * webhook_deliveries, api_request_logs) ya vienen en database/schema.sql; aquí se agregan los parámetros técnicos de
 * la organización (límite por minuto, revisión de tokens sin uso, reintentos de webhooks y vigencia de la conexión
 * MCP) en bases existentes (idempotente). api.limite_por_minuto ya existía sin rango ni descripción: se completa.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            INSERT INTO parameter_definitions (code, module_code, name, description, data_type, default_value, allowed_scopes, options) VALUES
            ('api.limite_por_minuto', 'integrations', 'Llamadas por minuto de un token de API', 'API-3 · RN-API-03: llamadas por minuto que admite cada token cuando el plan no fija su propio límite; al superarlo la API responde 429 con el tiempo de espera.', 'integer', '120'::jsonb, ARRAY['organization'], '{"min": 10, "max": 10000}'::jsonb),
            ('api.dias_sin_uso_revision', 'integrations', 'Días sin uso para revisar un token', 'API-1 · RN-API-08: un token activo sin llamadas durante estos días se marca «para revisión» (no se revoca solo).', 'integer', '90'::jsonb, ARRAY['organization'], '{"min": 7, "max": 730}'::jsonb),
            ('webhooks.intentos_maximos', 'integrations', 'Intentos de entrega de un webhook', 'API-4 · RN-API-05: intentos de cada entrega antes de darla por agotada; al agotarse, la suscripción queda con error y se avisa a los administradores.', 'integer', '8'::jsonb, ARRAY['organization'], '{"min": 1, "max": 20}'::jsonb),
            ('webhooks.espera_base_segundos', 'integrations', 'Espera base entre intentos de un webhook (segundos)', 'API-4 · RN-API-05: espera antes del segundo intento; cada intento siguiente la duplica (hasta 6 horas).', 'integer', '60'::jsonb, ARRAY['organization'], '{"min": 10, "max": 3600}'::jsonb),
            ('webhooks.tiempo_espera_segundos', 'integrations', 'Tiempo máximo de respuesta del receptor (segundos)', 'API-4 · Segundos que se espera la respuesta del receptor en cada intento antes de darlo por fallido.', 'integer', '10'::jsonb, ARRAY['organization'], '{"min": 1, "max": 30}'::jsonb),
            ('mcp.dias_vigencia_token', 'ai', 'Vigencia de la conexión de un asistente por MCP (días)', 'API-5 · Días que dura la autorización de un asistente de IA externo; al vencer, el usuario la vuelve a autorizar.', 'integer', '90'::jsonb, ARRAY['organization'], '{"min": 1, "max": 365}'::jsonb)
            ON CONFLICT (code) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description, options = EXCLUDED.options;
        SQL);
    }

    public function down(): void
    {
        // Solo se agregan parámetros de catálogo; no se quitan para no perder valores de las organizaciones.
    }
};
