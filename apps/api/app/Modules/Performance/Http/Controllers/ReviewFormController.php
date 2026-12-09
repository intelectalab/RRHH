<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Modules\Performance\Application\ReviewForms;
use App\Shared\Permissions\DataScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DES-2 · Escalas de calificación y formularios de evaluación (biblioteca de formularios y escalas).
 */
final class ReviewFormController extends PerformanceController
{
    public function __construct(DataScope $scope, private readonly ReviewForms $forms)
    {
        parent::__construct($scope);
    }

    public function scales(Request $request): JsonResponse
    {
        return $this->many($this->forms->scales($this->str($request, 'status')));
    }

    public function scale(string $id): JsonResponse
    {
        return $this->one($this->forms->scale($id));
    }

    public function storeScale(Request $request): JsonResponse
    {
        return $this->one($this->forms->saveScale(null, $request->all()), 201);
    }

    public function updateScale(Request $request, string $id): JsonResponse
    {
        $this->forms->scale($id);

        return $this->one($this->forms->saveScale($id, $request->except(['status'])));
    }

    public function archiveScale(string $id): JsonResponse
    {
        return $this->one($this->forms->archiveScale($id));
    }

    public function templates(Request $request): JsonResponse
    {
        return $this->many($this->forms->templates($this->str($request, 'status')));
    }

    public function template(string $id): JsonResponse
    {
        return $this->one($this->forms->template($id));
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        return $this->one($this->forms->saveTemplate(null, $request->except(['status'])), 201);
    }

    public function updateTemplate(Request $request, string $id): JsonResponse
    {
        $this->forms->template($id);

        return $this->one($this->forms->saveTemplate($id, $request->except(['status'])));
    }

    public function publishTemplate(string $id): JsonResponse
    {
        return $this->one($this->forms->transitionTemplate($id, 'publish'));
    }

    public function archiveTemplate(string $id): JsonResponse
    {
        return $this->one($this->forms->transitionTemplate($id, 'archive'));
    }

    public function newVersion(string $id): JsonResponse
    {
        return $this->one($this->forms->newVersion($id), 201);
    }
}
