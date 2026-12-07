<?php

namespace App\Modules\Recruiting\Http\Controllers;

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
        abort_if($job === null, 404);

        return response()->json(['data' => $job + ['site' => $this->postings->siteProfile()]])->header('Cache-Control', 'public, max-age=60');
    }

    private function assertAvailable(): void
    {
        abort_if(TenancyScope::current() === null, 404);
        abort_unless($this->modules->isEnabled('recruiting') && $this->postings->portalPublished(), 404);
    }
}
