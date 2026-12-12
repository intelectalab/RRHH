<?php

namespace App\Modules\WhiteLabel\Http\Controllers;

use App\Modules\WhiteLabel\Application\Branding;
use App\Modules\WhiteLabel\Application\Domains;
use App\Shared\Permissions\ModuleGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * WLB-1 a WLB-4 · Marca de la organización, logotipos, dominios propios y la marca pública aplicada al host.
 */
final class BrandingController
{
    public function __construct(private readonly Branding $branding, private readonly Domains $domains, private readonly ModuleGate $modules) {}

    public function show(Request $request): JsonResponse
    {
        return $this->one($this->branding->show($this->entity($request)));
    }

    public function update(Request $request): JsonResponse
    {
        return $this->one($this->branding->update($this->entity($request), $request->except('legal_entity_id')));
    }

    public function upload(Request $request): JsonResponse
    {
        $u = $request->user();
        abort_if($u === null, 401);

        return $this->one($this->branding->upload((string) $u->getAuthIdentifier(), $this->entity($request), $request->input('kind'), $request->file('file')));
    }

    public function domains(): JsonResponse
    {
        $rows = $this->domains->list();

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    public function addDomain(Request $request): JsonResponse
    {
        return $this->one($this->domains->add($request->input('domain')), 201);
    }

    public function verifyDomain(string $id): JsonResponse
    {
        return $this->one($this->domains->verify($id));
    }

    public function makePrimary(string $id): JsonResponse
    {
        return $this->one($this->domains->makePrimary($id));
    }

    public function removeDomain(string $id): JsonResponse
    {
        return $this->one($this->domains->remove($id));
    }

    /** Sin el módulo de marca blanca, la marca pública es la del producto (sin error: la usa la pantalla de inicio). */
    public function public(Request $request): JsonResponse
    {
        return $this->one($this->branding->public($this->modules->isEnabled('white_label') ? $request->getHost() : null, $this->domains,
            $this->modules->isEnabled('white_label')));
    }

    public function logo(Request $request): Response
    {
        $file = $this->modules->isEnabled('white_label') ? $this->branding->asset($request->query('kind', 'logo')) : null;
        abort_if($file === null, 404);

        return response($file['contents'], 200, ['Content-Type' => $file['mime'], 'Cache-Control' => 'public, max-age=300']);
    }

    private function entity(Request $request): ?string
    {
        $e = $request->input('legal_entity_id', $request->query('legal_entity_id'));

        return is_string($e) && $e !== '' ? $e : null;
    }

    /** @param  array<string, mixed>  $data */
    private function one(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }
}
