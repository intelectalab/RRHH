<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Modules\Performance\Application\OneOnOnes;
use App\Modules\Performance\Application\PerformanceAccess;
use App\Modules\Performance\Domain\OneOnOneCommitmentStateMachine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * FBK-1 · FBK-2 · Reuniones 1:1 (series, reuniones, temas, notas y compromisos). Solo el jefe y el colaborador de la
 * serie la ven; las notas privadas solo su autor (RN-FBK-01).
 */
final class OneOnOneController
{
    public function __construct(private readonly OneOnOnes $oneOnOnes, private readonly PerformanceAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $rows = $this->oneOnOnes->seriesList($this->access->userId($request));

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->access->userId($request);
        $input = $request->validate([
            'report_employment_id' => ['required', 'uuid', Rule::exists('employments', 'id')->whereNull('deleted_at')],
            'cadence' => ['required', Rule::in(OneOnOnes::CADENCES)],
            'cadence_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:180'],
            'first_meeting_at' => ['required', 'date', 'after_or_equal:today'],
        ]);
        $series = $this->oneOnOnes->create($user, $input);

        return response()->json(['data' => $this->oneOnOnes->presentSeries($series, $user, true)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $this->access->userId($request);

        return response()->json(['data' => $this->oneOnOnes->presentSeries($this->oneOnOnes->findSeries($id, $user), $user, true)]);
    }

    public function close(Request $request, string $id): JsonResponse
    {
        $user = $this->access->userId($request);
        $series = $this->oneOnOnes->findSeries($id, $user);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['data' => $this->oneOnOnes->presentSeries($this->oneOnOnes->close($series, (string) $input['reason']), $user, true)]);
    }

    public function meeting(Request $request, string $id): JsonResponse
    {
        $user = $this->access->userId($request);

        return response()->json(['data' => $this->oneOnOnes->presentMeeting($this->oneOnOnes->findMeeting($id, $user), $user)]);
    }

    public function addItem(Request $request, string $id): JsonResponse
    {
        $user = $this->access->userId($request);
        $meeting = $this->oneOnOnes->findMeeting($id, $user);
        $input = $request->validate([
            'kind' => ['required', Rule::in(['topic', 'note', 'commitment'])],
            'content' => ['required', 'string', 'min:2', 'max:4000'],
            'is_private' => ['sometimes', 'boolean'],
            'owner_employment_id' => ['sometimes', 'nullable', 'uuid'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        $item = $this->oneOnOnes->addItem($meeting, $user, $input);

        return response()->json(['data' => $this->oneOnOnes->presentItem($item, $user)], 201);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        $user = $this->access->userId($request);
        $meeting = $this->oneOnOnes->findMeeting($id, $user);
        $input = $request->validate(['shared_notes' => ['sometimes', 'nullable', 'string', 'max:8000']]);
        $meeting = $this->oneOnOnes->complete($meeting, $user, isset($input['shared_notes']) ? (string) $input['shared_notes'] : null);

        return response()->json(['data' => $this->oneOnOnes->presentMeeting($meeting, $user)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $user = $this->access->userId($request);
        $meeting = $this->oneOnOnes->findMeeting($id, $user);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['data' => $this->oneOnOnes->presentMeeting($this->oneOnOnes->cancel($meeting, (string) $input['reason']), $user)]);
    }

    public function completeItem(Request $request, string $id): JsonResponse
    {
        return $this->itemAction($request, $id, OneOnOneCommitmentStateMachine::COMPLETE);
    }

    public function dropItem(Request $request, string $id): JsonResponse
    {
        return $this->itemAction($request, $id, OneOnOneCommitmentStateMachine::DROP);
    }

    public function myCommitments(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->oneOnOnes->myCommitments($this->access->userId($request))]);
    }

    private function itemAction(Request $request, string $id, string $action): JsonResponse
    {
        $user = $this->access->userId($request);
        $item = $this->oneOnOnes->findItem($id, $user);

        return response()->json(['data' => $this->oneOnOnes->presentItem($this->oneOnOnes->transitionCommitment($item, $action), $user)]);
    }
}
