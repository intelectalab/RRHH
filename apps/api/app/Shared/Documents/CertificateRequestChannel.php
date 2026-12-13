<?php

namespace App\Shared\Documents;

use App\Shared\Exceptions\AyniException;

/**
 * WHA-3 · Contrato público para pedir y recibir constancias desde un canal de mensajería. Lo implementa el módulo de
 * constancias con el mismo servicio que el portal (tipos disponibles según permisos, emisión automática o aprobación).
 */
interface CertificateRequestChannel
{
    /**
     * Constancias emitidas del titular, de la más reciente a la más antigua.
     *
     * @param  list<string>  $employmentIds
     * @return list<array{id: string, kind: string, name: string, issued_at: string}>
     */
    public function issuedFor(array $employmentIds, int $limit = 3): array;

    /**
     * Pide una constancia como el titular en el portal.
     *
     * @return array{id: string, kind: string, status: string}
     *
     * @throws AyniException si el tipo no está disponible para el usuario
     */
    public function request(string $employmentId, string $kind, string $userId): array;

    /**
     * El titular abre su constancia emitida desde el canal.
     *
     * @return array{contents: string, name: string, mime: string}
     */
    public function openFor(string $certificateRequestId, string $userId): array;
}
