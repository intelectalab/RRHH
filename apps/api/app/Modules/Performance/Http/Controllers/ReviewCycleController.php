<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Modules\Performance\Application\PerformanceAccess;
use App\Modules\Performance\Application\ReviewCycles;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * DES-1 · Campañas de evaluación, su población y su avance. Los resultados de cada evaluado son campos sensibles:
 * sin performance.reviews.results.view no viajan (config/sensitive_fields.php) y su lectura queda registrada.
 */
final class ReviewCycleController extends PerformanceController
{
    public function __construct(
        DataScope $scope,
        private readonly ReviewCycles $cycles,
        private readonly PerformanceAccess $access,
        private readonly SensitiveFields $sensitive,
    ) {
        parent::__construct($scope);
    }

    public function index(Request $request): JsonResponse
    {
        $q = DB::table('performance_cycles')->whereNull('deleted_at');
        $allowed = $this->scope->legalEntityIds($this->userId($request), 'performance.cycles.view');
        if ($allowed !== null) {
            $q->where(fn ($w) => $w->whereNull('legal_entity_id')->orWhereIn('legal_entity_id', $allowed));
        }
        if (($s = $this->str($request, 'status')) !== null) {
            $q->where('status', $s);
        }
        if (($t = $this->str($request, 'q')) !== null) {
            $q->where('name', 'ilike', '%'.$t.'%');
        }

        return $this->many($q->orderByDesc('period_end')->orderBy('name')->limit(500)->get()->map(fn (\stdClass $c): array => $this->cycles->present($c))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $this->entityAllowed($request, $request->input('legal_entity_id'), 'performance.cycles.create');

        return $this->one($this->cycles->create($request->except(['status']), $this->userId($request)), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.cycles.view');

        return $this->one($this->cycles->show($id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.cycles.update');
        if ($request->has('legal_entity_id')) {
            $this->entityAllowed($request, $request->input('legal_entity_id'), 'performance.cycles.update');
        }

        return $this->one($this->cycles->update($id, $request->except(['status'])));
    }

    public function clone(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.cycles.create');

        return $this->one($this->cycles->clone($id, $request->except(['status']), $this->userId($request)), 201);
    }

    public function participants(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.cycles.view');
        $rows = $this->cycles->participants($id, $this->userId($request), $this->str($request, 'status'), $this->str($request, 'q'));

        return $this->many($this->sensitive->presentMany('ReviewCycleParticipant', $rows, $this->permissions($request), 'api'));
    }

    public function addParticipant(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.cycles.update');

        return $this->participantResponse($request, $this->cycles->addParticipant($id, $request->all(), $this->userId($request)), 201);
    }

    public function populate(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.cycles.update');

        return $this->one($this->cycles->populate($id));
    }

    public function launch(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'launch', 'performance.cycles.launch');
    }

    public function startCalibration(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'start-calibration', 'performance.cycles.start_calibration');
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'publish', 'performance.reviews.share');
    }

    public function close(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'close', 'performance.cycles.close');
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'cancel', 'performance.cycles.update');
    }

    public function remind(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.cycles.update');

        return $this->one($this->cycles->remind($id));
    }

    public function progress(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.cycles.view');

        return $this->one($this->cycles->progress($id, $this->userId($request)));
    }

    public function participant(Request $request, string $id): JsonResponse
    {
        $p = $this->cycles->participantRow($id);
        $user = $this->userId($request);
        abort_unless($this->access->isEvaluee($user, $p) || $this->access->isManagerOf($user, $p) || $this->access->inScope($user, 'performance.cycles.view', (string) $p->employment_id)
            || $this->access->seesResults($user, $p), 404);

        return $this->participantResponse($request, $this->cycles->presentParticipant($p));
    }

    public function exclude(Request $request, string $id): JsonResponse
    {
        $p = $this->administered($request, $id);
        $reason = $request->input('reason');

        return $this->participantResponse($request, $this->cycles->excludeParticipant((string) $p->id, is_string($reason) ? $reason : null));
    }

    public function include(Request $request, string $id): JsonResponse
    {
        $p = $this->administered($request, $id);

        return $this->participantResponse($request, $this->cycles->includeParticipant((string) $p->id));
    }

    private function administered(Request $request, string $id): \stdClass
    {
        $p = $this->cycles->participantRow($id);
        abort_unless($this->access->administers($this->userId($request), $p), 404);

        return $p;
    }

    private function act(Request $request, string $id, string $action, string $permission): JsonResponse
    {
        $this->cycleInScope($request, $id, $permission);

        return $this->one($this->cycles->transition($id, $action, $this->userId($request), $request->all()));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function participantResponse(Request $request, array $data, int $status = 200): JsonResponse
    {
        $person = DB::table('employments')->where('id', $data['employment_id'])->value('person_id');

        return $this->one($this->sensitive->present('ReviewCycleParticipant', $data, $this->permissions($request), 'api', $person === null ? null : (string) $person), $status);
    }

    private function entityAllowed(Request $request, mixed $entity, string $permission): void
    {
        if (is_string($entity) && preg_match('/^[0-9a-f-]{36}$/i', $entity) === 1) {
            $allowed = $this->scope->legalEntityIds($this->userId($request), $permission);
            abort_unless($allowed === null || in_array($entity, $allowed, true), 422);
        }
    }
}
