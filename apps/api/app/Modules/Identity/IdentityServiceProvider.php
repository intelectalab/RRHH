<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Application\ApiTokens\ApiTokenService;
use App\Modules\Identity\Application\FormerEmployeeAccessService;
use App\Modules\Identity\Application\Partners\DelegatedAccountsService;
use App\Modules\Identity\Application\SessionManager;
use App\Modules\Identity\Application\Support\SupportAccess;
use App\Modules\Identity\Infrastructure\Exports\UsersExportSource;
use App\Modules\Identity\Infrastructure\Provisioning\InviteFirstAdmin;
use App\Modules\Identity\Infrastructure\Search\RoleSearchSource;
use App\Modules\Identity\Infrastructure\Search\UserSearchSource;
use App\Modules\Identity\Infrastructure\Security\MessageStepUpCodes;
use App\Modules\Identity\Infrastructure\Setup\RolesPackComponent;
use App\Modules\Identity\Infrastructure\Subscribers\SendInvitation;
use App\Modules\Identity\Infrastructure\Subscribers\SendMessageCode;
use App\Modules\Identity\Infrastructure\Subscribers\SendPasswordResetLink;
use App\Modules\Identity\Infrastructure\Trash\RoleTrashSource;
use App\Modules\Identity\Infrastructure\Usage\AdminsUsageSource;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Identity\ApiTokenContext;
use App\Shared\Identity\ApiTokenIssuer;
use App\Shared\Identity\DelegatedAccounts;
use App\Shared\Identity\FormerEmployeeAccess;
use App\Shared\Outbox\OutboxService;
use App\Shared\Search\SearchRegistry;
use App\Shared\Security\StepUpCodes;
use App\Shared\Security\SupportContext;
use App\Shared\Setup\CountryPackRegistry;
use App\Shared\Tenancy\Provisioning\ProvisioningRegistry;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Trash\TrashRegistry;
use App\Shared\Usage\ApiRateLimits;
use App\Shared\Usage\UsageRegistry;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SessionManager::class);
        // DOC-7 · Código de un solo uso para firmar documentos.
        $this->app->bind(StepUpCodes::class, MessageStepUpCodes::class);
        // OFF-4 · Paso a ex colaborador al hacerse efectivo el cese (lo usa la salida por el puerto compartido).
        $this->app->bind(FormerEmployeeAccess::class, FormerEmployeeAccessService::class);
        // EST-1/EST-2 · Cuentas con las que actúan las personas de un estudio contable en la organización cliente.
        $this->app->bind(DelegatedAccounts::class, DelegatedAccountsService::class);
        // API-1 · API-5 · Emisión de tokens de API para otros módulos (autorización de asistentes por MCP).
        $this->app->bind(ApiTokenIssuer::class, ApiTokenService::class);
    }

    public function boot(): void
    {
        // IMP-4 · Parte del paquete de país que siembra este módulo.
        $this->app->make(CountryPackRegistry::class)->register($this->app->make(RolesPackComponent::class));
        // Guard de sesión web: resuelve la cookie dentro de la organización activa (RLS).
        Auth::viaRequest('ayni-session', function (Request $request) {
            $support = $this->app->make(SupportContext::class);
            $tokens = $this->app->make(ApiTokenContext::class);
            $tokens->clear();
            if (TenancyScope::current() === null) {
                return null;
            }

            // API-1 · Token de API («Authorization: Bearer ghr_…»): actúa como su dueño recortado a sus alcances.
            $bearer = $request->bearerToken();
            if (is_string($bearer) && str_starts_with($bearer, ApiTokenService::TOKEN_PREFIX)) {
                $support->clear();
                $user = $this->app->make(ApiTokenService::class)->authenticate($bearer, $request->ip());
                // API-5 · Un token de asistente (MCP) solo sirve para el servidor MCP.
                if ($user !== null && ($tokens->current()['kind'] ?? null) === 'mcp' && $request->path() !== 'api/v1/mcp') {
                    $tokens->clear();

                    return null;
                }

                return $user;
            }

            $session = $this->app->make(SessionManager::class)->resolve($request);
            if ($session === null || $session->user === null || ! $session->user->canSignIn()) {
                return null;
            }
            // SAS-8 · Sesión abierta por el soporte: vale solo mientras su sesión de soporte esté activa y vigente.
            $support->clear();
            if ($session->impersonated_by_platform_user_id !== null) {
                $context = $this->app->make(SupportAccess::class)->contextForUserSession($session);
                if ($context === null) {
                    $this->app->make(SessionManager::class)->revoke($session);

                    return null;
                }
                $support->enter($context);
            }

            $request->attributes->set('gestia_session', $session);

            return $session->user;
        });

        // SEG-5 · Límite general por usuario (o por IP sin sesión); 429 con el formato único de error.
        RateLimiter::for('ayni-api', function (Request $request) {
            $user = $request->user();
            // API-3 · RN-API-03: con token, el límite es por token (el del token o el del plan); 429 con Retry-After.
            $token = $this->app->make(ApiTokenContext::class)->current();
            if ($user !== null && $token !== null) {
                return Limit::perMinute($this->app->make(ApiRateLimits::class)->perMinute($token['rate_limit_per_minute']))->by('t:'.$token['id']);
            }

            return $user !== null
                ? Limit::perMinute((int) config('identity.api_requests_per_minute_user'))->by('u:'.$user->getAuthIdentifier())
                : Limit::perMinute((int) config('identity.api_requests_per_minute_ip'))->by('ip:'.$request->ip().'|'.$request->getHost());
        });

        RateLimiter::for('ayni-login', function (Request $request) {
            $identifier = strtolower((string) ($request->input('email') ?? $request->input('login') ?? $request->input('document_number') ?? ''));

            return Limit::perMinute((int) config('identity.login_attempts_per_minute'))
                ->by(sha1($request->ip().'|'.$request->getHost().'|'.$identifier));
        });

        $outbox = $this->app->make(OutboxService::class);
        $outbox->subscribe($this->app->make(SendPasswordResetLink::class));
        $outbox->subscribe($this->app->make(SendMessageCode::class));
        $outbox->subscribe($this->app->make(SendInvitation::class));

        $this->app->make(TrashRegistry::class)->register($this->app->make(RoleTrashSource::class));
        $search = $this->app->make(SearchRegistry::class);
        $search->register($this->app->make(UserSearchSource::class));
        $search->register($this->app->make(RoleSearchSource::class));

        $this->app->make(ExportRegistry::class)->register($this->app->make(UsersExportSource::class));
        $this->app->make(ProvisioningRegistry::class)->register($this->app->make(InviteFirstAdmin::class));
        // SAS-6 · Administradores frente al límite del plan.
        $this->app->make(UsageRegistry::class)->register(new AdminsUsageSource);
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->loadRoutesFrom(__DIR__.'/Http/api_token_routes.php');
    }
}
