<?php

namespace App\Modules\Expenses\Http\Controllers;

use App\Modules\Expenses\Application\ExpensePolicies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GAS-2 · Categorías de gasto y políticas con topes por categoría, puesto, nivel y destino (vigencia y moneda).
 */
final class ExpensePolicyController extends ExpensesBaseController
{
    public function __construct(private readonly ExpensePolicies $policies) {}

    public function categories(Request $request): JsonResponse
    {
        return $this->many($this->policies->categories($request->boolean('include_archived')));
    }

    public function storeCategory(Request $request): JsonResponse
    {
        return $this->one($this->policies->saveCategory(null, $request->all()), 201);
    }

    public function showCategory(string $id): JsonResponse
    {
        return $this->one($this->policies->category($id));
    }

    public function updateCategory(Request $request, string $id): JsonResponse
    {
        return $this->one($this->policies->saveCategory($id, $request->all()));
    }

    public function archiveCategory(string $id): JsonResponse
    {
        return $this->one($this->policies->archiveCategory($id, true));
    }

    public function restoreCategory(string $id): JsonResponse
    {
        return $this->one($this->policies->archiveCategory($id, false));
    }

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->policies->policies($this->filters($request)['status'] ?? null));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->policies->savePolicy(null, $request->all()), 201);
    }

    public function show(string $id): JsonResponse
    {
        return $this->one($this->policies->policy($id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->policies->savePolicy($id, $request->all()));
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        return $this->one($this->policies->archivePolicy($id, $this->reason($request)));
    }
}
