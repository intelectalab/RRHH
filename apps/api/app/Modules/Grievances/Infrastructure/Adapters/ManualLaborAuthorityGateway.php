<?php

namespace App\Modules\Grievances\Infrastructure\Adapters;

use App\Modules\Grievances\Domain\Ports\LaborAuthorityGateway;

/**
 * Adaptador de fábrica (y de desarrollo y pruebas): no hay canal electrónico con la autoridad de trabajo, así que no
 * presenta nada; la comunicación queda pendiente hasta que se registre el cargo de la presentación manual.
 */
final class ManualLaborAuthorityGateway implements LaborAuthorityGateway
{
    /** @var list<array<string, mixed>> */
    public array $received = [];

    public function submit(array $communication): ?array
    {
        $this->received[] = $communication;

        return null;
    }
}
