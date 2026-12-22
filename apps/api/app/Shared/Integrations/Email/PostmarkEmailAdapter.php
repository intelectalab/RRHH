<?php

namespace App\Shared\Integrations\Email;

use App\Shared\Cache\EmailReferences;
use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\EmailPort;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * NOT-3 · Correo transaccional por Postmark (EMAIL_PROVIDER=postmark, POSTMARK_TOKEN). Postmark no firma sus avisos:
 * se protegen con usuario y clave en la dirección del webhook (POSTMARK_WEBHOOK_USER y POSTMARK_WEBHOOK_PASSWORD).
 */
final class PostmarkEmailAdapter implements EmailPort
{
    private const NAME = 'postmark';

    private const PERMANENT = ['HardBounce', 'BadEmailAddress', 'ManuallyDeactivated', 'Blocked'];

    public function __construct(
        private readonly IntegrationCallRecorder $recorder,
        private readonly string $token,
        private readonly string $webhookUser,
        private readonly string $webhookPassword,
        private readonly string $baseUrl,
    ) {}

    public function providerName(): string
    {
        return self::NAME;
    }

    public function isFake(): bool
    {
        return false;
    }

    public function send(string $to, string $subject, string $body, array $attachments = [], ?string $from = null): string
    {
        $start = hrtime(true);
        $content = EmailBody::from($subject, $body);
        $files = [];
        foreach ($attachments as $name => $data) {
            if (is_string($data)) {
                $files[] = ['Name' => (string) $name, 'Content' => base64_encode($data), 'ContentType' => EmailAttachment::mime((string) $name)];
            }
        }
        try {
            $response = Http::withHeaders(['X-Postmark-Server-Token' => $this->token])->acceptJson()->timeout(20)->connectTimeout(5)
                ->post(rtrim($this->baseUrl, '/').'/email', [
                    'From' => EmailAttachment::sender($from), 'To' => $to, 'Subject' => $subject, 'HtmlBody' => $content->html, 'TextBody' => $content->text,
                    'TrackOpens' => false, 'TrackLinks' => 'None', 'MessageStream' => 'outbound',
                ] + ($files === [] ? [] : ['Attachments' => $files]));
            $id = $response->json('MessageID');
            if (! $response->successful() || ! is_string($id) || $id === '') {
                throw new EmailProviderException(self::NAME, $response->status(), is_scalar($response->json('ErrorCode')) ? 'code_'.$response->json('ErrorCode') : null);
            }
        } catch (Throwable $e) {
            $this->recorder->record(self::NAME, 'send', (hrtime(true) - $start) / 1e6, 'failed', $e::class, []);
            throw $e;
        }
        $this->recorder->record(self::NAME, 'send', (hrtime(true) - $start) / 1e6, 'success', null, []);
        EmailReferences::remember($id);

        return $id;
    }

    /** Los dominios de Postmark se confirman en su consola: el remitente propio queda pendiente hasta revisarlo. */
    public function verifySender(string $address): string
    {
        return 'pending';
    }

    public function parseFeedback(string $payload, array $headers): array
    {
        $expected = 'Basic '.base64_encode($this->webhookUser.':'.$this->webhookPassword);
        if ($this->webhookPassword === '' || ! hash_equals($expected, $headers['authorization'] ?? '')) {
            throw new InvalidWebhookSignature('invalid_signature');
        }
        $data = json_decode($payload, true);
        $id = is_array($data) ? ($data['MessageID'] ?? null) : null;
        if (! is_array($data) || ! is_string($id) || $id === '') {
            return [];
        }
        $type = is_string($data['Type'] ?? null) ? $data['Type'] : '';
        $kind = match ($data['RecordType'] ?? null) {
            'Delivery' => 'delivered',
            'SpamComplaint' => 'complaint',
            'Bounce' => in_array($type, self::PERMANENT, true) ? 'bounce' : 'soft_bounce',
            default => null,
        };

        return $kind === null ? [] : [new EmailFeedbackEvent($id, $kind, $type === '' ? null : mb_substr($type, 0, 60))];
    }
}
