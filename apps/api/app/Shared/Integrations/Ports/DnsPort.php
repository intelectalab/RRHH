<?php

namespace App\Shared\Integrations\Ports;

/**
 * WLB-2 · Consulta de registros DNS para comprobar la propiedad de un dominio propio (registro TXT con el código de
 * verificación de la organización).
 */
interface DnsPort
{
    /** @return list<string> valores de los registros TXT del nombre */
    public function txtRecords(string $name): array;

    public function providerName(): string;

    public function isFake(): bool;
}
