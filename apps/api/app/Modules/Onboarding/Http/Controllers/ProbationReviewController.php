<?php

namespace App\Modules\Onboarding\Http\Controllers;

use App\Modules\Onboarding\Application\ProbationService;
use App\Modules\Onboarding\Infrastructure\Models\ProbationReview;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ONB-6 · Evaluación del periodo de prueba (esquema ProbationReview).
 *
 * - El jefe ve las evaluaciones de su equipo y envía la suya; RRHH (onboarding.processes.view) ve las de su alcance.
 * - Decidir y cancelar son de RRHH (onboarding.processes.complete) dentro de su alcance; la decisión guarda su autor.
 * - Los estados cambian solo por acciones (regla 3).
 */
final class ProbationReviewController
{
    private const STATUSES = ['pending', 'submitted', 'decided', 'cancelled'];

    public function __construct(private readonly ProbationService $probation) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.status' => ['sometimes', 'string', 'max:80']]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, self::STATUSES) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('onboarding.processes.invalid_filter'));
        }
        $user = $this->userId($request);

        return response()->json(['data' => $this->probation->list($user, $this->can($request, ProbationService::VIEW), $statuses)]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $this->userId($request);
        $review = $this->probation->find($id, $user, $this->can($request, ProbationService::VIEW));

        return response()->json(['data' => $this->probation->present($review, $user, $this->can($request, ProbationService::MANAGE), true)]);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $user = $this->userId($request);
        $review = $this->probation->find($id, $user, $this->can($request, ProbationService::VIEW));
        $input = $request->validate([
            'answers' => ['sometimes', 'array', 'max:200'],
            'recommendation' => ['required', Rule::in(['confirm', 'terminate'])],
            'comment' => ['required', 'string', 'min:3', 'max:4000'],
        ]);
        $review = $this->probation->submit($review, $user, $input);

        return response()->json(['data' => $this->probation->present($review, $user, $this->can($request, ProbationService::MANAGE), true)]);
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        $user = $this->userId($request);
        $review = $this->hrReview($request, $id);
        $input = $request->validate([
            'decision' => ['required', Rule::in(['confirm', 'terminate'])],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        $review = $this->probation->decide($review, $user, (string) $input['decision'], (string) $input['reason']);

        return response()->json(['data' => $this->probation->present($review, $user, true, true)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $user = $this->userId($request);
        $review = $this->hrReview($request, $id);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        $review = $this->probation->cancel($review, (string) $input['reason']);

        return response()->json(['data' => $this->probation->present($review, $user, true, true)]);
    }

    private function hrReview(Request $request, string $id): ProbationReview
    {
        $user = $this->userId($request);
        $review = $this->probation->find($id, $user, $this->can($request, ProbationService::VIEW));
        if (! $this->probation->isHr($user, $this->can($request, ProbationService::MANAGE), $review)) {
            throw new AyniException('forbidden', 403, (string) trans('onboarding.probation.only_hr'));
        }

        return $review;
    }

    private function can(Request $request, string $permission): bool
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions && $p->has($permission);
    }

    private function userId(Request $request): string
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return (string) $user->getAuthIdentifier();
    }
}
