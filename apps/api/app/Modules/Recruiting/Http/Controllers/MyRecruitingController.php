<?php

namespace App\Modules\Recruiting\Http\Controllers;

use App\Modules\Recruiting\Application\InternalMobility;
use App\Shared\Exceptions\AyniException;
use App\Shared\SelfService\OwnEmployments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ATS-8 · Portal del colaborador: vacantes internas, postulación interna y referidos con su estado general.
 */
final class MyRecruitingController
{
    public function __construct(
        private readonly InternalMobility $mobility,
        private readonly OwnEmployments $own,
    ) {}

    public function jobs(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->mobility->internalJobs($this->employment($request))]);
    }

    public function apply(Request $request, string $requisitionId): JsonResponse
    {
        return response()->json(['data' => $this->mobility->applyInternal($this->employment($request), $this->userId($request), $requisitionId, $request->all())], 201);
    }

    public function referrals(Request $request): JsonResponse
    {
        $rows = $this->mobility->myReferrals($this->employment($request)['id']);

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function refer(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->mobility->refer($this->employment($request), $this->userId($request), $request->all())], 201);
    }

    /**
     * @return array{id: string, person_id: string, legal_entity_id: string}
     */
    private function employment(Request $request): array
    {
        $e = $this->own->pick($this->userId($request), $request->query('employment_id', $request->input('employment_id')));
        if ($e === null || $e['read_only']) {
            throw new AyniException('no_employment', 404, (string) trans('errors.not_found'));
        }

        return $e;
    }

    private function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
