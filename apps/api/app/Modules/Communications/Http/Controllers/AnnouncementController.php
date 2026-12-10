<?php

namespace App\Modules\Communications\Http\Controllers;

use App\Modules\Communications\Application\Audience;
use App\Modules\Communications\Application\Posts;
use App\Shared\Exceptions\AyniException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CIN-1 · CIN-2 · CIN-3 · Publicaciones: gestión, revisión, publicación, muro, lectura y seguimiento.
 * Los estados cambian solo por acciones (regla 3); el segmento se resuelve en el servidor (regla 10).
 */
final class AnnouncementController extends CommunicationsController
{
    public function __construct(private readonly Posts $posts, private readonly Audience $audience) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->posts->list($this->userId($request), $this->filters($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->userId($request);
        if (! $this->posts->can($user, 'engagement.announcements.create')) {
            throw new AyniException('forbidden', 403, null, [], ['permission' => 'engagement.announcements.create']);
        }

        return $this->one($this->posts->create($request->all(), $user, false), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->show($id, $this->userId($request)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $this->userId($request);
        $post = $this->posts->find($id);
        if ((bool) $post->team_only && (string) $post->author_user_id === $user) {
            return $this->one($this->posts->update($id, $request->all(), $user, true));
        }

        return $this->one($this->posts->update($id, $request->all(), $user, false));
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->submit($id, $this->userId($request)));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->approve($id, $this->userId($request), $this->str($request, 'comment')));
    }

    public function returnToAuthor(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->returnToAuthor($id, $this->userId($request), (string) $this->str($request, 'reason')));
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->publish($id, $this->userId($request)));
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->archive($id, $this->userId($request), $this->str($request, 'reason')));
    }

    public function revise(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->revise($id, $this->userId($request)), 201);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->read($id, $this->userId($request)));
    }

    public function acknowledge(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->acknowledge($id, $this->userId($request), (string) ($this->str($request, 'via') ?? 'web')));
    }

    public function reads(Request $request, string $id): JsonResponse
    {
        $report = $this->posts->reads($id, $this->filters($request)['state'] ?? null);

        return response()->json(['data' => $report['items'], 'meta' => ['summary' => $report['summary'], 'total' => count($report['items']), 'page' => 1,
            'per_page' => max(1, count($report['items'])), 'next_cursor' => null]]);
    }

    public function remind(Request $request, string $id): JsonResponse
    {
        return $this->one(['sent' => $this->posts->remind($id, $this->userId($request))]);
    }

    public function registerAcknowledgement(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->registerAcknowledgement($id, (string) $this->str($request, 'employment_id'), (string) $this->str($request, 'via'), $this->userId($request)), 201);
    }

    public function preview(Request $request): JsonResponse
    {
        $user = $this->userId($request);
        if (! $this->posts->can($user, 'engagement.announcements.create') && ! $this->posts->can($user, 'engagement.announcements.create_for_team')) {
            throw new AyniException('forbidden', 403, null, [], ['permission' => 'engagement.announcements.create']);
        }
        if (! $this->posts->can($user, 'engagement.announcements.create')) {
            $rows = array_map(fn (string $e): array => ['manager_employment_id' => $e, 'include_subunits' => true], $this->audience->ownEmployments($user));

            return $this->one(['audience_size' => $this->audience->size(false, $rows), 'team_only' => true]);
        }
        $all = filter_var($request->input('audience_all', false), FILTER_VALIDATE_BOOL);

        return $this->one(['audience_size' => $this->audience->size($all, $this->audience->normalize($request->input('audience', []))), 'team_only' => false]);
    }

    public function teamIndex(Request $request): JsonResponse
    {
        return $this->many($this->posts->list($this->userId($request), $this->filters($request), true));
    }

    public function teamStore(Request $request): JsonResponse
    {
        return $this->one($this->posts->create($request->all(), $this->userId($request), true), 201);
    }

    public function teamUpdate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->posts->update($id, $request->all(), $this->userId($request), true));
    }

    public function feed(Request $request): JsonResponse
    {
        return $this->many($this->posts->feed($this->userId($request), $this->filters($request)));
    }
}
