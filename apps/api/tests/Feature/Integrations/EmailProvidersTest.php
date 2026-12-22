<?php

use App\Modules\Notifications\Application\Email\EmailFeedback;
use App\Shared\Integrations\Email\ElasticEmailAdapter;
use App\Shared\Integrations\Email\EmailBody;
use App\Shared\Integrations\Email\EmailProviderException;
use App\Shared\Integrations\Email\EmailReferences;
use App\Shared\Integrations\Email\FailoverEmailAdapter;
use App\Shared\Integrations\Email\InvalidWebhookSignature;
use App\Shared\Integrations\Email\PostmarkEmailAdapter;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Integrations\Ports\DnsPort;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

const EMAIL_TENANT = 'bbbbbbbb-a0d1-4000-8000-00000000000b';

function emailManager(string $providers): IntegrationManager
{
    config()->set('integrations.email_provider', $providers);
    config()->set('integrations.email.elasticemail', ['key' => 'ee-key', 'webhook_secret' => 'ee-secret', 'url' => 'https://api.elasticemail.com/v4']);
    config()->set('integrations.email.postmark', ['key' => 'pm-key', 'webhook_user' => 'gestiahr', 'webhook_password' => 'pm-pass', 'url' => 'https://api.postmarkapp.com']);
    config()->set('mail.from.address', 'avisos@gestiahr.test');
    config()->set('mail.from.name', 'GestiaHR');
    app()->forgetInstance(IntegrationManager::class);

    return app(IntegrationManager::class);
}

/** @return array<string, string> */
function elasticHeaders(string $payload, ?int $at = null, string $path = '/api/v1/webhooks/email'): array
{
    $t = (string) ($at ?? now()->getTimestamp());

    return ['x-elasticemail-timestamp' => $t, 'x-elasticemail-signature' => 'v1='.hash_hmac('sha256', "{$t}\nPOST\n{$path}\n{$payload}", 'ee-secret'),
        ':method' => 'POST', ':path' => $path];
}

afterEach(function (): void {
    TenancyScope::clear(false);
});

test('NOT-3: Elastic Email envía HTML y texto, con remitente propio, adjunto y sin rastreo', function (): void {
    Http::fake(['api.elasticemail.com/*' => Http::response(['TransactionID' => 't-1', 'MessageID' => 'm-1'])]);

    $id = emailManager('elasticemail')->email()->send('ana@cliente.pe', 'Tu boleta', "Hola Ana:\n\nRevísala aquí: https://demo.test/mi/boletas", ['boleta.pdf' => '%PDF'], 'rrhh@cliente.pe');

    expect($id)->toBe('m-1');
    Http::assertSent(function (Request $r): bool {
        $c = $r['Content'];

        return $r->url() === 'https://api.elasticemail.com/v4/emails/transactional' && $r->hasHeader('X-ElasticEmail-ApiKey', 'ee-key')
            && $r['Recipients']['To'] === ['ana@cliente.pe'] && $c['From'] === 'GestiaHR <rrhh@cliente.pe>'
            && str_contains($c['Body'][0]['Content'], '<a href="https://demo.test/mi/boletas"') && $c['Body'][1]['ContentType'] === 'PlainText'
            && $c['Attachments'][0] === ['BinaryContent' => base64_encode('%PDF'), 'Name' => 'boleta.pdf', 'ContentType' => 'application/pdf']
            && $r['Options'] === ['TrackOpens' => false, 'TrackClicks' => false];
    });
});

test('NOT-3: el error del proveedor no revela la dirección ni el contenido', function (): void {
    Http::fake(['*' => Http::response(['Error' => 'ana@cliente.pe is invalid'], 400)]);

    expect(fn () => emailManager('elasticemail')->email()->send('ana@cliente.pe', 'Asunto', 'Cuerpo'))
        ->toThrow(EmailProviderException::class, 'elasticemail_http_400');
});

test('RN-NOT-06: si el primer proveedor falla, el correo sale por el siguiente', function (): void {
    Http::fake(['api.elasticemail.com/*' => Http::response([], 503), 'api.postmarkapp.com/*' => Http::response(['ErrorCode' => 0, 'MessageID' => 'pm-1'])]);
    $email = emailManager('elasticemail,postmark')->email();

    expect($email)->toBeInstanceOf(FailoverEmailAdapter::class)
        ->and($email->send('ana@cliente.pe', 'Asunto', 'Cuerpo'))->toBe('pm-1')
        ->and($email->providerName())->toBe('postmark');
});

