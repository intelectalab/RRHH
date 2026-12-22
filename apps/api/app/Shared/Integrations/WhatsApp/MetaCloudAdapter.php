<?php

namespace App\Shared\Integrations\WhatsApp;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\MessagingPort;
use App\Shared\Integrations\Ports\WebhookEnvelope;
use App\Shared\Messaging\HubSignature;
use App\Shared\Messaging\InboundMessage;
use App\Shared\Messaging\OutboundMessage;
use App\Shared\Messaging\TemplateDecision;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * WHA-1 a WHA-5 · NOT-5 · WhatsApp por la API oficial de Meta (Cloud API), sin intermediarios.
 * Dentro de las 24 horas desde el último mensaje de la persona se responde con texto; fuera de ellas, solo con
 * plantillas aprobadas. Las credenciales salen de la organización activa (MetaCredentials).
 */
final class MetaCloudAdapter implements MessagingPort, WebhookEnvelope
{
    public function __construct(private readonly IntegrationCallRecorder $recorder) {}

    public function providerName(): string
    {
        return MetaCredentials::PROVIDER;
    }

    public function isFake(): bool
    {
        return false;
    }

    public function send(OutboundMessage $message): string
    {
        if ($message->channel !== 'whatsapp') {
            throw new RuntimeException('meta_cloud_only_whatsapp');
        }
        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => (string) preg_replace('/\D/', '', $message->to)];
        $payload += $message->providerTemplateRef === null
            ? ['type' => 'text', 'text' => ['preview_url' => false, 'body' => mb_substr($message->body, 0, 4096)]]
            : ['type' => 'template', 'template' => $this->template($message)];

        $response = $this->call('send', fn (MetaCredentials $c): Response => $this->http($c)->post($this->url($c->phoneNumberId.'/messages'), $payload));
        $id = $response->json('messages.0.id');
        if (! is_string($id) || $id === '') {
            throw new RuntimeException('meta_missing_message_id');
        }

