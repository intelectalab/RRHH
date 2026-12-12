<?php

namespace App\Modules\Compliance\Http\Controllers;

use App\Modules\Compliance\Application\ComplianceLedger;
use App\Modules\Compliance\Application\Deadlines;
use App\Modules\Compliance\Application\EvidenceExports;
use App\Modules\Compliance\Application\InspectionFiles;
use App\Modules\Compliance\Application\LedgerEntries;
use App\Modules\Compliance\Application\MailboxNotices;
use App\Modules\Compliance\Application\Obligations;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * CUM-1 a CUM-8 · Obligaciones y tablero, pólizas, indicadores, casilla electrónica, expedientes de inspección, libro
 * inalterable y exportación de evidencia.
 */
final class ComplianceController
{
    public function __construct(
        private readonly Obligations $obligations,
        private readonly MailboxNotices $notices,
        private readonly InspectionFiles $inspections,
        private readonly LedgerEntries $entries,
        private readonly ComplianceLedger $ledger,
        private readonly EvidenceExports $exports,
        private readonly Deadlines $deadlines,
        private readonly SensitiveFields $sensitive,
        private readonly PermissionResolver $permissions,
    ) {}

    // ---- CUM-1 · CUM-2 · CUM-3 · CUM-4 · CUM-5 ----

    public function templates(): JsonResponse
    {
        return $this->many($this->obligations->templates());
    }

    public function obligations(Request $request): JsonResponse
    {
        return $this->many($this->obligations->list($this->userId($request), $this->filters($request)));
    }

    public function obligation(Request $request, string $id): JsonResponse
    {
        return $this->one($this->obligations->show($this->userId($request), $id));
    }

    public function updateObligation(Request $request, string $id): JsonResponse
    {
        return $this->one($this->obligations->update($this->userId($request), $id, $request->all()));
    }

    public function attachEvidence(Request $request, string $id): JsonResponse
    {
        $file = $request->file('file');

        return $this->one($this->obligations->attachEvidence($this->userId($request), $id, $request->except('file'), $file instanceof UploadedFile ? $file : null));
    }

    public function reevaluate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->obligations->reevaluate($this->userId($request), $id));
    }

    public function evaluate(Request $request): JsonResponse
    {
        $entity = $request->input('legal_entity_id');

        return $this->one($this->obligations->evaluate($this->userId($request), is_string($entity) && $entity !== '' ? $entity : null));
    }

    public function board(Request $request): JsonResponse
    {
        $entity = $request->query('legal_entity_id');

        return $this->one($this->obligations->board($this->userId($request), is_string($entity) && $entity !== '' ? $entity : null));
    }

    public function indicators(Request $request): JsonResponse
    {
        $entity = $request->query('legal_entity_id');

        return $this->many($this->obligations->indicators($this->userId($request), is_string($entity) && $entity !== '' ? $entity : null));
    }

    public function insuranceGaps(Request $request, string $id): JsonResponse
    {
        return $this->one($this->obligations->insuranceGaps($this->userId($request), $id));
    }

    // ---- CUM-7 · Casilla electrónica ----

    public function notices(Request $request): JsonResponse
    {
        return $this->many($this->notices->list($this->userId($request), $this->filters($request)));
    }

    public function storeNotice(Request $request): JsonResponse
    {
        return $this->one($this->notices->create($this->userId($request), $request->all()), 201);
    }

    public function notice(Request $request, string $id): JsonResponse
    {
        return $this->one($this->notices->show($this->userId($request), $id));
    }

    public function updateNotice(Request $request, string $id): JsonResponse
    {
        return $this->one($this->notices->update($this->userId($request), $id, $request->all()));
    }

    public function assignNotice(Request $request, string $id): JsonResponse
    {
        return $this->one($this->notices->assign($this->userId($request), $id, $request->all()));
    }

    public function prepareNotice(Request $request, string $id): JsonResponse
    {
        return $this->one($this->notices->prepare($this->userId($request), $id));
    }

    public function answerNotice(Request $request, string $id): JsonResponse
    {
        return $this->one($this->notices->answer($this->userId($request), $id, $request->all()));
    }

    public function closeNotice(Request $request, string $id): JsonResponse
    {
        return $this->one($this->notices->close($this->userId($request), $id, $request->all()));
    }

    public function mailboxChecks(Request $request): JsonResponse
    {
        $entity = $request->query('legal_entity_id');

        return $this->many($this->notices->checks($this->userId($request), is_string($entity) && $entity !== '' ? $entity : null));
    }

    public function storeMailboxCheck(Request $request): JsonResponse
    {
        return $this->one($this->notices->check($this->userId($request), $request->all()));
    }

    public function deadlinesIndex(Request $request): JsonResponse
    {
        return $this->many($this->deadlines->list($this->userId($request), $this->filters($request)));
    }

    public function deadline(Request $request, string $id): JsonResponse
    {
        return $this->one($this->deadlines->show($this->userId($request), $id));
    }

    // ---- CUM-6 · Expediente de inspección ----

    public function inspectionFiles(Request $request): JsonResponse
    {
        return $this->many($this->inspections->list($this->userId($request), $this->filters($request)));
    }

    public function storeInspectionFile(Request $request): JsonResponse
    {
        return $this->one($this->inspections->create($this->userId($request), $request->all()), 201);
    }

    public function inspectionFile(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->show($this->userId($request), $id));
    }

    public function inspectionFileLink(Request $request, string $id): JsonResponse
    {
        return $this->one($this->inspections->download($this->userId($request), $id));
    }

    // ---- CUM-8 · Libro inalterable y evidencia ----

    public function ledgerEntries(Request $request): JsonResponse
    {
        $rows = $this->entries->list($this->filters($request));

        return $this->many($this->sensitive->presentMany('ComplianceLedgerEntry', $rows, $this->permissions->for($this->userId($request))));
    }

    public function ledgerEntry(Request $request, string $id): JsonResponse
    {
        return $this->one($this->sensitive->present('ComplianceLedgerEntry', $this->entries->show($id), $this->permissions->for($this->userId($request))));
    }

    public function verifyLedger(Request $request): JsonResponse
    {
        $chain = $request->input('chain_key');

        return $this->one(DB::transaction(fn () => $this->entries->verify(is_string($chain) && $chain !== '' ? $chain : null, $this->userId($request))));
    }

    public function anchorLedger(Request $request): JsonResponse
    {
        $this->userId($request);

        return $this->one(DB::transaction(fn () => $this->ledger->anchor()), 201);
    }

    public function evidenceExports(Request $request): JsonResponse
    {
        return $this->many($this->exports->list($this->userId($request)));
    }

    public function storeEvidenceExport(Request $request): JsonResponse
    {
        return $this->one($this->exports->create($this->userId($request), $request->all()), 201);
    }

    public function evidenceExport(Request $request, string $id): JsonResponse
    {
        return $this->one($this->exports->show($this->userId($request), $id));
    }

    public function evidenceExportLink(Request $request, string $id): JsonResponse
    {
        return $this->one($this->exports->download($this->userId($request), $id));
    }

    /** @param  array<int|string, mixed>  $data */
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
        foreach (['legal_entity_id', 'status', 'chain_key', 'subject_id', 'entry_type'] as $k) {
            $v = $request->query($k);
            if (is_string($v) && $v !== '' && ! isset($out[$k])) {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
