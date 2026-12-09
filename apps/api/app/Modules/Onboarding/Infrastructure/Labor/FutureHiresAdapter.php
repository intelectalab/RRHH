<?php

namespace App\Modules\Onboarding\Infrastructure\Labor;

use App\Modules\Onboarding\Application\PreboardingService;
use App\Shared\Labor\FutureHires;
use App\Shared\Security\BlindIndex;
use Illuminate\Support\Facades\DB;

/**
 * ENT-6 · El pre-ingreso que pide Reclutamiento es el mismo de ONB-1: mismas validaciones, enlace y auditoría. Si la
 * persona ya existe en la organización, la propuesta de alta la reutiliza (person_id) en vez de crear otra.
 */
final class FutureHiresAdapter implements FutureHires
{
    public function __construct(private readonly PreboardingService $preboarding) {}

    public function existingPerson(string $documentType, string $documentNumber): ?string
    {
        $id = DB::table('person_documents')->where('number_hash', BlindIndex::for('national_id', strtolower($documentType).':'.$documentNumber))
            ->whereNull('deleted_at')->value('person_id');

        return $id === null ? null : (string) $id;
    }

    public function startPreboarding(array $person, array $hire, ?string $userId, string $origin): array
    {
        $documents = [['code' => 'documento_identidad', 'title' => (string) trans('onboarding.preboarding.default_document')]];
        $result = $this->preboarding->invite($person, $hire, $documents, $userId, $origin);

        return ['process_id' => (string) $result['process']->id];
    }
}