        return $id;
    }

    /** @return array<string, mixed> */
    private function template(OutboundMessage $message): array
    {
        [$name, $locale] = MetaTemplate::parse((string) $message->providerTemplateRef);
        $texts = fn (array $values): array => array_map(fn (string $v): array => ['type' => 'text', 'text' => MetaTemplate::clean($v)], $values);
        $components = [];
        if ($message->templateCode !== null && MetaTemplate::isAuthentication($message->templateCode)) {
            $code = (string) ($message->templateValues['code'] ?? '');
            $components = [
                ['type' => 'body', 'parameters' => $texts([$code])],
                ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => $texts([$code])],
            ];
        } elseif ($message->templateOrder !== []) {
            $components = [['type' => 'body', 'parameters' => $texts(array_map(
                fn (string $name): string => (string) ($message->templateValues[$name] ?? ''), $message->templateOrder))]];
        }

        return ['name' => $name, 'language' => ['code' => self::language($locale)]] + ($components === [] ? [] : ['components' => $components]);
    }

    public function submitTemplate(string $code, string $locale, string $body): TemplateDecision
    {
        $name = MetaTemplate::name($code, $body);
        $auth = MetaTemplate::isAuthentication($code);
        $variables = MetaTemplate::variables($body);
        $components = $auth
            ? [['type' => 'BODY', 'add_security_recommendation' => true], ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE']]]]
            : [['type' => 'BODY', 'text' => MetaTemplate::body($body, $locale)]
                + ($variables === [] ? [] : ['example' => ['body_text' => [array_map(fn (string $v): string => 'ejemplo_'.$v, $variables)]]])];

        $response = $this->call('submit_template', fn (MetaCredentials $c): Response => $this->http($c)->post($this->url($c->businessAccountId.'/message_templates'), [
            'name' => $name, 'language' => self::language($locale), 'category' => $auth ? 'AUTHENTICATION' : 'UTILITY', 'components' => $components,
        ]));

        return new TemplateDecision(self::decision((string) $response->json('status')), MetaTemplate::reference($name, $locale));
    }

    public function parseInbound(array $payload): ?InboundMessage
    {
        $from = $payload['from'] ?? null;
        $id = $payload['id'] ?? null;
        if (! is_string($from) || ! is_string($id) || $from === '' || $id === '') {
            return null;
        }
        $type = $payload['type'] ?? null;
        $to = is_string($payload['_to'] ?? null) ? $payload['_to'] : null;
        if ($type === 'location' && is_array($payload['location'] ?? null)) {
            return new InboundMessage('whatsapp', '+'.$from, '', $id, InboundMessage::KIND_LOCATION,
                (float) ($payload['location']['latitude'] ?? 0), (float) ($payload['location']['longitude'] ?? 0), $to);
        }
        // Los avisos del sistema y las reacciones no son mensajes de la persona.
        if (in_array($type, ['system', 'reaction', 'unsupported'], true)) {
            return null;
        }
        $body = match ($type) {
            'text' => $payload['text']['body'] ?? '',
            'button' => $payload['button']['text'] ?? '',
            'interactive' => $payload['interactive']['button_reply']['id'] ?? $payload['interactive']['list_reply']['id'] ?? '',
            // Un audio o una foto llega como texto vacío: el menú responde que no lo entendió.
            default => '',
        };

        return new InboundMessage('whatsapp', '+'.$from, is_string($body) ? $body : '', $id, to: $to);
    }

    /** Meta firma con la clave secreta de la app, que es una sola para toda la plataforma. */
    public function verifyInboundSignature(string $rawBody, ?string $signature, string $secret): bool
    {
        $app = (string) config('integrations.meta.app_secret', '');

        return HubSignature::verify($rawBody, $signature, $app !== '' ? $app : $secret);
    }

    public function open(array $payload): array
    {
        $out = ['messages' => [], 'statuses' => [], 'templates' => []];
        foreach (self::items($payload['entry'] ?? null) as $entry) {
            foreach (self::items($entry['changes'] ?? null) as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                if (($change['field'] ?? null) === 'messages') {
                    $to = $value['metadata']['display_phone_number'] ?? null;
                    foreach (self::items($value['messages'] ?? null) as $m) {
                        $out['messages'][] = $m + ['_to' => is_string($to) ? $to : null];
                    }
                    foreach (self::items($value['statuses'] ?? null) as $s) {
                        if (is_string($s['id'] ?? null) && in_array($s['status'] ?? null, ['sent', 'delivered', 'read', 'failed'], true)) {
                            $code = $s['errors'][0]['code'] ?? null;
                            $out['statuses'][] = ['id' => $s['id'], 'status' => $s['status'], 'error' => is_scalar($code) ? 'meta_code_'.$code : null];
                        }
                    }
                } elseif (($change['field'] ?? null) === 'message_template_status_update' && is_string($value['message_template_name'] ?? null)) {
                    $reason = $value['reason'] ?? null;
                    $out['templates'][] = [
                        'ref' => MetaTemplate::reference($value['message_template_name'], self::locale((string) ($value['message_template_language'] ?? 'es'))),
                        'status' => self::decision((string) ($value['event'] ?? '')),
                        'reason' => is_string($reason) && ! in_array($reason, ['', 'NONE'], true) ? mb_substr($reason, 0, 200) : null,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * WHA-1 · Comprueba el número y pide a Meta que envíe los mensajes de esta organización a su dirección.
     *
     * @return array{display_number: string|null, verified_name: string|null, quality: string|null}
     */
    public function connect(string $callbackUrl, string $verifyToken): array
    {
        $phone = $this->call('phone_number', fn (MetaCredentials $c): Response => $this->http($c)->get($this->url($c->phoneNumberId), ['fields' => 'display_phone_number,verified_name,quality_rating']));
        $this->call('subscribe', fn (MetaCredentials $c): Response => $this->http($c)->post($this->url($c->businessAccountId.'/subscribed_apps'),
            ['override_callback_uri' => $callbackUrl, 'verify_token' => $verifyToken]));
        $text = fn (string $key): ?string => is_string($phone->json($key)) ? $phone->json($key) : null;

        return ['display_number' => $text('display_phone_number'), 'verified_name' => $text('verified_name'), 'quality' => $text('quality_rating')];
    }

    /** @param  callable(MetaCredentials): Response  $request */
    private function call(string $operation, callable $request): Response
    {
        $credentials = MetaCredentials::current() ?? throw new RuntimeException('meta_credentials_missing');
        $start = hrtime(true);
        try {
            $response = $request($credentials);
            if (! $response->successful()) {
                $code = $response->json('error.code');
                throw new MetaApiException($response->status(), is_numeric($code) ? (int) $code : null);
            }
        } catch (Throwable $e) {
            $e = $e instanceof ConnectionException ? new MetaApiException(0) : $e; // Sin red: el mensaje original lleva la dirección completa.
            $this->recorder->record($this->providerName(), $operation, (hrtime(true) - $start) / 1e6, 'failed', $e instanceof MetaApiException ? $e->getMessage() : $e::class);
            throw $e;
        }
        $this->recorder->record($this->providerName(), $operation, (hrtime(true) - $start) / 1e6, 'success');

        return $response;
    }

    private function http(MetaCredentials $c): PendingRequest
    {
        return Http::withToken($c->accessToken)->acceptJson()->timeout(20)->connectTimeout(5);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('integrations.meta.graph_url', 'https://graph.facebook.com'), '/').'/'.config('integrations.meta.graph_version').'/'.$path;
    }

    private static function decision(string $status): string
    {
        return match (strtoupper($status)) {
            'APPROVED' => 'approved',
            'REJECTED', 'DISABLED' => 'rejected',
            default => 'pending',
        };
    }

    private static function language(string $locale): string
    {
        return $locale === 'pt' ? 'pt_BR' : $locale;
    }

    private static function locale(string $language): string
    {
        return substr(strtolower($language), 0, 2);
    }

    /** @return list<array<string, mixed>> */
    private static function items(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
