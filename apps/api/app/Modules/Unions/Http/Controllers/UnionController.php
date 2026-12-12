<?php

namespace App\Modules\Unions\Http\Controllers;

use App\Modules\Unions\Application\CollectiveAgreements;
use App\Modules\Unions\Application\DuesReport;
use App\Modules\Unions\Application\UnionLeaves;
use App\Modules\Unions\Application\UnionMemberships;
use App\Modules\Unions\Application\Unions;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SIN-1 a SIN-4 · Sindicatos, afiliación (sensible), relación de aportes, licencias sindicales y convenios.
 */
final class UnionController
{
    public function __construct(
        private readonly Unions $unions,
        private readonly UnionMemberships $memberships,
        private readonly UnionLeaves $leaves,
        private readonly DuesReport $dues,
        private readonly CollectiveAgreements $agreements,
        private readonly SensitiveFields $sensitive,
        private readonly PermissionResolver $permissions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->unions->list($this->userId($request), $this->filters($request)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->unions->create($this->userId($request), $request->all()), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->unions->show($this->userId($request), $id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->unions->update($this->userId($request), $id, $request->all()));
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->one($this->unions->archive($this->userId($request), $id));
    }

    public function leaveBalances(Request $request, string $id): JsonResponse
    {
        $year = $request->query('year');

        return $this->many($this->leaves->balances($this->userId($request), $id, is_string($year) && ctype_digit($year) ? (int) $year : (int) now()->format('Y')));
    }

    public function duesReport(Request $request, string $id): JsonResponse
    {
        return $this->one($this->dues->build($this->userId($request), $id, (string) $request->query('period', ''), $request->ip()));
    }

    // ---- Afiliación (sensible: cada lectura queda en el registro de accesos) ----

    public function memberships(Request $request): JsonResponse
    {
        return $this->many($this->present($request, $this->memberships->list($this->userId($request), $this->filters($request))));
    }

    public function storeMembership(Request $request): JsonResponse
    {
        return $this->one($this->present($request, [$this->memberships->create($this->userId($request), $request->all())])[0], 201);
    }

    public function membership(Request $request, string $id): JsonResponse
    {
        return $this->one($this->present($request, [$this->memberships->show($this->userId($request), $id)])[0]);
    }

    public function updateMembership(Request $request, string $id): JsonResponse
    {
        return $this->one($this->present($request, [$this->memberships->update($this->userId($request), $id, $request->all())])[0]);
    }

    // ---- Convenios colectivos ----

    public function agreements(Request $request): JsonResponse
    {
        return $this->many($this->agreements->list($this->userId($request), $this->filters($request)));
    }

    public function storeAgreement(Request $request): JsonResponse
    {
        return $this->one($this->agreements->create($this->userId($request), $request->all()), 201);
    }

    public function agreement(Request $request, string $id): JsonResponse
    {
        return $this->one($this->agreements->show($this->userId($request), $id));
    }

    public function updateAgreement(Request $request, string $id): JsonResponse
    {
        return $this->one($this->agreements->update($this->userId($request), $id, $request->all()));
    }

    public function activateAgreement(Request $request, string $id): JsonResponse
    {
        return $this->one($this->agreements->activate($this->userId($request), $id));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function present(Request $request, array $rows): array
    {
        return array_values($this->sensitive->presentMany('UnionMembership', $rows, $this->permissions->for($this->userId($request)), 'api', array_map(fn (array $r): ?string => $r['person_id'] ?? null, $rows)));
    }

    /** @param  array<string, mixed>  $data */
    private function one(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /** @param  array<int, mixed>  $rows */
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

    /** @return array<string, string> */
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
        foreach (['legal_entity_id', 'status', 'union_id', 'employment_id', 'current'] as $k) {
            $v = $request->query($k);
            if (is_string($v) && $v !== '' && ! isset($out[$k])) {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
