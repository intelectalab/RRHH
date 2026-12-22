<?php

namespace App\Shared\Integrations\WhatsApp;

use RuntimeException;

/** Meta rechazó la petición. El mensaje lleva solo códigos: nunca el número, el texto ni el token. */
final class MetaApiException extends RuntimeException
{
    public function __construct(public readonly int $httpStatus, public readonly ?int $metaCode = null)
    {
        parent::__construct('meta_http_'.$httpStatus.($metaCode === null ? '' : '_code_'.$metaCode));
    }
}
