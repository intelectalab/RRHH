<?php

namespace App\Modules\Grievances\Http\Controllers;

use App\Modules\Grievances\Application\ComplaintCases;
use App\Modules\Grievances\Application\GrievanceSettings;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * DEN-4 a DEN-8 · Casos de denuncia para receptores e investigadores asignados. Quien no lo es recibe 404 (RN-DEN-03);
 * el contenido y la identidad viajan solo con su permiso por campo (regla 6) y cada lectura queda registrada.
 */
final class GrievanceController extends GrievancesBaseController
{
    private const SCHEMA = 'Grievance';

    public function __construct(private readonly ComplaintCases $cases, private readonly GrievanceSettings $settings, private readonly SensitiveFields $sensitive) {}

    public function index(Request $request): JsonResponse
    {
        $rows = $this->cases->list($this->userId($request), $this->permissions($request), $this->filters($request));

        return $this->many($this->sensitive->presentMany(self::SCHEMA, $rows, $this->permissions($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->show($id, $this->userId($request), $this->permissions($request)));
    }

    public function action(Request $request, string $id, string $action): JsonResponse
    {
        $u = $this->userId($request);
        $p = $this->permissions($request);
        $b = $this->body($request);
        $data = match ($action) {
            'admit' => $this->cases->admit($id, $u, $p, $b),
            'dismiss' => $this->cases->dismiss($id, $u, $p, $b),
            'assign' => $this->cases->assign($id, $u, $p, $b),
            'add-protection-measure' => $this->cases->addProtectionMeasure($id, $u, $p, $b),
            'offer-care' => $this->cases->offerCare($id, $u, $p, $b),
            'refer-to-committee' => $this->cases->referToCommittee($id, $u, $p),
            'start-investigation' => $this->cases->startInvestigation($id, $u, $p),
            'issue-report' => $this->cases->issueReport($id, $u, $p, $b),
            'decide' => $this->cases->decide($id, $u, $p, $b),
            'resolve' => $this->cases->resolve($id, $u, $p, $b),
            'close' => $this->cases->close($id, $u, $p),
            default => abort(404),
        };

        return $this->present($request, $data);
    }

    public function involvedPeople(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->addInvolved($id, $this->userId($request), $this->permissions($request), $this->body($request)), 201);
    }

    public function proceedings(Request $request, string $id): JsonResponse
    {
        return $this->present($request, $this->cases->addProceeding($id, $this->userId($request), $this->permissions($request), $this->body($request), $this->upload($request)), 201);
    }

    public function messages(Request $request, string $id): JsonResponse
    {
        return $this->many($this->cases->messages($id, $this->userId($request), $this->permissions($request)));
    }

    public function sendMessage(Request $request, string $id): JsonResponse
    {
        return $this->one($this->cases->sendMessage($id, $this->userId($request), $this->permissions($request), $this->body($request)), 201);
    }

    public function attachment(Request $request, string $id, string $attachment_id): Response
    {
        return $this->file($this->cases->attachment($id, $attachment_id, $this->userId($request), $this->permissions($request)));
    }

    public function implementMeasure(Request $request, string $id, string $measure_id): JsonResponse
    {
        return $this->present($request, $this->cases->implementMeasure($id, $measure_id, $this->userId($request), $this->permissions($request), $this->body($request)));
    }

    public function ledger(Request $request, string $id): JsonResponse
    {
        return $this->one($this->cases->ledgerOf($id, $this->userId($request), $this->permissions($request)));
    }

    public function communicationDocument(Request $request, string $id, string $communication_id): Response
    {
        return $this->file($this->cases->communicationDocument($id, $communication_id, $this->userId($request), $this->permissions($request)));
    }

    public function registerCommunication(Request $request, string $id, string $communication_id): JsonResponse
    {
        return $this->present($request, $this->cases->registerCommunication($id, $communication_id, $this->userId($request), $this->permissions($request), $this->body($request), $this->upload($request)));
    }

    public function statistics(Request $request): JsonResponse
    {
        $year = $request->query('year');

        return $this->one($this->settings->statistics(is_string($year) ? $year : null));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function present(Request $request, array $data, int $status = 200): JsonResponse
    {
        return $this->one($this->sensitive->present(self::SCHEMA, $data, $this->permissions($request)), $status);
    }
}
