<?php

use App\Shared\Integrations\WhatsApp\MetaCloudAdapter;

return [
    /*
     * Fuera de producción los puertos usan implementaciones falsas. Con 'mailpit', el correo y los
     * SMS/WhatsApp se entregan al buzón local de pruebas (http://localhost:8025) para poder leerlos
     * al probar a mano; las pruebas automáticas siguen con los falsos en memoria.
     */
    'dev_inbox' => env('INTEGRATIONS_DEV_INBOX'),

    /*
     * QA-17 · Proveedor real de correo. 'smtp' envía por el SMTP configurado en config/mail.php (MAIL_*),
     * en producción y en el ambiente de prueba. Sin valor, fuera de producción se usa el falso o el buzón local.
     */
    'email_provider' => env('EMAIL_PROVIDER'),

    /*
     * NOT-3 · Proveedores de correo por API. EMAIL_PROVIDER acepta uno o varios en orden de uso:
     * «elasticemail», «postmark», «smtp» o, por ejemplo, «elasticemail,smtp». Amazon SES, SendGrid, Brevo, Mailgun y
     * otros se usan por su SMTP (MAIL_*).
     */
    'email' => [
        'elasticemail' => [
            'key' => env('ELASTICEMAIL_API_KEY', ''),
            'webhook_secret' => env('ELASTICEMAIL_WEBHOOK_SECRET', ''),
            'url' => env('ELASTICEMAIL_URL', 'https://api.elasticemail.com/v4'),
        ],
        'postmark' => [
            'key' => env('POSTMARK_TOKEN', ''),
            'webhook_user' => env('POSTMARK_WEBHOOK_USER', 'gestiahr'),
            'webhook_password' => env('POSTMARK_WEBHOOK_PASSWORD', ''),
            'url' => env('POSTMARK_URL', 'https://api.postmarkapp.com'),
        ],
    ],

    /*
     * NOT-5 · Proveedores de SMS/WhatsApp disponibles: nombre (message_channels.provider) → clase que
     * implementa App\Shared\Integrations\Ports\MessagingPort. Agregar un proveedor es registrar aquí su
     * adaptador; los módulos que envían mensajes no cambian.
     */
    'messaging_providers' => [
        'meta_cloud' => MetaCloudAdapter::class,
    ],

    /*
     * WHA-1 · App de Meta de la plataforma (proveedor de Meta). app_secret firma los webhooks de todos los números;
     * system_token es opcional: solo se usa si la organización no guardó su propio token.
     */
    'meta' => [
        'app_secret' => env('META_APP_SECRET', ''),
        'system_token' => env('META_SYSTEM_TOKEN', ''),
        'graph_version' => env('META_GRAPH_VERSION', 'v25.0'),
        'graph_url' => env('META_GRAPH_URL', 'https://graph.facebook.com'),
    ],

    /*
     * IAR-1 · Proveedor de IA: «anthropic» u «openai» (también servicios con la misma API, con AI_BASE_URL). El modelo
     * y la clave son obligatorios; sin ellos la IA queda como no disponible en producción.
     */
    'ai' => [
        'provider' => env('AI_PROVIDER', ''),
        'model' => env('AI_MODEL', ''),
        'key' => env('AI_API_KEY', ''),
        'url' => env('AI_BASE_URL', ''),
        'timeout' => (int) env('AI_TIMEOUT_SECONDS', 25),
        'max_tokens' => (int) env('AI_MAX_TOKENS', 1500),
    ],

    /*
     * INT-1 · Conectores reales del catálogo: código (integration_connectors.code) → clase que implementa
     * App\Shared\Integrations\Ports\ConnectorPort. Sin registro, fuera de producción responde el conector falso.
     */
    'connectors' => [],

    /* INT-1 · Minutos entre sincronizaciones programadas de una integración activa. */
    'sync_interval_minutes' => (int) env('INTEGRATIONS_SYNC_INTERVAL_MINUTES', 60),

    /*
     * INT-5 · Proveedores de identidad reales por protocolo (saml, oidc) → clase que implementa SsoPort.
     */
    'sso_providers' => [],

    /*
     * NOT-3 · Secreto con el que se firman los avisos de rebote del proveedor de correo que llegan a
     * POST /api/v1/webhooks/email (adaptadores de desarrollo y pruebas; un proveedor real usa su firma).
     */
    'email_webhook_secret' => env('EMAIL_WEBHOOK_SECRET', ''),
];
