<?php

namespace App\Modules\Sst\Http\Controllers;

use App\Modules\Sst\Application\Committees;
use App\Modules\Sst\Application\Elections;
use App\Modules\Sst\Application\Meetings;
use App\Modules\Sst\Domain\ElectionStateMachine as E;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SST-7 · Comité o supervisor · SST-10 · proceso electoral · SST-11 · sesiones y libro de actas. Cada etapa y cada
 * paso de la sesión es una acción (regla 3).
 */
final class CommitteeController extends SstController
{
    public function __construct(private readonly Committees $committees, private readonly Meetings $meetings, private readonly Elections $elections) {}

    public function requirement(Request $request): JsonResponse
    {
        return $this->one($this->committees->requirement($request->query()));
    }

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->committees->list($this->filters($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->committees->show($id));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->committees->create($request->all(), $this->userId($request)), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->committees->update($id, $request->all()));
    }

    public function addMember(Request $request, string $id): JsonResponse
    {
        return $this->one($this->committees->addMember($id, $request->all()));
    }

    public function declareVacancy(Request $request, string $id): JsonResponse
    {
        return $this->one($this->committees->declareVacancy($id, $request->all()));
    }

    // ---- SST-11 · Sesiones

    public function meetings(Request $request): JsonResponse
    {
        return $this->many($this->meetings->list($this->filters($request), $this->userId($request)));
    }

    public function meeting(Request $request, string $id): JsonResponse
    {
        return $this->one($this->meetings->show($id, $this->userId($request)));
    }

    public function storeMeeting(Request $request): JsonResponse
    {
        return $this->one($this->meetings->create($request->all()), 201);
    }

    public function updateMeeting(Request $request, string $id): JsonResponse
    {
        return $this->one($this->meetings->update($id, $request->all()));
    }

    public function callMeeting(Request $request, string $id): JsonResponse
    {
        return $this->one($this->meetings->call($id));
    }

    public function recordSession(Request $request, string $id): JsonResponse
    {
        return $this->one($this->meetings->recordSession($id, $request->all()));
    }

    public function recordNoQuorum(Request $request, string $id): JsonResponse
    {
        return $this->one($this->meetings->recordNoQuorum($id, $request->all()));
    }

    public function draftMinutes(Request $request, string $id): JsonResponse
    {
        return $this->one($this->meetings->draftMinutes($id, $request->all()));
    }

    public function signMinutes(Request $request, string $id): JsonResponse
    {
        return $this->one($this->meetings->sign($id, $this->userId($request)));
    }

    public function cancelMeeting(Request $request, string $id): JsonResponse
    {
        return $this->one($this->meetings->cancel($id, $this->reason($request)));
    }

    // ---- SST-10 · Proceso electoral

    public function elections(Request $request): JsonResponse
    {
        return $this->many($this->elections->list($this->filters($request)));
    }

    public function election(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->show($id));
    }

    public function storeElection(Request $request): JsonResponse
    {
        return $this->one($this->elections->create($request->all(), $this->userId($request)), 201);
    }

    public function communicate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->advance($id, E::COMMUNICATE, $request->all(), $this->userId($request)));
    }

    public function call(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->advance($id, E::CALL, $request->all(), $this->userId($request)));
    }

    public function formBoard(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->formBoard($id, $request->all(), $this->userId($request)));
    }

    public function openNominations(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->advance($id, E::OPEN_NOMINATIONS, $request->all(), $this->userId($request)));
    }

    public function registerCandidate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->registerCandidate($id, $request->all()), 201);
    }

    public function publishCandidates(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->advance($id, E::PUBLISH_CANDIDATES, $request->all(), $this->userId($request)));
    }

    public function openVoting(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->openVoting($id, $this->userId($request)));
    }

    public function vote(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->vote($id, $request->all(), $this->userId($request)), 201);
    }

    public function count(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->count($id, $this->userId($request)));
    }

    public function proclaim(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->advance($id, E::PROCLAIM, $request->all(), $this->userId($request)));
    }

    public function install(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->install($id, $request->all(), $this->userId($request)));
    }

    public function annul(Request $request, string $id): JsonResponse
    {
        return $this->one($this->elections->annul($id, $this->reason($request), $this->userId($request)));
    }

    public function myElections(Request $request): JsonResponse
    {
        return $this->many($this->elections->mine($this->userId($request)));
    }
}
