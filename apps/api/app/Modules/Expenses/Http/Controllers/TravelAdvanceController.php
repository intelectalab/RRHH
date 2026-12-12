<?php

namespace App\Modules\Expenses\Http\Controllers;

use App\Modules\Expenses\Application\TravelAdvances;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GAS-4 · Viáticos y anticipo (ME-33) · GAS-5 · Rendición, saldo y autorización de descuento.
 */
final class TravelAdvanceController extends ExpensesBaseController
{
    public function __construct(private readonly TravelAdvances $advances) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $queue = $request->query('queue');
        if (is_string($queue) && $queue !== '') {
            $filters['queue'] = $queue;
        }

        return $this->many($this->advances->list($this->userId($request), $filters));
    }

    public function simulate(Request $request): JsonResponse
    {
        return $this->one($this->advances->simulate($this->userId($request), $request->all()));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->advances->create($this->userId($request), $request->all()), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->advances->show($this->userId($request), $id));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $c = $request->input('comment');

        return $this->one($this->advances->approve($this->userId($request), $id, is_string($c) && trim($c) !== '' ? trim($c) : null));
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->one($this->advances->reject($this->userId($request), $id, $this->reason($request)));
    }

    public function deliver(Request $request, string $id): JsonResponse
    {
        $d = $request->input('paid_on');

        return $this->one($this->advances->deliver($this->userId($request), $id, is_string($d) && $d !== '' ? $d : null));
    }

    public function authorizeDeduction(Request $request, string $id): JsonResponse
    {
        return $this->one($this->advances->authorizeDeduction($this->userId($request), $id));
    }

    public function close(Request $request, string $id): JsonResponse
    {
        $r = $request->input('resolution');

        return $this->one($this->advances->close($this->userId($request), $id, is_string($r) && $r !== '' ? $r : null, $this->reason($request)));
    }
}