test('NOT-3: los avisos de Elastic Email se aceptan solo con firma válida y reciente', function (): void {
    $email = emailManager('elasticemail')->email();
    $payload = (string) json_encode(['status' => 'Error', 'category' => 'NoMailbox', 'messageid' => 'm-1', 'to' => 'ana@cliente.pe']);

    $events = $email->parseFeedback($payload, elasticHeaders($payload));
    expect($events)->toHaveCount(1)->and($events[0]->kind)->toBe('bounce')->and($events[0]->reason)->toBe('NoMailbox');

    expect(fn () => $email->parseFeedback($payload.' ', elasticHeaders($payload)))->toThrow(InvalidWebhookSignature::class)
        ->and(fn () => $email->parseFeedback($payload, elasticHeaders($payload, now()->subMinutes(10)->getTimestamp())))->toThrow(InvalidWebhookSignature::class)
        ->and(fn () => $email->parseFeedback($payload, [':path' => '/otra'] + elasticHeaders($payload)))->toThrow(InvalidWebhookSignature::class)
        ->and(fn () => $email->parseFeedback($payload, []))->toThrow(InvalidWebhookSignature::class);
});

test('NOT-3: un buzón lleno o una demora no invalidan la dirección; una queja sí', function (string $status, string $category, string $kind): void {
    $email = emailManager('elasticemail')->email();
    $payload = (string) json_encode(['Status' => $status, 'Category' => $category, 'MessageID' => 'm-2']);

    expect($email->parseFeedback($payload, elasticHeaders($payload))[0]->kind)->toBe($kind);
})->with([['Error', 'Throttled', 'soft_bounce'], ['Error', 'ConnectionProblem', 'soft_bounce'], ['AbuseReport', '', 'complaint'], ['Sent', '', 'delivered']]);

test('NOT-3: Postmark exige usuario y clave en su aviso', function (): void {
    $email = emailManager('postmark')->email();
    $payload = (string) json_encode(['RecordType' => 'Bounce', 'Type' => 'HardBounce', 'MessageID' => 'pm-1']);

    expect($email)->toBeInstanceOf(PostmarkEmailAdapter::class)
        ->and($email->parseFeedback($payload, ['authorization' => 'Basic '.base64_encode('gestiahr:pm-pass')])[0]->kind)->toBe('bounce')
        ->and(fn () => $email->parseFeedback($payload, ['authorization' => 'Basic '.base64_encode('gestiahr:mala')]))->toThrow(InvalidWebhookSignature::class);
});

test('NOT-3: el dominio propio se verifica cuando publicó SPF y DKIM de Elastic Email', function (): void {
    $email = emailManager('elasticemail');
    $email->setDnsAdapter(new class implements DnsPort
    {
        public function txtRecords(string $name): array
        {
            return match ($name) {
                'cliente.pe' => ['v=spf1 a mx include:_spf.elasticemail.com ~all'],
                'api._domainkey.cliente.pe' => ['k=rsa; t=s; p=MIGf'],
                default => [],
            };
        }

        public function providerName(): string
        {
            return 'test';
        }

        public function isFake(): bool
        {
            return true;
        }
    });

    expect($email->email())->toBeInstanceOf(ElasticEmailAdapter::class)
        ->and($email->email()->verifySender('rrhh@cliente.pe'))->toBe('verified')
        ->and($email->email()->verifySender('rrhh@otro.pe'))->toBe('pending');
});

test('NOT-3: el aviso se aplica en la organización que envió el correo, llegue por el dominio que llegue', function (): void {
    TenancyScope::set(EMAIL_TENANT, false);
    EmailReferences::remember('m-9');
    TenancyScope::clear(false);

    expect(EmailReferences::tenantOf('m-9'))->toBe(EMAIL_TENANT)
        ->and(EmailReferences::tenantOf('desconocido'))->toBeNull()
        ->and(class_exists(EmailFeedback::class))->toBeTrue();
});

test('WLB-3: el correo por SMTP sale como HTML y nunca muestra etiquetas en el texto', function (): void {
    $email = emailManager('smtp')->email();
    $email->send('ana@cliente.pe', 'Asunto', '<!doctype html><html><head><title>x</title></head><body><p>Hola &amp; bienvenida</p></body></html>');

    $message = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    expect($message->getHtmlBody())->toContain('<p>Hola &amp; bienvenida</p>')
        ->and($message->getTextBody())->toBe('Hola & bienvenida');
});

test('el cuerpo escapa el contenido y solo pone botón cuando hay un único enlace', function (): void {
    $one = EmailBody::from('Asunto', "Hola <b>Ana</b>\nhttps://a.test/x?a=1&b=2");
    $two = EmailBody::from('Asunto', 'https://a.test y https://b.test');

    expect($one->html)->toContain('&lt;b&gt;Ana&lt;/b&gt;')->toContain('display:inline-block')->toContain('href="https://a.test/x?a=1&amp;b=2"')
        ->and($two->html)->not->toContain('display:inline-block')
        ->and($one->text)->toContain('https://a.test/x?a=1&b=2');
});

test('un proveedor sin clave o desconocido se detecta al arrancar el envío', function (): void {
    $m = emailManager('elasticemail');
    config()->set('integrations.email.elasticemail.key', '');
    expect(fn () => $m->email())->toThrow(RuntimeException::class, 'Falta la clave')
        ->and(fn () => emailManager('inventado')->email())->toThrow(RuntimeException::class, 'desconocido');
});
