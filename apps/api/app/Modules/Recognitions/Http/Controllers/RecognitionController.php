<?php

namespace App\Modules\Recognitions\Http\Controllers;

use App\Modules\Recognitions\Application\RecognitionCatalog;
use App\Modules\Recognitions\Application\RecognitionReport;
use App\Modules\Recognitions\Application\Wall;
use App\Modules\Recognitions\Domain\RecognitionCatalogStateMachine as M;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * REC-1 a REC-4 · Valores, insignias, reconocimientos, muro con moderación y reporte.
 */
final class RecognitionController
{
    public function __construct(
        private readonly RecognitionCatalog $catalog,
        private readonly Wall $wall,
        private readonly RecognitionReport $report,
    ) {}

    // ---- REC-1 · Valores e insignias ----

    public function values(Request $request): JsonResponse
    {
        return $this->many($this->catalog->values($this->filters($request)));
    }

    public function storeValue(Request $request): JsonResponse
    {
        return $this->one($this->catalog->saveValue(null, $request->all()), 201);
    }

    public function updateValue(Request $request, string $id): JsonResponse
    {
        return $this->one($this->catalog->saveValue($id, $request->all()));
    }

    public function activateValue(string $id): JsonResponse
    {
        return $this->one($this->catalog->transitionValue($id, M::ACTIVATE));
    }

    public function deactivateValue(string $id): JsonResponse
    {
        return $this->one($this->catalog->transitionValue($id, M::DEACTIVATE));
    }

    public function badges(Request $request): JsonResponse
    {
        return $this->many($this->catalog->badges($this->filters($request)));
    }

    public function storeBadge(Request $request): JsonResponse
    {
        return $this->one($this->catalog->saveBadge(null, $request->all()), 201);
    }

    public function updateBadge(Request $request, string $id): JsonResponse
    {
        return $this->one($this->catalog->saveBadge($id, $request->all()));
    }

    public function activateBadge(string $id): JsonResponse
    {
        return $this->one($this->catalog->transitionBadge($id, M::ACTIVATE));
    }

    public function deactivateBadge(string $id): JsonResponse
    {
        return $this->one($this->catalog->transitionBadge($id, M::DEACTIVATE));
    }

    // ---- REC-2 · REC-3 · Reconocimientos y muro ----

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->wall->wall($this->userId($request), $this->filters($request)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->wall->give($request->all(), $this->userId($request)), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->wall->show($id, $this->userId($request)));
    }

    public function hide(Request $request, string $id): JsonResponse
    {
        return $this->one($this->wall->hide($id, $this->userId($request), $this->reason($request)));
    }

    public function react(Request $request, string $id): JsonResponse
    {
        $kind = $request->input('kind', 'like');

        return $this->one($this->wall->react($id, $this->userId($request), is_string($kind) ? $kind : ''));
    }

    public function unreact(Request $request, string $id, string $kind): JsonResponse
    {
        return $this->one($this->wall->unreact($id, $this->userId($request), $kind));
    }

    public function comment(Request $request, string $id): JsonResponse
    {
        return $this->one($this->wall->comment($id, $this->userId($request), $request->input('body')), 201);
    }

    public function hideComment(Request $request, string $id): JsonResponse
    {
        return $this->one($this->wall->hideComment($id, $this->userId($request), $this->reason($request)));
    }

    public function ofEmployment(Request $request, string $employment_id): JsonResponse
    {
        return $this->one($this->wall->ofEmployment($employment_id, $this->userId($request)));
    }

    // ---- REC-4 · Reporte ----

    public function report(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        foreach (['from', 'to'] as $k) {
            $v = $request->query($k);
            if (is_string($v) && $v !== '') {
                $f[$k] = $v;
            }
        }

        return $this->one($this->report->build($f));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function one(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    private function many(array $rows): JsonResponse
    {
        return response()->json(['data' => array_values($rows), 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    private function userId(Request $request): string
    {
        $u = $request->user();
        abort_if($u === null, 401);

        return (string) $u->getAuthIdentifier();
    }

    /**
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        $out = [];
        $f = $request->query('filter');
        if (is_array($f)) {
            foreach ($f as $k => $v) {
                if (is_string($v) && $v !== '') {
                    $out[(string) $k] = $v;
                }
            }
        }
        $q = $request->query('q');
        if (is_string($q) && $q !== '') {
            $out['q'] = $q;
        }

        return $out;
    }

    private function reason(Request $request): ?string
    {
        $v = $request->input('reason');

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }
}
