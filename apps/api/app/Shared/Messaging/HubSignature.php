<?php

namespace App\Shared\Messaging;

/**
 * WHA-1 · Firma de los webhooks entrantes: HMAC-SHA256 del cuerpo crudo con el secreto de la aplicación del
 * proveedor, en la forma «sha256=<hex>» (cabecera X-Hub-Signature-256 de WhatsApp Business). Se compara en tiempo
 * constante; sin secreto configurado ninguna firma es válida.
 */
final class HubSignature
{
    public const HEADER = 'X-Hub-Signature-256';

    public static function sign(string $rawBody, string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $rawBody, $secret);
    }

    public static function verify(string $rawBody, ?string $signature, string $secret): bool
    {
        if ($secret === '' || $signature === null || $signature === '') {
            return false;
        }

        return hash_equals(self::sign($rawBody, $secret), trim($signature));
    }
}
