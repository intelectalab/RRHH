<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Modules\Performance\Application\Calibration;
use App\Modules\Performance\Application\PerformanceAccess;
use App\Modules\Performance\Application\ReviewCycles;
use App\Modules\Performance\Application\ReviewerNetwork;
use App\Modules\Performance\Application\ReviewResults;
use App\Modules\Performance\Application\Reviews;
use App\Shared\Permissions\DataScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DES-3 a DES-6 · Evaluaciones (responder, enviar, reabrir), red de evaluadores, calibración y resultados.
 */
final class ReviewController extends PerformanceController
{
    public function __construct(
        DataScope $scope,
        private readonly Reviews $reviews,
        private readonly ReviewerNetwork $network,
        private readonly ReviewCycles $cycles,
        private readonly ReviewResults $results,
        private readonly Calibration $calibration,
        private readonly PerformanceAccess $access,
    ) {
        parent::__construct($scope);
    }

    // ---------------------------------------------------------------- DES-4

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->reviews->list($this->userId($request), $this->str($request, 'cycle_id') ?? $this->str($request, 'filter[cycle_id]'),
            $this->str($request, 'status')));
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->one($this->reviews->mine($this->userId($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reviews->show($id, $this->userId($request)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reviews->save($id, $request->only(['answers', 'overall_comment']), $this->userId($request)));
    }

    public function start(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reviews->transition($id, 'start', $this->userId($request), $request->all()));
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reviews->transition($id, 'submit', $this->userId($request), $request->all()));
    }

    public function reopen(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reviews->transition($id, 'reopen', $this->userId($request), $request->all()));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reviews->transition($id, 'cancel', $this->userId($request), $request->all()));
    }

    // ---------------------------------------------------------------- DES-3

    public function network(Request $request, string $id): JsonResponse
    {
        $p = $this->participantVisible($request, $id);

        return $this->one($this->network->network($p, $this->userId($request)));
    }

    public function addReviewer(Request $request, string $id): JsonResponse
    {
        $p = $this->participantVisible($request, $id);

        return $this->one($this->network->add($p, $request->all(), $this->userId($request)), 201);
    }

    public function approveNomination(Request $request, string $id): JsonResponse
    {
        $this->reviewVisible($request, $id);

        return $this->one($this->network->decide($id, true, $this->userId($request)));
    }

    public function rejectNomination(Request $request, string $id): JsonResponse
    {
        $this->reviewVisible($request, $id);
        $reason = $request->input('reason');

        return $this->one($this->network->decide($id, false, $this->userId($request), is_string($reason) ? $reason : null));
    }

    // ---------------------------------------------------------------- DES-5

    public function sessions(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.reviews.calibrate');

        return $this->many($this->calibration->sessions($id));
    }

    public function createSession(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.reviews.calibrate');

        return $this->one($this->calibration->create($this->cycles->find($id), $request->all(), $this->userId($request)), 201);
    }

    public function session(Request $request, string $id): JsonResponse
    {
        $this->sessionInScope($request, $id);

        return $this->one($this->calibration->show($id, $this->userId($request)));
    }

    public function adjust(Request $request, string $id): JsonResponse
    {
        $this->sessionInScope($request, $id);

        return $this->one($this->calibration->adjust($id, $request->all(), $this->userId($request)), 201);
    }

    public function closeSession(Request $request, string $id): JsonResponse
    {
        $this->sessionInScope($request, $id);

        return $this->one($this->calibration->close($id, $this->userId($request)));
    }

    public function distribution(Request $request, string $id): JsonResponse
    {
        $this->cycleInScope($request, $id, 'performance.reviews.results.view');

        return $this->one($this->calibration->distribution($id, (string) ($this->str($request, 'group_by') ?? 'org_unit'), $this->userId($request)));
    }

    // ---------------------------------------------------------------- DES-6

    public function results(Request $request, string $id): JsonResponse
    {
        return $this->one($this->results->results($this->cycles->participantRow($id), $this->userId($request)));
    }

    public function feedbackMeeting(Request $request, string $id): JsonResponse
    {
        $p = $this->cycles->participantRow($id);
        $this->results->feedbackMeeting($p, $request->all(), $this->userId($request));

        return $this->one($this->cycles->participant($id));
    }

    public function acknowledge(Request $request, string $id): JsonResponse
    {
        $p = $this->cycles->participantRow($id);
        $this->results->acknowledge($p, $request->all(), $this->userId($request));

        return $this->one($this->results->view($this->cycles->participantRow($id)));
    }

    public function employmentResults(Request $request, string $employmentId): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $employmentId) === 1, 404);

        return $this->many($this->results->forEmployment($employmentId, $this->userId($request)));
    }

    // ---------------------------------------------------------------- Internos

    private function participantVisible(Request $request, string $id): \stdClass
    {
        $p = $this->cycles->participantRow($id);
        $u = $this->userId($request);
        abort_unless($this->access->isEvaluee($u, $p) || $this->access->isManagerOf($u, $p) || $this->access->administers($u, $p), 404);

        return $p;
    }

    private function reviewVisible(Request $request, string $id): void
    {
        $r = $this->reviews->find($id);
        $p = $this->cycles->participantRow((string) $r->performance_cycle_participant_id);
        $u = $this->userId($request);
        abort_unless($this->access->isManagerOf($u, $p) || $this->access->administers($u, $p), 404);
    }

    private function sessionInScope(Request $request, string $id): void
    {
        $s = $this->calibration->find($id);
        $this->cycleInScope($request, (string) $s->performance_cycle_id, 'performance.reviews.calibrate');
    }
}
