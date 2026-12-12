<?php

namespace App\Modules\Privacy\Http\Controllers;

use App\Modules\Privacy\Application\SubjectRequests;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PRI-2 · Formulario público de solicitud de derechos, sin sesión. La organización sale del host; sin organización o
 * sin el módulo, el formulario no existe (404). La solicitud entra en verificación de identidad.
 */
final class PublicPrivacyController extends PrivacyBaseController
{
    public function __construct(private readonly SubjectRequests $requests, private readonly ModuleGate $modules) {}

    public function submit(Request $request): JsonResponse
    {
        $this->guard();

        return $this->one($this->requests->createPublic($request->all()), 201);
    }

    public function track(Request $request): JsonResponse
    {
        $this->guard();

        return $this->one($this->requests->track($request->input('code')));
    }

    private function guard(): void
    {
        abort_if(TenancyScope::current() === null || ! $this->modules->isEnabled('compliance'), 404);
    }
}
