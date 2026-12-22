<?php

namespace App\Shared\Integrations\Email;

use RuntimeException;

/** El proveedor de correo rechazó el envío. El mensaje no lleva direcciones ni contenido. */
final class EmailProviderException extends RuntimeException
{
    public function __construct(string $provider, public readonly int $status, ?string $code = null)
    {
        parent::__construct($provider.'_http_'.$status.($code === null ? '' : ': '.mb_substr($code, 0, 120)));
    }
}
