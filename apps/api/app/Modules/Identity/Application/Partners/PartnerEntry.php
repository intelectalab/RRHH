<?php

namespace App\Modules\Identity\Application\Partners;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Infrastructure\Models\UserSession;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * EST-1 · Ingreso de una persona del estudio contable a la organización cliente con el enlace de un solo uso que
 * generó la consola del estudio. Abre una sesión de la cuenta delegada que vence sola (estudio.sesion_horas de la
 * organización cliente) y deja la auditoría marcada «partner» (RN-EST-06). Si la delegación ya se revocó, no entra.
 */
final class PartnerEntry
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ParameterResolver $parameters,
    ) {}

    /**
     * @return array{session: UserSession, token: string}
     */
    public function enter(string $entryToken, Request $request): array
    {
        TenancyScope::requireTenant();
        $row = DB::table('partner_sessions as s')->join('partner_access_grants as g', 'g.id', '=', 's.partner_access_grant_id')
            ->where('s.entry_token_hash', hash('sha256', $entryToken))
            ->where('s.status', 'pending')->whereNull('s.entry_used_at')->where('s.expires_at', '>', now())
            ->first(['s.id', 's.user_id', 's.expires_at', 'g.revoked_at', 'g.firm_name', 'g.id as grant_id']);
        if ($row === null || $row->revoked_at !== null) {
            throw new AyniException('partner_link_invalid', 422, (string) trans('identity.partner.link_invalid'));
        }
        /** @var User|null $user */
        $user = User::query()->find($row->user_id);
        if ($user === null || ! $user->canSignIn()) {
            throw new AyniException('partner_link_invalid', 422, (string) trans('identity.partner.link_invalid'));
        }

        $token = Str::random(64);
        $hours = (int) ($this->parameters->value('estudio.sesion_horas') ?? 8);
        $expires = now()->addHours(max(1, $hours));
        $session = DB::transaction(function () use ($row, $user, $token, $request, $expires): UserSession {
            $session = UserSession::create([
                'user_id' => $user->id,
                'session_hash' => hash('sha256', $token),
                'ip' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
                'last_seen_at' => now(),
                'device_label' => (string) trans('identity.partner.device_label', ['firm' => (string) $row->firm_name]),
                // La persona del estudio ya pasó el segundo factor en su propia organización.
                'mfa_passed' => true,
                'expires_at' => $expires,
            ]);
            DB::table('partner_sessions')->where('id', $row->id)->update([
                'status' => 'active', 'entry_used_at' => now(), 'entry_token_hash' => null, 'user_session_id' => $session->id,
                'expires_at' => $expires, 'updated_at' => now(),
            ]);
            Auth::guard('ayni')->setUser($user);
            $this->audit->record('partner.session_started', 'partner_access_grant', (string) $row->grant_id, null, [
                'user_id' => $user->id, 'expires_at' => $expires->toIso8601String(),
            ]);

            return $session;
        });

        return ['session' => $session, 'token' => $token];
    }
}
