<?php

namespace App\Shared\Integrations\Fake;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\DnsPort;

/**
 * DNS falso para desarrollo y pruebas: responde los registros TXT que se le cargan con publish().
 */
final class FakeDnsAdapter implements DnsPort
{
    /** @var array<string, list<string>> */
    private array $records = [];

    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    public function txtRecords(string $name): array
    {
        $this->recorder?->record('fake_dns', 'txt', 0.0, 'success', null, []);

        return $this->records[mb_strtolower($name)] ?? [];
    }

    /** Pruebas y desarrollo: publica un registro TXT. */
    public function publish(string $name, string $value): void
    {
        $this->records[mb_strtolower($name)][] = $value;
    }

    public function providerName(): string
    {
        return 'fake';
    }

    public function isFake(): bool
    {
        return true;
    }
}
