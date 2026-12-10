<?php

namespace App\Modules\Communications\Http\Controllers;

use App\Modules\Communications\Application\CompanyEvents;
use App\Modules\Communications\Application\Posts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CIN-4 · Eventos de RRHH: consulta del segmento, inscripción con cupo y cierre, asistencia y cancelación.
 */
final class CompanyEventController extends CommunicationsController
{
    public function __construct(private readonly CompanyEvents $events, private readonly Posts $posts) {}

    private function manager(Request $request): bool
    {
        return $this->posts->can($this->userId($request), 'engagement.announcements.manage_events');
    }

    public function index(Request $request): JsonResponse
    {
        $f = $this->filters($request);

        return $this->many($this->events->list($this->userId($request), $this->manager($request), $f['from'] ?? null, $f['to'] ?? null));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->events->show($id, $this->userId($request), $this->manager($request)));
    }

    public function register(Request $request, string $id): JsonResponse
    {
        return $this->one($this->events->register($id, $this->userId($request)));
    }

    public function cancelRegistration(Request $request, string $id): JsonResponse
    {
        return $this->one($this->events->cancelRegistration($id, $this->userId($request)));
    }

    public function registrations(Request $request, string $id): JsonResponse
    {
        return $this->many($this->events->registrations($id, $this->userId($request)));
    }

    public function attendance(Request $request, string $id): JsonResponse
    {
        return $this->many($this->events->attendance($id, $request->input('items'), $this->userId($request)));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->one($this->events->cancel($id, $this->userId($request), (string) $this->str($request, 'reason')));
    }
}
