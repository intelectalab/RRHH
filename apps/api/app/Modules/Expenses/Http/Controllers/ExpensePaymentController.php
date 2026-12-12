<?php

namespace App\Modules\Expenses\Http\Controllers;

use App\Modules\Expenses\Application\ExpensePayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GAS-6 · Lotes de reembolso (sobre el lote de pagos de planilla) y asiento contable de gastos.
 */
final class ExpensePaymentController extends ExpensesBaseController
{
    public function __construct(private readonly ExpensePayments $payments) {}

    public function index(Request $request): JsonResponse
    {
        return $this->many($this->payments->batches($this->filters($request)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->payments->createBatches($this->userId($request), $request->all()), 201);
    }

    public function show(string $id): JsonResponse
    {
        return $this->one($this->payments->batch($id));
    }

    public function generate(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['format' => ['sometimes', 'string', 'max:40']]);

        return $this->one($this->payments->generate($id, $this->userId($request), (string) ($data['format'] ?? 'generic_csv')));
    }

    public function file(Request $request, string $id): Response
    {
        $f = $this->payments->download($id, $this->userId($request));

        return response($f['contents'], 200, ['Content-Type' => $f['mime'], 'Content-Disposition' => 'attachment; filename="'.$f['name'].'"']);
    }

    public function confirm(Request $request, string $id): JsonResponse
    {
        $this->payments->batch($id); // 404 antes que 422 (aislamiento).
        $data = $request->validate([
            'external_reference' => ['required', 'string', 'max:120'],
            'payment_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'rejected' => ['sometimes', 'array', 'max:5000'],
            'rejected.*.employment_id' => ['required', 'uuid'],
            'rejected.*.reason' => ['required', 'string', 'max:500'],
        ]);

        return $this->one($this->payments->confirm($id, $this->userId($request), (string) $data['external_reference'], $data['payment_date'] ?? null,
            array_values(array_map(fn (array $r): array => ['employment_id' => (string) $r['employment_id'], 'reason' => (string) $r['reason']], $data['rejected'] ?? []))));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->one($this->payments->cancel($id, $this->reason($request)));
    }

    public function accountingEntry(Request $request): JsonResponse
    {
        return $this->one($this->payments->createEntry($this->userId($request), $request->all()), 201);
    }
}
