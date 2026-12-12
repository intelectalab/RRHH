<?php

namespace App\Modules\Expenses\Http\Controllers;

use App\Modules\Expenses\Application\ExpenseReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

/**
 * GAS-1 · Informes y gastos con comprobante · GAS-3 · Flujo colaborador → jefe → finanzas (ME-32, regla 3).
 */
final class ExpenseReportController extends ExpensesBaseController
{
    public function __construct(private readonly ExpenseReports $reports) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $queue = $request->query('queue');
        if (is_string($queue) && $queue !== '') {
            $filters['queue'] = $queue;
        }

        return $this->many($this->reports->list($this->userId($request), $filters));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->one($this->reports->create($this->userId($request), $request->all()), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->show($this->userId($request), $id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->update($this->userId($request), $id, $request->except(['status'])));
    }

    public function storeItem(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->addItem($this->userId($request), $id, $request->all()), 201);
    }

    public function updateItem(Request $request, string $id, string $item_id): JsonResponse
    {
        return $this->one($this->reports->updateItem($this->userId($request), $id, $item_id, $request->all()));
    }

    public function destroyItem(Request $request, string $id, string $item_id): JsonResponse
    {
        return $this->one($this->reports->deleteItem($this->userId($request), $id, $item_id));
    }

    public function attachReceipt(Request $request, string $id, string $item_id): JsonResponse
    {
        $this->reports->show($this->userId($request), $id); // 404 antes que 422 (aislamiento).
        $request->validate(['file' => ['required', 'file', 'max:'.(int) (config('files.max_size_bytes', 26214400) / 1024)]]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        return $this->one($this->reports->attachReceipt($this->userId($request), $id, $item_id, (string) $file->getContent(),
            $file->getClientOriginalName(), (string) $file->getMimeType()));
    }

    public function receipt(Request $request, string $id, string $item_id): Response
    {
        $f = $this->reports->receipt($this->userId($request), $id, $item_id);

        return response($f['contents'], 200, ['Content-Type' => $f['mime'], 'Content-Disposition' => 'attachment; filename="'.$f['name'].'"']);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->submit($this->userId($request), $id));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->cancel($this->userId($request), $id, $this->reason($request)));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->approve($this->userId($request), $id, $this->comment($request)));
    }

    public function financeApprove(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->financeApprove($this->userId($request), $id, $request->all()));
    }

    public function observe(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->observe($this->userId($request), $id, $this->reason($request)));
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->one($this->reports->reject($this->userId($request), $id, $this->reason($request)));
    }

    public function markPaid(Request $request, string $id): JsonResponse
    {
        $this->reports->visible($this->userId($request), $id, 'expenses.reports.mark_paid'); // 404 antes que 422 (aislamiento).
        $data = $request->validate(['paid_on' => ['required', 'date_format:Y-m-d'], 'reference' => ['sometimes', 'nullable', 'string', 'max:120']]);

        return $this->one($this->reports->markPaid($this->userId($request), $id, (string) $data['paid_on'], isset($data['reference']) ? (string) $data['reference'] : null));
    }

    private function comment(Request $request): ?string
    {
        $v = $request->input('comment');

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }
}
