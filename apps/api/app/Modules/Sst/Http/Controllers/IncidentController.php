<?php

namespace App\Modules\Sst\Http\Controllers;

use App\Modules\Sst\Application\CorrectiveActions;
use App\Modules\Sst\Application\Incidents;
use App\Modules\Sst\Domain\CorrectiveActionStateMachine as A;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SST-1 · Incidentes, accidentes y enfermedades ocupacionales · SST-4 · medidas correctivas. Clasificar, descartar,
 * investigar, definir medidas, cerrar, iniciar, ejecutar, verificar y descartar son acciones (regla 3).
 */
final class IncidentController extends SstController
{
    public function __construct(private readonly Incidents $incidents, private readonly CorrectiveActions $actions) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->incidents->list($this->filters($request), false));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('SstIncident', $this->incidents->show($id, true), $request));
    }

    public function store(Request $request): JsonResponse
    {
        $row = $this->incidents->report($request->all(), $this->userId($request));

        return $this->one($this->strip($row), $row['created'] ? 201 : 200);
    }

    /** Reporte desde el portal o el celular (también anónimo, RN-SST-12). */
    public function report(Request $request): JsonResponse
    {
        $row = $this->incidents->report($request->all(), $this->userId($request));
        $out = ['id' => $row['id'], 'number' => $row['number'], 'status' => $row['status'], 'occurred_at' => $row['occurred_at'], 'is_anonymous_report' => $row['is_anonymous_report']];

        return $this->one($out, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->update($id, $request->all()));
    }

    public function classify(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->classify($id, $request->all(), $this->userId($request)));
    }

    public function dismiss(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->dismiss($id, $this->reason($request)));
    }

    public function investigate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->investigate($id, $request->all()));
    }

    public function investigation(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->recordInvestigation($id, $request->all()));
    }

    public function defineMeasures(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->defineMeasures($id, $request->all(), $this->userId($request)));
    }

    public function close(Request $request, string $id): JsonResponse
    {
        $notes = $request->input('closing_notes');

        return $this->one($this->incidents->close($id, is_string($notes) && trim($notes) !== '' ? trim($notes) : null));
    }

    public function authorityNotification(Request $request, string $id): JsonResponse
    {
        return $this->one($this->incidents->registerAuthorityNotification($id, $request->all()));
    }

    public function attach(Request $request, string $id): JsonResponse
    {
        $this->incidents->find($id);
        $caption = $request->input('caption');

        return $this->one($this->incidents->attachFile($id, $this->upload($request), is_string($caption) ? mb_substr($caption, 0, 300) : null), 201);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->incidents->delete($id, $this->reason($request));

        return $this->one(['id' => $id, 'deleted' => true]);
    }

    // ---- SST-4 · Medidas correctivas

    public function actions(Request $request): JsonResponse
    {
        return $this->many($this->actions->list($this->filters($request)));
    }

    public function action(Request $request, string $id): JsonResponse
    {
        return $this->one($this->actions->show($id));
    }

    public function storeAction(Request $request): JsonResponse
    {
        return $this->one($this->actions->create($request->all(), $this->userId($request)), 201);
    }

    public function updateAction(Request $request, string $id): JsonResponse
    {
        return $this->one($this->actions->update($id, $request->all()));
    }

    public function start(Request $request, string $id): JsonResponse
    {
        return $this->one($this->actions->act($id, A::START, $request->all(), $this->userId($request)));
    }

    public function execute(Request $request, string $id): JsonResponse
    {
        return $this->one($this->actions->act($id, A::EXECUTE, $request->all(), $this->userId($request)));
    }

    public function verify(Request $request, string $id): JsonResponse
    {
        return $this->one($this->actions->act($id, A::VERIFY, $request->all(), $this->userId($request)));
    }

    public function rejectVerification(Request $request, string $id): JsonResponse
    {
        return $this->one($this->actions->act($id, A::REJECT, $request->all(), $this->userId($request)));
    }

    public function discard(Request $request, string $id): JsonResponse
    {
        return $this->one($this->actions->act($id, A::DISCARD, $request->all(), $this->userId($request)));
    }

    public function evidence(Request $request, string $id): JsonResponse
    {
        $this->actions->find($id);

        return $this->one($this->actions->setEvidence($id, $this->upload($request)));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function strip(array $row): array
    {
        unset($row['created']);

        return $row;
    }
}
