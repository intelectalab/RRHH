<?php

namespace App\Modules\Privacy\Http\Controllers;

use App\Modules\Privacy\Application\Consents;
use App\Modules\Privacy\Application\PersonalDataExport;
use App\Modules\Privacy\Application\PrivacyAccess;
use App\Modules\Privacy\Application\SubjectRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * PRI-1 · PRI-2 · PRI-7 · Portal del colaborador: mis consentimientos, mis solicitudes de derechos y la descarga de
 * mis datos en formato estructurado.
 */
final class MePrivacyController extends PrivacyBaseController
{
    public function __construct(
        private readonly Consents $consents,
        private readonly SubjectRequests $requests,
        private readonly PersonalDataExport $export,
    ) {}

    public function consents(Request $request): JsonResponse
    {
        return $this->one($this->consents->mine($this->userId($request)));
    }

    public function grant(Request $request): JsonResponse
    {
        return $this->one($this->consents->grantMine($this->userId($request), $request->all()), 201);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        return $this->one($this->consents->revokeMine($this->userId($request), $id, $this->reason($request)));
    }

    public function requests(Request $request): JsonResponse
    {
        return $this->many($this->requests->mine($this->userId($request)));
    }

    public function storeRequest(Request $request): JsonResponse
    {
        return $this->one($this->requests->createMine($this->userId($request), $request->all()), 201);
    }

    public function data(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        if ($person === null) {
            throw PrivacyAccess::invalid('person_id', (string) trans('privacy.errors.no_person'));
        }
        $data = $this->export->build((string) $person);
        DB::transaction(fn () => $this->export->logAccess((string) $person, $userId, 'download', 'Person', (string) $person));

        return $this->one($data);
    }
}
