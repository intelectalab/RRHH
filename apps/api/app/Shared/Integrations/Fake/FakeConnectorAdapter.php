<?php

namespace App\Shared\Integrations\Fake;

use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use App\Shared\Integrations\Ports\ConnectorPort;
use RuntimeException;

/**
 * INT-1 · RN-INT-05 · Conector falso para desarrollo y pruebas, válido para todo el catálogo: no llama a nadie.
 *
 * - push guarda lo enviado por clave de idempotencia: reenviar la misma clave devuelve el mismo resultado y no cuenta
 *   un efecto nuevo (effects()).
 * - pull devuelve lo sembrado con seed() o, si no, lo que el proveedor «respondería» a lo enviado: resultado del pago
 *   por abono, resultado de las evaluaciones pedidas, cursos completados que se marcaron con complete().
 * - failNext() hace fallar las siguientes llamadas (proveedor caído) y reject() rechaza un registro con su motivo.
 * - Una credencial con el valor «invalid» hace fallar la prueba de conexión.
 */
final class FakeConnectorAdapter implements ConnectorPort
{
    /** @var array<string, list<array{key: string, ok: bool, external_id: string|null, error: string|null}>> */
    private array $sent = [];

    /** @var array<string, list<array<string, mixed>>> registros enviados por recurso */
    private array $pushedRecords = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $seeded = [];

    /** @var array<string, string> clave de registro => motivo de rechazo */
    private array $rejections = [];

    /** @var array<string, array<string, mixed>> referencia externa de la inscripción => finalización */
    private array $completions = [];

    private int $failures = 0;

    private int $effects = 0;

    public function __construct(private readonly ?IntegrationCallRecorder $recorder = null) {}

    public function failNext(int $times = 1): void
    {
        $this->failures = $times;
    }

    /** @param  list<array<string, mixed>>  $records */
    public function seed(string $resource, array $records): void
    {
        $this->seeded[$resource] = $records;
    }

    public function reject(string $key, string $reason): void
    {
        $this->rejections[$key] = $reason;
    }

    /** @param  array<string, mixed>  $data */
    public function complete(string $externalEnrollmentId, array $data = []): void
    {
        $this->completions[$externalEnrollmentId] = $data;
    }

    public function effects(): int
    {
        return $this->effects;
    }

    /** @return list<array<string, mixed>> */
    public function pushed(string $resource): array
    {
        return $this->pushedRecords[$resource] ?? [];
    }

    public function test(string $connectorCode, array $config, array $credentials): array
    {
        $this->maybeFail($connectorCode, 'test');
        $ok = ! in_array('invalid', $credentials, true);
        $this->recorder?->record('fake_connector', 'test', 0.0, $ok ? 'success' : 'failed', null, ['connector' => $connectorCode]);

        return ['ok' => $ok, 'message' => $ok ? 'ok' : 'credenciales rechazadas por el proveedor'];
    }

    public function pull(string $connectorCode, string $resource, array $config, array $credentials, ?string $cursor): array
    {
        $this->maybeFail($connectorCode, 'pull:'.$resource);
        $this->recorder?->record('fake_connector', 'pull', 0.0, 'success', null, ['connector' => $connectorCode, 'resource' => $resource]);
        if (isset($this->seeded[$resource])) {
            $records = $this->seeded[$resource];
            // Las marcas sembradas se entregan una vez por cursor: el siguiente pull empieza después (el reloj reenvía si se le pide).
            if ($resource === 'punches') {
                $records = $cursor === 'end' ? [] : $records;

                return ['records' => $records, 'next_cursor' => 'end'];
            }

            return ['records' => $records, 'next_cursor' => null];
        }

        return ['records' => match ($resource) {
            'accounts' => [['code' => '6211', 'name' => 'Sueldos y salarios', 'kind' => 'expense'], ['code' => '4111', 'name' => 'Sueldos por pagar', 'kind' => 'liability']],
            'payment_results' => $this->paymentResults(),
            'assessment_results' => $this->assessmentResults(),
            'course_completions' => $this->courseCompletions(),
            'directory' => [],
            default => [],
        }, 'next_cursor' => null];
    }

    public function push(string $connectorCode, string $resource, array $config, array $credentials, array $records, string $idempotencyKey): array
    {
        $this->maybeFail($connectorCode, 'push:'.$resource);
        if (isset($this->sent[$idempotencyKey])) {
            return $this->sent[$idempotencyKey];
        }
        $this->effects++;
        $results = [];
        foreach ($records as $r) {
            $key = (string) ($r['key'] ?? '');
            $reason = $this->rejections[$key] ?? null;
            $results[] = ['key' => $key, 'ok' => $reason === null, 'external_id' => $reason === null ? 'EXT-'.strtoupper(substr(hash('sha256', $resource.'|'.$key), 0, 10)) : null, 'error' => $reason];
            $this->pushedRecords[$resource][] = $r;
        }
        $this->recorder?->record('fake_connector', 'push', 0.0, 'success', null, ['connector' => $connectorCode, 'resource' => $resource, 'records' => count($records)]);

        return $this->sent[$idempotencyKey] = $results;
    }

    public function providerName(): string
    {
        return 'fake_connector';
    }

    public function isFake(): bool
    {
        return true;
    }

    private function maybeFail(string $connector, string $operation): void
    {
        if ($this->failures > 0) {
            $this->failures--;
            $this->recorder?->record('fake_connector', $operation, 0.0, 'failed', 'proveedor no disponible', ['connector' => $connector]);

            throw new RuntimeException('El proveedor no respondió (simulado).');
        }
    }

    /** @return list<array<string, mixed>> */
    private function paymentResults(): array
    {
        $out = [];
        foreach ($this->pushedRecords['payment_batches'] ?? [] as $batch) {
            foreach ((array) ($batch['items'] ?? []) as $item) {
                $key = (string) ($item['key'] ?? '');
                $reason = $this->rejections[$key] ?? null;
                $out[] = ['batch_key' => (string) $batch['key'], 'key' => $key, 'status' => $reason === null ? 'paid' : 'rejected', 'reason' => $reason,
                    'reference' => 'OP-'.strtoupper(substr(hash('sha256', $key), 0, 8))];
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function assessmentResults(): array
    {
        $out = [];
        foreach ($this->pushedRecords['assessment_requests'] ?? [] as $r) {
            $kind = (string) ($r['kind'] ?? 'other');
            $out[] = ['key' => (string) $r['key'], 'status' => 'completed', 'score' => $kind === 'psychometric' ? 78 : null,
                'summary' => $kind === 'psychometric' ? 'Perfil compatible con el puesto' : 'Sin observaciones', 'completed_at' => now()->toIso8601String()];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function courseCompletions(): array
    {
        $out = [];
        foreach ($this->completions as $external => $data) {
            $out[] = ['external_id' => $external, 'status' => 'completed', 'score' => $data['score'] ?? null, 'completed_at' => $data['completed_at'] ?? now()->toIso8601String()];
        }

        return $out;
    }
}
