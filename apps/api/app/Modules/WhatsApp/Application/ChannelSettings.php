<?php

namespace App\Modules\WhatsApp\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Integrations\WhatsApp\MetaApiException;
use App\Shared\Integrations\WhatsApp\MetaCloudAdapter;
use App\Shared\Integrations\WhatsApp\MetaCredentials;
use App\Shared\Security\FieldCipher;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\Resolution\TenantDirectory;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * WHA-1 · WHA-2 · Configuración del canal de WhatsApp de la organización:
 *  - el proveedor, el número de la empresa y las credenciales viven en message_channels (canal whatsapp); el
 *    secreto del webhook y el token del proveedor se guardan cifrados y nunca se devuelven (solo si están puestos);
 *  - lo demás son parámetros de la organización con vigencia (trámites habilitados, entrega de documentos,
 *    reverificación, sesión y caducidad del enlace), que se cambian con el servicio común de parámetros;
 *  - el webhook se publica en el dominio de la organización (la organización se resuelve por el host).
 */
final class ChannelSettings
{
    public const ACTIONS = 'whatsapp.acciones_permitidas';

    public const DELIVERY = 'whatsapp.entrega_documentos';

    public const STEP_UP = 'whatsapp.reverificacion_minutos';

    public const SESSION = 'whatsapp.sesion_minutos';

    public const LINK = 'whatsapp.enlace_minutos';

    /** Campo de la API → parámetro de la organización. */
    private const PARAMETERS = [
        'allowed_actions' => self::ACTIONS,
        'document_delivery' => self::DELIVERY,
        'step_up_minutes' => self::STEP_UP,
        'session_minutes' => self::SESSION,
        'link_minutes' => self::LINK,
    ];

    public function __construct(
        private readonly ParameterResolver $parameters,
        private readonly AuditLogger $audit,
        private readonly TenantDirectory $tenants,
        private readonly MetaCloudAdapter $meta,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function show(): array
    {
        $channel = $this->channel();
        $config = $this->config($channel);
        $out = [
            'enabled' => $channel !== null && $channel->status === 'active',
            'provider' => $channel?->provider,
            'business_number' => $channel?->sender_identity,
            'webhook_url' => $this->baseUrl().'/api/v1/channels/whatsapp/webhook',
            'webhook_secret_set' => ($config['webhook_secret'] ?? '') !== '',
            'access_token_set' => ($config['access_token'] ?? '') !== '',
            'phone_number_id' => ($config['phone_number_id'] ?? '') !== '' ? $config['phone_number_id'] : null,
            'business_account_id' => ($config['business_account_id'] ?? '') !== '' ? $config['business_account_id'] : null,
            'platform_ready' => $this->platformReady($channel?->provider),
            'providers' => $this->providers(),
        ];
        foreach (self::PARAMETERS as $field => $code) {
            $out[$field] = $this->parameters->value($code);
        }
        $out['linked_contacts'] = DB::table('whatsapp_contacts')->where('status', 'linked')->count();
        $out['pending_handoffs'] = DB::table('whatsapp_conversations')->where('status', 'open')->whereNotNull('handoff_requested_at')->count();

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(array $input): array
    {
        $channel = $this->channel();
        $enabling = ($input['enabled'] ?? ($channel?->status === 'active')) === true;
        $config = $this->config($channel);
        foreach (['webhook_secret', 'access_token', 'phone_number_id', 'business_account_id'] as $key) {
            if (array_key_exists($key, $input) && is_string($input[$key]) && $input[$key] !== '') {
                $config[$key] = $input[$key];
            }
        }
        $provider = (string) ($input['provider'] ?? $channel->provider ?? 'default');
        $number = array_key_exists('business_number', $input) ? $input['business_number'] : $channel?->sender_identity;
        if ($enabling && (($config['webhook_secret'] ?? '') === '' || ! is_string($number) || $number === '')) {
            throw ValidationException::withMessages(['enabled' => [(string) trans('whatsapp.settings.incomplete')]]);
        }
        if ($enabling && $provider === MetaCredentials::PROVIDER && (($config['phone_number_id'] ?? '') === '' || ($config['business_account_id'] ?? '') === ''
            || (($config['access_token'] ?? '') === '' && (string) config('integrations.meta.system_token', '') === ''))) {
            throw ValidationException::withMessages(['enabled' => [(string) trans('whatsapp.settings.meta_incomplete')]]);
        }

        DB::transaction(function () use ($input, $channel, $enabling, $config, $provider, $number): void {
            $before = $channel === null ? null : ['status' => $channel->status, 'provider' => $channel->provider, 'business_number' => $channel->sender_identity];
            $values = ['provider' => $provider, 'sender_identity' => $number, 'status' => $enabling ? 'active' : 'inactive',
                'config_enc' => $config === [] ? null : FieldCipher::encrypt((string) json_encode($config)), 'updated_at' => now()];
            if ($channel === null) {
                $id = (string) DB::table('message_channels')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'channel' => 'whatsapp'] + $values);
            } else {
                $id = (string) $channel->id;
                DB::table('message_channels')->where('id', $id)->update($values);
            }
            // Los secretos no van a la auditoría: solo si se cambiaron.
            $this->audit->record('whatsapp.settings_changed', 'message_channel', $id, $before, [
                'status' => $values['status'], 'provider' => $provider, 'business_number' => $number,
                'webhook_secret_changed' => is_string($input['webhook_secret'] ?? null) && $input['webhook_secret'] !== '',
                'access_token_changed' => is_string($input['access_token'] ?? null) && $input['access_token'] !== '',
            ]);
            foreach (self::PARAMETERS as $field => $code) {
                if (array_key_exists($field, $input) && $input[$field] !== $this->parameters->value($code)) {
                    $this->parameters->set($code, $input[$field], 'organization', null, null, (string) trans('whatsapp.settings.reason'));
                }
            }
        });

        return $this->show();
    }

