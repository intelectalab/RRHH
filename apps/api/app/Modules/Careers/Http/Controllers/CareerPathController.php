<?php

namespace App\Modules\Careers\Http\Controllers;

use App\Modules\Careers\Application\CareerPaths;
use App\Modules\Careers\Application\CareersAccess;
use App\Modules\Careers\Domain\CareerPathStateMachine as M;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CAR-2 · Rutas de carrera · CAR-3 · Brechas frente al siguiente paso.
 */
final class CareerPathController extends CareersController
{
    public function __construct(private readonly CareerPaths $paths, private readonly CareersAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->paths->list($this->filters($request), $this->canManage($request)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->paths->show($id, $this->canManage($request)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->paths->create($request->all(), $this->userId($request)), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->paths->update($id, $request->all()));
    }

    public function archive(string $id): JsonResponse
    {
        return $this->one($this->paths->transition($id, M::ARCHIVE));
    }

    public function restore(string $id): JsonResponse
    {
        return $this->one($this->paths->transition($id, M::RESTORE));
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->one($this->paths->mine($this->userId($request)));
    }

    public function gaps(Request $request, string $employmentId): JsonResponse
    {
        $target = $request->query('target_job_profile_id');

        return $this->one($this->paths->gaps($employmentId, is_string($target) ? $target : null, $this->userId($request)));
    }

    private function canManage(Request $request): bool
    {
        return $this->access->has($this->userId($request), 'careers.paths.update');
    }
}
