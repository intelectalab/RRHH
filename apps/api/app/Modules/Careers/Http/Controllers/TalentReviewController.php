<?php

namespace App\Modules\Careers\Http\Controllers;

use App\Modules\Careers\Application\CareersAccess;
use App\Modules\Careers\Application\TalentReviews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CAR-6 · Matriz 9-box y cuestionarios de potencial · CAR-7 · Sesión de revisión de talento.
 */
final class TalentReviewController extends CareersController
{
    public function __construct(private readonly TalentReviews $reviews, private readonly CareersAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->reviews->list($this->filters($request), $this->userId($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('TalentReview', $this->reviews->show($id, $this->userId($request)), $request));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->sensitive('TalentReview', $this->reviews->create($request->all(), $this->userId($request)), $request), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('TalentReview', $this->reviews->update($id, $request->all(), $this->userId($request)), $request));
    }

    public function start(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('TalentReview', $this->reviews->start($id, $this->userId($request)), $request));
    }

    public function close(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('TalentReview', $this->reviews->close($id, $this->userId($request), $this->str($request, 'summary')), $request));
    }

    public function nineBox(Request $request, string $id): JsonResponse
    {
        $unit = $request->query('org_unit_id');

        return $this->one($this->reviews->nineBox($id, $this->userId($request), is_string($unit) && $unit !== '' ? $unit : null));
    }

    public function place(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reviews->place($id, $request->all(), $this->userId($request)), 201);
    }

    public function history(Request $request, string $id, string $employmentId): JsonResponse
    {
        return $this->many($this->reviews->history($id, $employmentId, $this->userId($request)));
    }

    public function addAgreement(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive('TalentReview', $this->reviews->addAgreement($id, $request->all(), $this->userId($request)), $request), 201);
    }

    public function questionnaires(Request $request): JsonResponse
    {
        return $this->many($this->reviews->questionnaires($this->access->has($this->userId($request), 'careers.talent_reviews.update')));
    }

    public function storeQuestionnaire(Request $request): JsonResponse
    {
        return $this->one($this->reviews->createQuestionnaire($request->all(), $this->userId($request)), 201);
    }

    public function updateQuestionnaire(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reviews->updateQuestionnaire($id, $request->all()));
    }

    public function archiveQuestionnaire(string $id): JsonResponse
    {
        return $this->one($this->reviews->archiveQuestionnaire($id));
    }
}
