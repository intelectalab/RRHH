<?php

namespace App\Modules\Grievances\Http\Controllers;

use App\Modules\Grievances\Application\PublicChannel;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DEN-1 · DEN-2 · DEN-3 · Canal público sin sesión. La organización sale del host; sin organización o sin el módulo, el
 * canal no existe (404). Nada de esta ruta escribe auditoría, actividad ni idempotencia (regla 14 · RN-DEN-01).
 */
final class PublicGrievanceController extends GrievancesBaseController
{
    public function __construct(private readonly PublicChannel $channel, private readonly ModuleGate $modules) {}

    public function show(string $slug): JsonResponse
    {
        $this->guard();

        return $this->one($this->channel->form($slug));
    }

    public function submit(Request $request, string $slug): JsonResponse
    {
        $this->guard();

        return $this->one($this->channel->submit($slug, $this->body($request), $this->uploads($request)), 201);
    }

    public function track(Request $request, string $slug): JsonResponse
    {
        $this->guard();

        return $this->one($this->channel->track($slug, $request->input('code'), $request->input('password')));
    }

    public function reply(Request $request, string $slug): JsonResponse
    {
        $this->guard();

        return $this->one($this->channel->reply($slug, $request->input('code'), $request->input('password'), $request->input('body'), $this->uploads($request)), 201);
    }

    private function guard(): void
    {
        abort_if(TenancyScope::current() === null || ! $this->modules->isEnabled('grievances'), 404);
    }
}
