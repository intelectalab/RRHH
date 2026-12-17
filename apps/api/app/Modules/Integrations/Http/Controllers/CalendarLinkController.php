<?php

namespace App\Modules\Integrations\Http\Controllers;

use App\Modules\Integrations\Application\CalendarLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** INT-6 · Calendario corporativo propio del usuario. */
final class CalendarLinkController
{
    public function __construct(private readonly CalendarLinks $links) {}

    public function index(Request $request): JsonResponse
    {
        $mine = $this->links->mine($this->userId($request));

        return response()->json(['data' => $mine['links'], 'meta' => ['available' => $mine['available'], 'total' => count($mine['links'])]]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->links->present($this->links->connect($this->userId($request), $request->all()))], 201);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->links->present($this->links->revoke($this->userId($request), $id))]);
    }

    private function userId(Request $request): string
    {
        $u = $request->user();
        abort_if($u === null, 401);

        return (string) $u->getAuthIdentifier();
    }
}
