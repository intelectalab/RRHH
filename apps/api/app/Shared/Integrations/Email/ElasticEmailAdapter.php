<?php

namespace App\Shared\Integrations\Email;

use App\Shared\Cache\EmailReferences;
use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\DnsPort;
use App\Shared\Integrations\Ports\EmailPort;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * NOT-3 · Correo transaccional por la API v4 de Elastic Email (EMAIL_PROVIDER=elasticemail, ELASTICEMAIL_API_KEY).
 * Los rebotes y quejas llegan firmados a POST /api/v1/webhooks/email (ELASTICEMAIL_WEBHOOK_SECRET).
 */
final class ElasticEmailAdapter implements EmailPort
{
    private const NAME = 'elasticemail';

    /** Diferencia máxima, en segundos, entre la hora de la firma y la del servidor. */
    private const TOLERANCE = 300;

    /** Motivos que indican una dirección que no existe o que nos bloqueó; los demás son problemas pasajeros. */
    private const PERMANENT = ['nomailbox', 'blacklisted', 'notdelivered', 'spam'];

    public function __construct(
        private readonly IntegrationCallRecorder $recorder,
        private readonly DnsPort $dns,
        private readonly string $apiKey,
        private readonly string $webhookSecret,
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
                $files[] = ['BinaryContent' => base64_encode($data), 'Name' => (string) $name, 'ContentType' => EmailAttachment::mime((string) $name)];
            }
        }
        $payload = [
            'Recipients' => ['To' => [$to]],
            'Content' => [
                'Body' => [
                    ['ContentType' => 'HTML', 'Charset' => 'utf-8', 'Content' => $content->html],
                    ['ContentType' => 'PlainText', 'Charset' => 'utf-8', 'Content' => $content->text],
                ],
                'From' => EmailAttachment::sender($from),
                'Subject' => $subject,
            ] + ($files === [] ? [] : ['Attachments' => $files]),
            // Un correo de RRHH no se rastrea: ni aperturas ni clics.
            'Options' => ['TrackOpens' => false, 'TrackClicks' => false],
        ];
        try {
            $response = Http::withHeaders(['X-ElasticEmail-ApiKey' => $this->apiKey])->acceptJson()->timeout(20)->connectTimeout(5)
                ->post(rtrim($this->baseUrl, '/').'/emails/transactional', $payload);
            if (! $response->successful()) {
                throw new EmailProviderException(self::NAME, $response->status());
            }
            $id = $response->json('MessageID') ?? $response->json('data.MessageID') ?? $response->json('TransactionID') ?? $response->json('data.TransactionID');
            if (! is_string($id) || $id === '') {
                throw new EmailProviderException(self::NAME, $response->status(), 'missing_message_id');
            }
        } catch (Throwable $e) {
            $this->recorder->record(self::NAME, 'send', (hrtime(true) - $start) / 1e6, 'failed', $e::class, []);
            throw $e;
        }
        $this->recorder->record(self::NAME, 'send', (hrtime(true) - $start) / 1e6, 'success', null, []);
        EmailReferences::remember($id);

        return $id;
    }

    /** El dominio autorizó a Elastic Email cuando publicó su SPF y su DKIM. */
    public function verifySender(string $address): string
    {
        $domain = strtolower(substr((string) strrchr($address, '@'), 1));
        if ($domain === '') {
            return 'failed';
        }
        $spf = array_filter($this->dns->txtRecords($domain), fn (string $t): bool => str_starts_with(strtolower($t), 'v=spf1') && str_contains(strtolower($t), '_spf.elasticemail.com'));
        $dkim = array_filter($this->dns->txtRecords('api._domainkey.'.$domain), fn (string $t): bool => str_contains(strtolower($t), 'p='));

        return $spf !== [] && $dkim !== [] ? 'verified' : 'pending';
    }

    public function parseFeedback(string $payload, array $headers): array
    {
        $this->assertSigned($payload, $headers);
        $data = json_decode($payload, true);
        if (! is_array($data)) {
            return [];
        }
        $events = [];
        foreach (array_is_list($data) ? $data : [$data] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $item = array_change_key_case($item);
            $id = $item['messageid'] ?? null;
            $kind = match (strtolower((string) ($item['status'] ?? ''))) {
                'sent' => 'delivered',
                'error' => in_array(strtolower((string) ($item['category'] ?? '')), self::PERMANENT, true) ? 'bounce' : 'soft_bounce',
                'abusereport' => 'complaint',
                default => null,
            };
            if (! is_string($id) || $id === '' || $kind === null) {
                continue;
            }
            $category = $item['category'] ?? null;
            $events[] = new EmailFeedbackEvent($id, $kind, is_string($category) && $category !== '' ? mb_substr($category, 0, 60) : null);
        }

        return $events;
    }

    /**
     * Firma v1: HMAC-SHA256 de «hora, método, ruta con consulta y cuerpo», separados por saltos de línea.
     *
     * @param  array<string, string>  $headers
     */
    private function assertSigned(string $payload, array $headers): void
    {
        $timestamp = $headers['x-elasticemail-timestamp'] ?? '';
        $signature = $headers['x-elasticemail-signature'] ?? '';
        if ($this->webhookSecret === '' || ! ctype_digit($timestamp) || ! str_starts_with($signature, 'v1=')) {
            throw new InvalidWebhookSignature('invalid_signature');
        }
        $seconds = strlen($timestamp) > 11 ? intdiv((int) $timestamp, 1000) : (int) $timestamp;
        $expected = hash_hmac('sha256', implode("\n", [$timestamp, $headers[':method'] ?? 'POST', $headers[':path'] ?? '', $payload]), $this->webhookSecret);
        if (abs(now()->getTimestamp() - $seconds) > self::TOLERANCE || ! hash_equals($expected, substr($signature, 3))) {
            throw new InvalidWebhookSignature('invalid_signature');
        }
    }
}
