<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Application\Partners\PartnerEntry;
use App\Modules\Identity\Application\SessionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * EST-1 · POST /auth/partner/enter: canjea el enlace de un solo uso de la consola del estudio por una sesión.
 */
final class PartnerEntryController extends Controller
{
    public function __construct(private readonly PartnerEntry $entry) {}

    public function enter(Request $request, SessionManager $sessions): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'min:20', 'max:200']]);
        ['session' => $session, 'token' => $token] = $this->entry->enter((string) $data['token'], $request);

        $response = response()->json(['data' => ['expires_at' => $session->expires_at->toIso8601String()]]);
        foreach ($sessions->cookies($token, $session) as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }
}
