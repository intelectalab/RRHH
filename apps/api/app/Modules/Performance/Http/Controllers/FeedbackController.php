<?php

namespace App\Modules\Performance\Http\Controllers;

use App\Modules\Performance\Application\ContinuousFeedback;
use App\Modules\Performance\Application\PerformanceAccess;
use App\Shared\Exceptions\AyniException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * FBK-3 · Feedback continuo y solicitudes de feedback (esquemas Feedback y FeedbackRequest). La visibilidad se aplica en
 * la consulta (RN-FBK-02); los indicadores de RRHH no traen contenido (RN-FBK-05).
 */
final class FeedbackController
{
    private const BOXES = ['received', 'given', 'team'];

    public function __construct(private readonly ContinuousFeedback $feedback, private readonly PerformanceAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.box' => ['sometimes', 'string']]);
        $box = (string) ($input['filter']['box'] ?? 'received');
        if (! in_array($box, self::BOXES, true)) {
            throw new AyniException('invalid_filter', 400, (string) trans('performance.feedback.invalid_box'));
        }
        $rows = $this->feedback->list($this->access->userId($request), $box);

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->access->userId($request);
        $input = $request->validate([
            'about_employment_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('employments', 'id')->whereNull('deleted_at')],
            'kind' => ['required', Rule::in(ContinuousFeedback::KINDS)],
            'content' => ['required', 'string', 'min:3', 'max:4000'],
            'visibility' => ['sometimes', Rule::in(ContinuousFeedback::VISIBILITIES)],
            'competency_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('competencies', 'id')->whereNull('deleted_at')],
            'goal_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('goals', 'id')],
            'is_anonymous' => ['sometimes', 'boolean'],
            'feedback_request_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $f = $this->feedback->give($user, array_filter($input, fn ($v): bool => $v !== null));

        return response()->json(['data' => $this->feedback->present($f, $user)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $this->access->userId($request);

        return response()->json(['data' => $this->feedback->present($this->feedback->find($id, $user), $user)]);
    }

    public function requests(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.box' => ['sometimes', 'string']]);
        $box = (string) ($input['filter']['box'] ?? 'received');
        if (! in_array($box, ['received', 'sent'], true)) {
            throw new AyniException('invalid_filter', 400, (string) trans('performance.feedback.invalid_box'));
        }
        $rows = $this->feedback->requests($this->access->userId($request), $box);

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function storeRequest(Request $request): JsonResponse
    {
        $user = $this->access->userId($request);
        $input = $request->validate([
            'asked_user_id' => ['required_without:asked_employment_id', 'nullable', 'uuid', Rule::exists('users', 'id')],
            // Desde el directorio se elige a la persona: su usuario se resuelve en el servidor.
            'asked_employment_id' => ['required_without:asked_user_id', 'nullable', 'uuid', Rule::exists('employments', 'id')->whereNull('deleted_at')],
            'about_employment_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('employments', 'id')->whereNull('deleted_at')],
            'question' => ['required', 'string', 'min:3', 'max:1000'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'competency_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('competencies', 'id')->whereNull('deleted_at')],
            'goal_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('goals', 'id')],
        ]);
        $r = $this->feedback->request($user, array_filter($input, fn ($v): bool => $v !== null));

        return response()->json(['data' => $this->feedback->presentRequest($r, $user)], 201);
    }

    public function decline(Request $request, string $id): JsonResponse
    {
        $user = $this->access->userId($request);
        $r = $this->feedback->findRequest($id, $user);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['data' => $this->feedback->presentRequest($this->feedback->decline($r, $user, (string) $input['reason']), $user)]);
    }

    public function usage(Request $request): JsonResponse
    {
        $input = $request->validate(['since' => ['sometimes', 'date_format:Y-m-d']]);
        $since = (string) ($input['since'] ?? CarbonImmutable::today()->subDays(90)->toDateString());

        return response()->json(['data' => $this->feedback->usage($this->access->userId($request), $since)]);
    }
}
