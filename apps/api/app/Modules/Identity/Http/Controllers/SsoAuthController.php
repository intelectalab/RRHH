<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Application\Mfa\MfaService;
use App\Modules\Identity\Application\SessionManager;
use App\Modules\Identity\Application\Sso\SingleSignOn;
use App\Shared\Exceptions\AyniException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** INT-5 · Ingreso por SSO desde la pantalla de inicio de sesión (sin sesión previa). */
final class SsoAuthController
{
    public function __construct(private readonly SingleSignOn $sso, private readonly SessionManager $sessions, private readonly MfaService $mfa) {}

    public function discover(Request $request): JsonResponse
    {
        $email = $request->input('email');
        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $message = (string) trans('integrations.sso.email_required');

            throw new AyniException('validation_failed', 422, $message, [['field' => 'email', 'rule' => 'email', 'message' => $message]]);
        }

        return response()->json(['data' => $this->sso->discover($email, $this->redirectUri($request))]);
    }

    public function callback(Request $request, string $connectionId): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $connectionId) === 1, 404);
        $user = $this->sso->callback($connectionId, $request->only(['code', 'state', 'SAMLResponse', 'RelayState']), $this->redirectUri($request));
        ['session' => $session, 'token' => $token] = $this->sessions->open($user, $request);
        $response = response()->json(['data' => [
            'user' => ['id' => $user->id, 'display_name' => $user->display_name, 'locale' => $user->locale, 'must_change_password' => false],
            'session' => ['id' => $session->id, 'expires_at' => $session->expires_at->toIso8601String()],
            'mfa_step' => $this->mfa->sessionStatus($user, $session),
        ]]);
        foreach ($this->sessions->cookies($token, $session) as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    private function redirectUri(Request $request): string
    {
        return $request->getSchemeAndHttpHost().'/ingresar/sso';
    }
}
