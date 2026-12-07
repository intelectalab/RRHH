<?php

namespace App\Shared\Integrations\Fake;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\JobBoardPort;

/**
 * ATS-2 · Bolsa de empleo falsa: guarda en memoria las ofertas publicadas por bolsa. Idempotente por clave, como un
 * proveedor real; las pruebas consultan $live para comprobar qué está publicado.
 */
final class FakeJobBoardAdapter implements JobBoardPort
{
    /** @var array<string, array{board: string, title: string}> referencia => oferta publicada */
    public array $live = [];

    /** @var array<string, string> clave de idempotencia => referencia */
    private array $byKey = [];

    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    /** @return array<string, string> */
    public function boards(): array
    {
        return ['fake_board' => 'Bolsa de prueba', 'fake_campus' => 'Bolsa universitaria de prueba'];
    }

    public function publish(string $boardCode, string $idempotencyKey, array $posting): string
    {
        $start = hrtime(true);
        $ref = $this->byKey[$idempotencyKey] ?? 'fake_job_'.substr(hash('sha256', $idempotencyKey), 0, 12);
        $this->byKey[$idempotencyKey] = $ref;
        $this->live[$ref] = ['board' => $boardCode, 'title' => $posting['title']];
        $this->recorder?->record('fake_job_board', 'publish', (hrtime(true) - $start) / 1e6, 'success', null, []);

        return $ref;
    }

    public function withdraw(string $boardCode, string $externalReference): void
    {
        unset($this->live[$externalReference]);
        $this->recorder?->record('fake_job_board', 'withdraw', 0.0, 'success', null, []);
    }

    public function providerName(): string
    {
        return 'fake_job_board';
    }

    public function isFake(): bool
    {
        return true;
    }
}
