<?php

namespace App\Modules\Grievances\Domain\Ports;

/**
 * DEN-8 · Puerto hacia la autoridad de trabajo para las comunicaciones del procedimiento de hostigamiento. Recibe solo
 * datos sin identidad (empresa, caso, fechas y medidas). Un adaptador con canal electrónico devuelve la referencia de
 * presentación; el de fábrica no tiene canal y devuelve null: la comunicación se presenta a mano y se da por cumplida
 * solo cuando se adjunta el cargo (regla 8: ningún módulo llama a un proveedor externo fuera de su adaptador).
 */
interface LaborAuthorityGateway
{
    /**
     * @param  array{communication_id: string, kind: string, legal_entity_id: string, due_on: string|null}  $communication
     * @return array{channel: string, reference: string}|null
     */
    public function submit(array $communication): ?array;
}