    /** Secreto con que se firma el webhook (vacío si el canal no está configurado o está apagado). */
    public function webhookSecret(): string
    {
        $channel = $this->channel();

        return $channel === null || $channel->status !== 'active' ? '' : (string) ($this->config($channel)['webhook_secret'] ?? '');
    }

    /**
     * WHA-1 · Prueba las credenciales con Meta y deja los mensajes de la organización apuntando a su webhook.
     *
     * @return array{display_number: string|null, verified_name: string|null, quality: string|null}
     */
    public function connect(): array
    {
        $channel = $this->activeChannel();
        if ($channel === null || $channel->provider !== MetaCredentials::PROVIDER) {
            throw new AyniException('invalid_transition', 409, (string) trans('whatsapp.settings.connect_unavailable'));
        }
        if (! $this->platformReady($channel->provider)) {
            throw new AyniException('provider_not_configured', 409, (string) trans('whatsapp.settings.platform_missing'));
        }
        try {
            $result = $this->meta->connect($this->baseUrl().'/api/v1/channels/whatsapp/webhook', $this->webhookSecret());
        } catch (MetaApiException $e) {
            throw new AyniException('provider_rejected', 422, (string) trans('whatsapp.settings.connect_failed', ['code' => $e->metaCode ?? $e->httpStatus]));
        }
        $this->audit->record('whatsapp.connected', 'message_channel', (string) $channel->id, null, ['provider' => $channel->provider, 'quality' => $result['quality']]);

        return $result;
    }

    /** La clave secreta de la app de Meta es de la plataforma: sin ella ningún webhook se puede comprobar. */
    private function platformReady(?string $provider): bool
    {
        return $provider !== MetaCredentials::PROVIDER || (string) config('integrations.meta.app_secret', '') !== '';
    }

    public function activeChannel(): ?\stdClass
    {
        $channel = $this->channel();

        return $channel !== null && $channel->status === 'active' ? $channel : null;
    }

    /** Raíz del dominio de la organización para enlaces (webhook y documentos). */
    public function baseUrl(): string
    {
        $slug = $this->tenants->profile(TenancyScope::requireTenant())['slug'] ?? '';

        return rtrim(str_replace('{slug}', $slug, (string) config('tenancy.app_url', 'http://{slug}.localhost:3000')), '/');
    }

    /** @return list<string> */
    public function allowedActions(): array
    {
        $value = $this->parameters->value(self::ACTIONS);

        return is_array($value) ? array_values(array_map('strval', $value)) : [];
    }

    public function integer(string $code, int $fallback): int
    {
        $value = $this->parameters->value($code);

        return is_numeric($value) ? max(1, (int) $value) : $fallback;
    }

    /** Idioma de la organización (org.idioma_defecto) para quien aún no es un usuario conocido. */
    public function locale(): string
    {
        $value = $this->parameters->value('org.idioma_defecto');

        return in_array($value, ['es', 'en', 'pt'], true) ? (string) $value : 'es';
    }

    public function delivery(): string
    {
        return $this->parameters->value(self::DELIVERY) === 'portal' ? 'portal' : 'link';
    }

    /** @return list<string> */
    public function providers(): array
    {
        return array_values(array_unique(array_merge(['default'], array_keys((array) config('integrations.messaging_providers', [])))));
    }

    private function channel(): ?\stdClass
    {
        $row = DB::table('message_channels')->where('channel', 'whatsapp')->orderBy('created_at')->first();

        return $row instanceof \stdClass ? $row : null;
    }

    /**
     * @return array<string, string>
     */
    private function config(?\stdClass $channel): array
    {
        if ($channel === null || $channel->config_enc === null || $channel->config_enc === '') {
            return [];
        }
        $decoded = json_decode(FieldCipher::decrypt((string) $channel->config_enc), true);

        return is_array($decoded) ? array_map('strval', $decoded) : [];
    }
}
