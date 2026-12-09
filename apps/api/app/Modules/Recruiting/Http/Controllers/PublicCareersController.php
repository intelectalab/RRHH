<?php

namespace App\Modules\Recruiting\Http\Controllers;

use App\Modules\Recruiting\Application\ApplicationForms;
use App\Modules\Recruiting\Application\Applications;
use App\Modules\Recruiting\Application\JobPostings;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ATS-3 · Portal público de empleos de la organización del host (sin sesión). Solo expone ofertas publicadas de
 * vacantes abiertas de esa organización; sin organización, sin el módulo de reclutamiento o con el portal apagado
 * responde 404, sin revelar nada.
 */
final class PublicCareersController
{
    public function __construct(
        private readonly JobPostings $postings,
        private readonly ModuleGate $modules,
        private readonly ApplicationForms $forms,
        private readonly Applications $applications,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->assertAvailable();
        $filters = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100'], 'modality' => ['sometimes', 'nullable', 'in:onsite,remote,hybrid'],
            'site_id' => ['sometimes', 'nullable', 'uuid']]);

        return response()->json(['data' => $this->postings->portal($filters)])->header('Cache-Control', 'public, max-age=60');
    }

    public function show(string $slug): JsonResponse
    {
        $this->assertAvailable();
        abort_unless(preg_match('/^[a-z0-9-]{1,200}$/', $slug) === 1, 404);
        $job = $this->postings->publicJob($slug);
        $r = $this->postings->requisitionForSlug($slug);
        abort_if($job === null || $r === null, 404);

        // ATS-4 · El formulario lleva el token con la hora en que se abrió: la respuesta no se guarda en caché compartida.
        return response()->json(['data' => $job + ['site' => $this->postings->siteProfile(), 'application_form' => $this->forms->publicView($r, $slug)]])
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * ATS-4 · Postulación pública: sin cuenta, con aceptación del aviso de privacidad y protección contra envíos
     * automáticos. Confirma la recepción con un enlace de seguimiento.
     */
    public function apply(Request $request, string $slug): JsonResponse
    {
        $this->assertAvailable();
        abort_unless(preg_match('/^[a-z0-9-]{1,200}$/', $slug) === 1, 404);
        $r = $this->postings->requisitionForSlug($slug);
        abort_if($r === null, 404);
        $origin = (string) ($request->headers->get('origin') ?: $request->getSchemeAndHttpHost());

        return response()->json(['data' => $this->applications->applyPublic($r, $slug, $request->all(), $origin, $request->ip(), $request->userAgent())], 201);
    }

    /** ATS-4 · Estado general de la postulación por el enlace de seguimiento (sin notas ni etapas internas). */
    public function tracking(string $token): JsonResponse
    {
        abort_if(TenancyScope::current() === null || ! $this->modules->isEnabled('recruiting'), 404);
        $data = $this->applications->tracking($token);
        abort_if($data === null, 404);

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    /** ME-06 · El candidato retira su postulación desde su enlace de seguimiento. */
    public function withdraw(string $token): JsonResponse
    {
        abort_if(TenancyScope::current() === null || ! $this->modules->isEnabled('recruiting'), 404);
        $data = $this->applications->withdrawByCandidate($token);
        abort_if($data === null, 404);

        return response()->json(['data' => $data]);
    }

    private function assertAvailable(): void
    {
        abort_if(TenancyScope::current() === null, 404);
        abort_unless($this->modules->isEnabled('recruiting') && $this->postings->portalPublished(), 404);
    }
}
