<?php

namespace App\Shared\Integrations\Ports;

/**
 * INT-1 · RN-INT-01 · Puerto genérico de los conectores del catálogo (ERP y contabilidad, bancos, relojes, calendarios,
 * evaluaciones y cursos externos). El núcleo solo conoce este contrato: probar la conexión, leer registros de un recurso
 * y enviar registros con clave de idempotencia (RN-INT-02: reenviar la misma clave no repite el efecto en el proveedor).
 * Las credenciales llegan ya descifradas y el adaptador no debe escribirlas en logs (RN-INT-04).
 */
interface ConnectorPort
{
    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $credentials
     * @return array{ok: bool, message: string}
     */
    public function test(string $connectorCode, array $config, array $credentials): array;

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $credentials
     * @return array{records: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function pull(string $connectorCode, string $resource, array $config, array $credentials, ?string $cursor): array;

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $credentials
     * @param  list<array<string, mixed>>  $records  cada uno con su «key» propia
     * @return list<array{key: string, ok: bool, external_id: string|null, error: string|null}>
     */
    public function push(string $connectorCode, string $resource, array $config, array $credentials, array $records, string $idempotencyKey): array;

    public function providerName(): string;

    public function isFake(): bool;
}
