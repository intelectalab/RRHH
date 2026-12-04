<?php

namespace App\Modules\Platform\Application\Web;

use App\Modules\Platform\Application\Console\ConsoleAudit;
use App\Modules\Platform\Application\PlatformSettings;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * WEB-10 · WEB-11 · WEB-13 · Ajustes del sitio que se cambian desde la consola sin desplegar: política de cookies
 * (versión, categorías y vigencia del consentimiento), identificadores de medición (el sitio solo los carga con
 * consentimiento), chatbot (encendido, saludo, WhatsApp de ventas, retención y tope de mensajes) y prueba social.
 * Viven en platform_settings (claves web.*) con sus valores por defecto en config/platform.php; cada cambio queda
 * en la auditoría de la consola con el antes y el después.
 */
final class WebSiteSettings
{
    public const SECTIONS = ['cookies', 'measurement', 'chatbot', 'social_proof'];

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly ConsoleAudit $audit,
    ) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $out = [];
        foreach (self::SECTIONS as $section) {
            $out[$section] = $this->section($section);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function section(string $section): array
    {
        $defaults = (array) (((array) config('platform.settings', []))['web.'.$section] ?? []);
        $stored = $this->settings->value('web.'.$section);

        return array_replace_recursive($defaults, is_array($stored) ? $stored : []);
    }

    /**
     * Cambia una o varias secciones. Lo que no se envía se conserva.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, array<string, mixed>>
     */
    public function update(array $input, PlatformUser $actor): array
    {
        $rules = [
            'cookies' => ['sometimes', 'array'],
            'cookies.policy_version' => ['sometimes', 'string', 'regex:/^[0-9A-Za-z._-]{1,20}$/'],
            'cookies.consent_days' => ['sometimes', 'integer', 'min:1', 'max:730'],
            'cookies.categories' => ['sometimes', 'array'],
            'cookies.categories.analytics' => ['sometimes', 'boolean'],
            'cookies.categories.marketing' => ['sometimes', 'boolean'],
            'measurement' => ['sometimes', 'array'],
            'measurement.ga4_id' => ['sometimes', 'nullable', 'string', 'regex:/^G-[A-Z0-9]{4,20}$/'],
            'measurement.meta_pixel_id' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9]{6,20}$/'],
            'chatbot' => ['sometimes', 'array'],
            'chatbot.enabled' => ['sometimes', 'boolean'],
            'chatbot.greeting' => ['sometimes', 'array'],
            'chatbot.greeting.es' => ['sometimes', 'nullable', 'string', 'max:300'],
            'chatbot.greeting.en' => ['sometimes', 'nullable', 'string', 'max:300'],
            'chatbot.greeting.pt' => ['sometimes', 'nullable', 'string', 'max:300'],
            'chatbot.whatsapp_number' => ['sometimes', 'nullable', 'string', 'regex:/^\+?[0-9]{8,15}$/'],
            'chatbot.retention_days' => ['sometimes', 'integer', 'min:1', 'max:730'],
            'chatbot.max_messages_per_session' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'social_proof' => ['sometimes', 'array'],
            'social_proof.enabled' => ['sometimes', 'boolean'],
        ];
        $v = Validator::make($input, $rules);
        if ($v->fails()) {
            throw new ValidationException($v);
        }
        $data = $v->validated();
        $changed = array_values(array_intersect(self::SECTIONS, array_keys($data)));
        if ($changed === []) {
            throw ValidationException::withMessages(['settings' => [(string) trans('platform.web.settings_empty')]]);
        }

        DB::transaction(function () use ($data, $changed, $actor): void {
            foreach ($changed as $section) {
                $before = $this->section($section);
                $after = array_replace_recursive($before, (array) $data[$section]);
                $payload = json_encode($after, JSON_THROW_ON_ERROR);
                $key = 'web.'.$section;
                if (DB::table('platform_settings')->where('key', $key)->exists()) {
                    DB::table('platform_settings')->where('key', $key)->update(['value' => $payload]);
                } else {
                    DB::table('platform_settings')->insert(['key' => $key, 'value' => $payload]);
                }
                $this->audit->record('web_settings.updated', $actor, 'platform_setting', null, ['key' => $key, 'value' => $before], ['key' => $key, 'value' => $after]);
            }
        });

        return $this->all();
    }

    /**
     * WEB-11 · Lo que el sitio necesita al cargar (sin datos internos: ni la retención ni el tope del chatbot).
     *
     * @param  list<array<string, mixed>>  $popups
     * @return array<string, mixed>
     */
    public function forSite(array $popups): array
    {
        $cookies = $this->section('cookies');
        $measurement = $this->section('measurement');
        $chatbot = $this->section('chatbot');

        return [
            'cookies' => [
                'policy_version' => (string) ($cookies['policy_version'] ?? '1'),
                'consent_days' => (int) ($cookies['consent_days'] ?? 1),
                'categories' => [
                    'analytics' => (bool) ($cookies['categories']['analytics'] ?? false),
                    'marketing' => (bool) ($cookies['categories']['marketing'] ?? false),
                ],
            ],
            'measurement' => [
                'ga4_id' => $measurement['ga4_id'] ?? null,
                'meta_pixel_id' => $measurement['meta_pixel_id'] ?? null,
            ],
            'chatbot' => [
                'enabled' => (bool) ($chatbot['enabled'] ?? false),
                'greeting' => is_array($chatbot['greeting'] ?? null) ? $chatbot['greeting'] : null,
                'whatsapp_number' => $chatbot['whatsapp_number'] ?? null,
            ],
            'social_proof' => ['enabled' => (bool) ($this->section('social_proof')['enabled'] ?? false)],
            'popups' => $popups,
        ];
    }
}
