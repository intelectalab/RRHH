<?php

namespace App\Shared\Messaging;

/**
 * NOT-5 · Mensaje entrante normalizado (respuesta de un colaborador por SMS o WhatsApp).
 * WHA-1 a WHA-5 · Lo consume el autoservicio por WhatsApp (M-WHA), que expone el webhook: `to` es el número de la
 * empresa que recibió el mensaje y `kind` distingue el texto de una ubicación compartida (WHA-5, con su latitud y
 * longitud).
 */
final class InboundMessage
{
    public const KIND_TEXT = 'text';

    public const KIND_LOCATION = 'location';

    public function __construct(
        public readonly string $channel,
        public readonly string $from,
        public readonly string $body,
        public readonly string $providerMessageId,
        public readonly string $kind = self::KIND_TEXT,
        public readonly ?float $latitude = null,
        public readonly ?float $longitude = null,
        public readonly ?string $to = null,
    ) {}
}
