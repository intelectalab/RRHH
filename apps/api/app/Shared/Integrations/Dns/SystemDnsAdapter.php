<?php

namespace App\Shared\Integrations\Dns;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\DnsPort;

/**
 * WLB-2 · Resolución DNS del sistema operativo (sin proveedor externo ni SDK).
 */
final class SystemDnsAdapter implements DnsPort
{
    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    public function txtRecords(string $name): array
    {
        $start = hrtime(true);
        $records = @dns_get_record($name, DNS_TXT);
        $this->recorder?->record('system_dns', 'txt', (hrtime(true) - $start) / 1e6, $records === false ? 'failed' : 'success', null, []);
        if (! is_array($records)) {
            return [];
        }

        return array_map(fn (array $r): string => (string) ($r['txt'] ?? ''), array_values($records));
    }

    public function providerName(): string
    {
        return 'system';
    }

    public function isFake(): bool
    {
        return false;
    }
}
