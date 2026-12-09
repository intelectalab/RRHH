<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Modules\Learning\Application\Courses;
use App\Modules\Learning\Application\Enrollments;
use App\Modules\Learning\Application\LearningAccess;
use App\Modules\Learning\Application\LearningReports;
use App\Shared\Exceptions\AyniException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * LMS-2 · LMS-3 · LMS-6 · Portal del colaborador: mis cursos, cursar (avance por lección para retomar), rendir la
 * evaluación e inscribirse en el catálogo. Solo sobre las inscripciones propias (lo ajeno responde 404).
 */
final class MyLearningController
{
    public function __construct(
        private readonly Enrollments $enrollments,
        private readonly Courses $courses,
        private readonly LearningReports $reports,
        private readonly LearningAccess $access,
    ) {}

    public function courses(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reports->mine($this->access->userId($request))]);
    }

    public function enroll(Request $request, string $courseId): JsonResponse
    {
        $course = $this->courses->row($courseId);
        abort_unless($course->status === 'published', 404);
        $own = $this->access->ownEmployments($this->access->userId($request));
        if ($own === []) {
            throw new AyniException('validation_failed', 422, (string) trans('learning.enrollments.no_employment'));
        }
        $id = DB::transaction(fn (): ?string => $this->enrollments->enroll($courseId, $own[0], null, false, 'self_enrolled', $this->access->userId($request)));
        if ($id === null) {
            throw new AyniException('already_enrolled', 409, (string) trans('learning.enrollments.already_enrolled'));
        }

        return response()->json(['data' => $this->enrollments->detail($id)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->own($request, $id);

        return response()->json(['data' => $this->enrollments->detail($id)]);
    }

    public function start(Request $request, string $id): JsonResponse
    {
        $this->own($request, $id);
        $this->enrollments->start($id);

        return response()->json(['data' => $this->enrollments->detail($id)]);
    }

    public function progress(Request $request, string $id, string $lessonId): JsonResponse
    {
        $this->own($request, $id);
        $input = $request->validate(['seconds_spent' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:86400'],
            'position_seconds' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:864000'], 'completed' => ['sometimes', 'boolean']]);
        $this->enrollments->progress($id, $lessonId, $input, $this->access->userId($request));

        return response()->json(['data' => $this->enrollments->detail($id)]);
    }

    public function content(Request $request, string $id, string $lessonId): JsonResponse
    {
        $this->own($request, $id);

        return response()->json(['data' => $this->enrollments->content($id, $lessonId, $this->access->userId($request))]);
    }

    public function attempt(Request $request, string $id): JsonResponse
    {
        $this->own($request, $id);

        return response()->json(['data' => $this->enrollments->startAttempt($id)], 201);
    }

    public function submit(Request $request, string $id, string $attemptId): JsonResponse
    {
        $this->own($request, $id);
        $input = $request->validate(['answers' => ['present', 'array']]);

        return response()->json(['data' => $this->enrollments->submitAttempt($id, $attemptId, (array) $input['answers'], $this->access->userId($request))]);
    }

    private function own(Request $request, string $id): void
    {
        $e = $this->enrollments->row($id);
        abort_unless(in_array((string) $e->employment_id, $this->access->ownEmployments($this->access->userId($request)), true), 404);
    }
}
