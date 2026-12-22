<?php

namespace App\Shared\Integrations\Email;

use App\Shared\Integrations\Ports\EmailPort;
use Throwable;

/**
 * NOT-3 · RN-NOT-06 · Varios proveedores en orden (EMAIL_PROVIDER=elasticemail,smtp): si el primero falla, el correo sale
 * por el siguiente. Si todos fallan, el error vuelve al outbox, que reintenta con espera creciente.
 */
final class FailoverEmailAdapter implements EmailPort
{
    private string $last;

    /** @param  non-empty-list<EmailPort>  $providers */
    public function __construct(private readonly array $providers)
    {
        $this->last = $providers[0]->providerName();
    }

    /** Proveedor que hizo el último envío (queda en el registro de la entrega). */
    public function providerName(): string
    {
        return $this->last;
    }

    public function isFake(): bool
    {
        return false;
    }

    public function send(string $to, string $subject, string $body, array $attachments = [], ?string $from = null): string
    {
        $error = null;
        foreach ($this->providers as $provider) {
            try {
                $id = $provider->send($to, $subject, $body, $attachments, $from);
                $this->last = $provider->providerName();

                return $id;
            } catch (Throwable $e) {
                $error ??= $e;
            }
        }

        throw $error;
    }

    public function verifySender(string $address): string
    {
        return $this->providers[0]->verifySender($address);
    }

    /** Cada proveedor reconoce solo los avisos que lleven su firma. */
    public function parseFeedback(string $payload, array $headers): array
    {
        foreach ($this->providers as $provider) {
            if ($provider instanceof SmtpEmailAdapter) {
                continue;
            }
            try {
                return $provider->parseFeedback($payload, $headers);
            } catch (InvalidWebhookSignature) {
                continue;
            }
        }

        throw new InvalidWebhookSignature('invalid_signature');
    }
}
