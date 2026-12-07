<?php

namespace App\Shared\Integrations\Fake;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\LivenessPort;
use Illuminate\Support\Str;

/**
 * Adaptador falso de detección de vida: devuelve el puntaje configurado (por defecto, una persona presente) y
 * cuenta las llamadas para que las pruebas verifiquen cuándo se consulta al proveedor.
 */
final class FakeLivenessAdapter implements LivenessPort
{
    public int $calls = 0;

    public float $score = 0.97;

    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    public function check(string $imageBytes, string $mimeType): array
    {
        $start = hrtime(true);
        $this->calls++;
        $this->recorder?->record('fake_liveness', 'check', (hrtime(true) - $start) / 1e6, 'success', null, ['bytes' => strlen($imageBytes)]);

        return ['score' => $this->score, 'reference' => 'fake_liveness_'.Str::uuid()];
    }

    public function providerName(): string
    {
        return 'fake_liveness';
    }

    public function isFake(): bool
    {
        return true;
    }
}
