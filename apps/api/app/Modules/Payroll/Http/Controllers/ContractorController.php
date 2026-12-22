<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Modules\Payroll\Application\Contractors\ContractorInvoices;
use App\Modules\Payroll\Application\Contractors\ContractorPayments;
use App\Modules\Payroll\Application\Contractors\ContractorReports;
use App\Modules\Payroll\Application\Contractors\Contractors;
use App\Modules\Payroll\Application\PayrollPayments;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\SensitiveFields;
use App\Shared\Time\LocalDate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * LOC-1 a LOC-4 · Locadores: prestadores y contratos de servicios, constancias de suspensión, recibos por honorarios
 * con conformidad, pago por lotes bancarios, reporte de cuarta categoría e indicios de laboralidad.
 *
 * El alcance se aplica en la consulta: por empresa (contractors.legal_entity_id) y, para quien tiene los recibos solo
 * «sobre lo propio o asignado» (jefe), por el responsable del servicio del contrato. Primero se ubica el recurso (404).
 * Honorario pactado y montos de los recibos son campos sensibles (payroll.contractors.fees.view): sin el permiso no
 * viajan y leerlos deja registro de acceso (reglas 6 y 7).
 */
final class ContractorController
{
    private const NARROW = ['own', 'assigned', 'team', 'org_unit'];

    public function __construct(
        private readonly Contractors $contractors,
        private readonly ContractorInvoices $invoices,
        private readonly ContractorPayments $payments,
        private readonly PayrollPayments $batches,
        private readonly ContractorReports $reports,
        private readonly DataScope $scope,
        private readonly SensitiveFields $sensitive,
    ) {}

    // ---------- LOC-1 · Prestadores ----------

    public function index(Request $request): JsonResponse
    {
        $q = DB::table('contractors AS c')->leftJoin('people AS p', 'p.id', '=', 'c.person_id')->leftJoin('legal_entities AS le', 'le.id', '=', 'c.legal_entity_id')->whereNull('c.deleted_at');
        $this->scope->applyLegalEntity($q, $request, 'payroll.contractors.view', 'c.legal_entity_id');
        if (is_string($v = $request->query('status')) && in_array($v, ['active', 'inactive'], true)) {
            $q->where('c.status', $v);
        }
        if (is_string($v = $request->query('q')) && trim($v) !== '') {
            $term = '%'.mb_strtolower(trim($v)).'%';
            $q->where(fn ($w) => $w->whereRaw('lower(c.business_name) LIKE ?', [$term])->orWhereRaw("lower(concat_ws(' ', p.first_names, p.paternal_surname, p.maternal_surname)) LIKE ?", [$term]));
        }
        $fees = $this->permissions($request)->has('payroll.contractors.fees.view');
        $rows = $q->orderBy('c.business_name')->limit(1000)->get(['c.*', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname', 'le.legal_name']);
        $data = $rows->map(fn ($c) => $this->contractors->present($c, $fees, false))->values()->all();

        return $this->list($this->sensitive->presentMany('Contractor', $data, $this->permissions($request), 'api', $rows->pluck('person_id')->map(fn ($v) => $v === null ? null : (string) $v)->all()));
    }

    public function store(Request $request): JsonResponse
    {
        $entity = $request->input('legal_entity_id');
        if (is_string($entity) && preg_match('/^[0-9a-f-]{36}$/i', $entity) === 1) {
            $this->entityInScope($request, $entity, 'payroll.contractors.create');
        }

        return $this->oneContractor($request, $this->contractors->create($request->except(['status']), $this->userId($request)), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->contractorInScope($request, $id, 'payroll.contractors.view');

        return $this->oneContractor($request, $this->contractors->show($id, $this->fees($request)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->contractorInScope($request, $id, 'payroll.contractors.update');
        $this->contractors->update($id, $request->except(['status', 'legal_entity_id', 'tax_id', 'person_id', 'person']));

        return $this->oneContractor($request, $this->contractors->show($id, $this->fees($request)));
    }

    public function end(Request $request, string $id): JsonResponse
    {
        $this->contractorInScope($request, $id, 'payroll.contractors.end');
        $data = $request->validate(['ended_on' => ['nullable', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:500']]);
        $this->contractors->end($id, $data['ended_on'] ?? null, $data['reason']);

        return $this->oneContractor($request, $this->contractors->show($id, $this->fees($request)));
    }

    public function storeEngagement(Request $request, string $id): JsonResponse
    {
        $this->contractorInScope($request, $id, 'payroll.contractors.create');

        return $this->oneEngagement($request, $this->contractors->createEngagement($id, $request->except(['status', 'renewal_of_engagement_id'])), 201);
    }

    public function updateEngagement(Request $request, string $id): JsonResponse
    {
        $this->engagementInScope($request, $id, 'payroll.contractors.update');

        return $this->oneEngagement($request, $this->contractors->updateEngagement($id, $request->except(['status', 'contractor_id', 'renewal_of_engagement_id'])));
    }

    public function activateEngagement(Request $request, string $id): JsonResponse
    {
        $this->engagementInScope($request, $id, 'payroll.contractors.update');

        return $this->oneEngagement($request, $this->contractors->engagementAction($id, 'activate', null, null));
    }

    public function endEngagement(Request $request, string $id): JsonResponse
    {
        $this->engagementInScope($request, $id, 'payroll.contractors.end');
        $data = $request->validate(['ended_on' => ['nullable', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:500']]);

        return $this->oneEngagement($request, $this->contractors->engagementAction($id, 'end', $data['ended_on'] ?? null, $data['reason']));
    }

    public function cancelEngagement(Request $request, string $id): JsonResponse
    {
        $this->engagementInScope($request, $id, 'payroll.contractors.update');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        return $this->oneEngagement($request, $this->contractors->engagementAction($id, 'cancel', null, $data['reason'] ?? null));
    }

    public function renewEngagement(Request $request, string $id): JsonResponse
    {
        $this->engagementInScope($request, $id, 'payroll.contractors.create');

        return $this->oneEngagement($request, $this->contractors->renew($id, $request->except(['status', 'contractor_id', 'renewal_of_engagement_id'])), 201);
    }

    public function storeSuspension(Request $request, string $id): JsonResponse
    {
        $this->contractorInScope($request, $id, 'payroll.contractors.update');

        return response()->json(['data' => $this->contractors->addSuspension($id, $request->all(), $this->userId($request))], 201);
    }

    public function revokeSuspension(Request $request, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('contractor_withholding_suspensions AS s')->join('contractors AS c', 'c.id', '=', 's.contractor_id')->where('s.id', $id);
        $this->scope->applyLegalEntity($q, $request, 'payroll.contractors.update', 'c.legal_entity_id');
        abort_unless($q->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => $this->contractors->revokeSuspension($id, $data['reason'])]);
    }

    // ---------- LOC-2 · Recibos por honorarios ----------

    public function invoices(Request $request): JsonResponse
    {
        $q = $this->invoices->baseQuery();
        $this->invoiceScope($q, $request, 'payroll.contractor_invoices.view');
        foreach (['contractor_id' => 'i.contractor_id', 'status' => 'i.status', 'period_code' => 'i.period_code', 'contractor_engagement_id' => 'i.contractor_engagement_id'] as $f => $col) {
            if (is_string($v = $request->query($f)) && $v !== '') {
                $q->where($col, $v);
            }
        }
        $rows = $q->orderByDesc('i.issued_on')->orderByDesc('i.created_at')->limit(1000)->get();
        $data = $rows->map(fn ($i) => $this->invoices->present($i, false))->values()->all();

        return $this->list($this->sensitive->presentMany('ContractorInvoice', $data, $this->permissions($request), 'api', $rows->pluck('person_id')->map(fn ($v) => $v === null ? null : (string) $v)->all()));
    }

    public function storeInvoice(Request $request): JsonResponse
    {
        $engagement = $request->input('contractor_engagement_id');
        if (is_string($engagement) && preg_match('/^[0-9a-f-]{36}$/i', $engagement) === 1) {
            $q = DB::table('contractor_engagements AS e')->join('contractors AS c', 'c.id', '=', 'e.contractor_id')->where('e.id', $engagement);
            $this->scope->applyLegalEntity($q, $request, 'payroll.contractor_invoices.create', 'c.legal_entity_id');
            abort_unless($q->exists(), 422);
        }

        return $this->oneInvoice($request, $this->invoices->create($request->except(['status']), $this->userId($request)), 201);
    }

    public function invoice(Request $request, string $id): JsonResponse
    {
        $this->invoiceInScope($request, $id, 'payroll.contractor_invoices.view');

        return $this->oneInvoice($request, $this->invoices->show($id));
    }

    public function updateInvoice(Request $request, string $id): JsonResponse
    {
        $this->invoiceInScope($request, $id, 'payroll.contractor_invoices.update');

        return $this->oneInvoice($request, $this->invoices->update($id, $request->except(['status', 'contractor_engagement_id', 'contractor_id'])));
    }

    public function approveInvoice(Request $request, string $id): JsonResponse
    {
        return $this->decide($request, $id, 'approve', 'payroll.contractor_invoices.approve');
    }

    public function rejectInvoice(Request $request, string $id): JsonResponse
    {
        return $this->decide($request, $id, 'reject', 'payroll.contractor_invoices.reject');
    }

    public function voidInvoice(Request $request, string $id): JsonResponse
    {
        return $this->decide($request, $id, 'void', 'payroll.contractor_invoices.update');
    }

    public function markInvoicePaid(Request $request, string $id): JsonResponse
    {
        $this->invoiceInScope($request, $id, 'payroll.contractor_invoices.mark_paid');
        $data = $request->validate(['paid_on' => ['nullable', 'date_format:Y-m-d'], 'payment_reference' => ['required', 'string', 'max:120']]);

        return $this->oneInvoice($request, $this->invoices->markPaid($id, $data['paid_on'] ?? LocalDate::string(), $data['payment_reference'], $this->userId($request)));
    }

    public function invoiceFile(Request $request, string $id): Response
    {
        $this->invoiceInScope($request, $id, 'payroll.contractor_invoices.view');
        $file = $this->invoices->file($id, $this->userId($request));

        return response($file['contents'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.$file['name'].'"']);
    }

    private function decide(Request $request, string $id, string $action, string $permission): JsonResponse
    {
        $this->invoiceInScope($request, $id, $permission);
        $data = $request->validate(['reason' => [$action === 'approve' ? 'nullable' : 'required', 'string', 'max:500']]);
        $narrow = in_array($this->permissions($request)->scopeFor($permission), self::NARROW, true);

        return $this->oneInvoice($request, $this->invoices->transition($id, $action, $this->userId($request), $data['reason'] ?? null, $narrow && $action !== 'void'));
    }

    // ---------- LOC-3 · Lotes de pago ----------

    public function batches(Request $request): JsonResponse
    {
        $q = DB::table('payroll_payment_batches')->where('kind', 'contractor');
        $this->scope->applyLegalEntity($q, $request, 'payroll.contractor_invoices.view', 'legal_entity_id');
        $amounts = $this->fees($request);
        $data = $q->orderByDesc('created_at')->limit(500)->pluck('id')->map(fn ($id) => $this->batches->show((string) $id, $amounts, false))->values()->all();

        return $this->list($data);
    }

    public function prepareBatches(Request $request): JsonResponse
    {
        $data = $request->validate(['legal_entity_id' => ['required', 'uuid'], 'payment_date' => ['required', 'date_format:Y-m-d'],
            'invoice_ids' => ['sometimes', 'array', 'max:5000'], 'invoice_ids.*' => ['uuid']]);
        $this->entityInScope($request, $data['legal_entity_id'], 'payroll.contractor_invoices.mark_paid');
        $out = $this->payments->prepare($data['legal_entity_id'], $data['payment_date'], isset($data['invoice_ids']) ? array_values($data['invoice_ids']) : null, $this->userId($request));

        return response()->json(['data' => ['batches' => array_map(fn (string $id): array => $this->batches->show($id, true), $out['batches']),
            'without_account' => $out['without_account']]], 201);
    }

    public function batch(Request $request, string $id): JsonResponse
    {
        $this->batchInScope($request, $id, 'payroll.contractor_invoices.view');

        return response()->json(['data' => $this->batches->show($id, $this->fees($request))]);
    }

    public function generateBatch(Request $request, string $id): JsonResponse
    {
        $this->batchInScope($request, $id, 'payroll.contractor_invoices.mark_paid');
        $data = $request->validate(['format' => ['sometimes', 'string', 'max:40']]);

        return response()->json(['data' => $this->batches->generate($id, $this->userId($request), (string) ($data['format'] ?? 'generic_csv'))]);
    }

    public function downloadBatch(Request $request, string $id): Response
    {
        $this->batchInScope($request, $id, 'payroll.contractor_invoices.mark_paid');
        $file = $this->batches->download($id, $this->userId($request));

        return response($file['contents'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.$file['name'].'"']);
    }

    public function confirmBatch(Request $request, string $id): JsonResponse
    {
        $this->batchInScope($request, $id, 'payroll.contractor_invoices.mark_paid');
        $data = $request->validate([
            'external_reference' => ['required', 'string', 'max:120'],
            'payment_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'rejected' => ['sometimes', 'array', 'max:5000'],
            'rejected.*.contractor_invoice_id' => ['required', 'uuid'],
            'rejected.*.reason' => ['required', 'string', 'max:500'],
        ]);

        /** @var list<array{contractor_invoice_id: string, reason: string}> $rejected */
        $rejected = array_values($data['rejected'] ?? []);

        return response()->json(['data' => $this->batches->confirm($id, $this->userId($request), (string) $data['external_reference'], $data['payment_date'] ?? null, $rejected)]);
    }

    public function cancelBatch(Request $request, string $id): JsonResponse
    {
        $this->batchInScope($request, $id, 'payroll.contractor_invoices.mark_paid');
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:1000']]);

        return response()->json(['data' => $this->batches->cancel($id, $data['reason'] ?? null)]);
    }

    // ---------- LOC-4 · Reportes ----------

    public function fourthCategory(Request $request): JsonResponse
    {
        $entity = $request->query('legal_entity_id');
        $period = $request->query('period');
        $errors = [];
        if (! is_string($entity) || preg_match('/^[0-9a-f-]{36}$/i', $entity) !== 1) {
            $errors['legal_entity_id'] = [(string) trans('validation.required', ['attribute' => 'legal_entity_id'])];
        }
        if (! is_string($period) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
            $errors['period'] = [(string) trans('contractors.invalid_period')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        /** @var string $entity */
        /** @var string $period */
        $this->entityInScope($request, $entity, 'payroll.contractor_invoices.view');
        $data = $this->reports->fourthCategory($entity, $period);
        if (! $this->fees($request)) {
            // Sin el permiso de honorarios no viajan los montos (regla 6).
            $data['lines'] = array_map(fn (array $l): array => array_diff_key($l, array_flip(['gross', 'withholding', 'net'])), $data['lines']);
            unset($data['totals']['gross'], $data['totals']['withholding'], $data['totals']['net'], $data['file']['totals']['gross']);
        } else {
            $this->sensitive->present('ContractorInvoice', ['gross' => $data['totals']['gross']], $this->permissions($request));
        }

        return response()->json(['data' => $data]);
    }

    public function laborIndicators(Request $request): JsonResponse
    {
        $entity = $request->query('legal_entity_id');
        $asOf = $request->query('as_of');
        if (($entity !== null && (! is_string($entity) || preg_match('/^[0-9a-f-]{36}$/i', $entity) !== 1))
            || ($asOf !== null && (! is_string($asOf) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) !== 1))) {
            throw ValidationException::withMessages(['as_of' => [(string) trans('validation.date', ['attribute' => 'as_of'])]]);
        }
        if (is_string($entity)) {
            $this->entityInScope($request, $entity, 'payroll.contractors.view');
        }
        $allowed = $this->scope->legalEntityIds((string) $this->userId($request), 'payroll.contractors.view');
        $rows = $this->reports->laborIndicators($allowed, is_string($entity) ? $entity : null, is_string($asOf) ? $asOf : LocalDate::string());

        return response()->json(['data' => $rows, 'meta' => ['alerts' => count(array_filter($rows, fn (array $r): bool => $r['alert']))]]);
    }

    // ---------- Ayudantes ----------

    /**
     * @param  Builder  $q
     */
    private function invoiceScope($q, Request $request, string $permission): void
    {
        if (in_array($this->permissions($request)->scopeFor($permission), self::NARROW, true)) {
            // «Sobre lo propio o asignado»: los recibos de los contratos donde la persona es responsable del servicio.
            $q->where('e.responsible_user_id', $this->userId($request));

            return;
        }
        $this->scope->applyLegalEntity($q, $request, $permission, 'c.legal_entity_id');
    }

    private function invoiceInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('contractor_invoices AS i')->join('contractors AS c', 'c.id', '=', 'i.contractor_id')
            ->join('contractor_engagements AS e', 'e.id', '=', 'i.contractor_engagement_id')->where('i.id', $id);
        $this->invoiceScope($q, $request, $permission);
        abort_unless($q->exists(), 404);
    }

    private function contractorInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('contractors')->where('contractors.id', $id)->whereNull('contractors.deleted_at');
        $this->scope->applyLegalEntity($q, $request, $permission, 'contractors.legal_entity_id');
        abort_unless($q->exists(), 404);
    }

    private function engagementInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('contractor_engagements AS e')->join('contractors AS c', 'c.id', '=', 'e.contractor_id')->where('e.id', $id)->whereNull('e.deleted_at');
        $this->scope->applyLegalEntity($q, $request, $permission, 'c.legal_entity_id');
        abort_unless($q->exists(), 404);
    }

    private function batchInScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('payroll_payment_batches')->where('id', $id)->where('kind', 'contractor');
        $this->scope->applyLegalEntity($q, $request, $permission, 'legal_entity_id');
        abort_unless($q->exists(), 404);
    }

    private function entityInScope(Request $request, string $id, string $permission): void
    {
        $allowed = $this->scope->legalEntityIds((string) $this->userId($request), $permission);
        abort_unless($allowed === null || in_array($id, $allowed, true), 404);
    }

    private function fees(Request $request): bool
    {
        return $this->permissions($request)->has('payroll.contractors.fees.view');
    }

    /**
     * @param  array<string, mixed>  $contractor
     */
    private function oneContractor(Request $request, array $contractor, int $status = 200): JsonResponse
    {
        if (! $this->fees($request) && isset($contractor['engagements']) && is_array($contractor['engagements'])) {
            $contractor['engagements'] = array_map(fn ($e) => is_array($e) ? array_diff_key($e, ['fee' => true]) : $e, $contractor['engagements']);
        }
        if (! $this->fees($request) && is_array($contractor['active_engagement'] ?? null)) {
            unset($contractor['active_engagement']['fee']);
        }

        return response()->json(['data' => $this->sensitive->present('Contractor', $contractor, $this->permissions($request), 'api',
            is_string($contractor['person_id'] ?? null) ? $contractor['person_id'] : null)], $status);
    }

    /**
     * @param  array<string, mixed>  $engagement
     */
    private function oneEngagement(Request $request, array $engagement, int $status = 200): JsonResponse
    {
        $person = DB::table('contractors')->where('id', $engagement['contractor_id'])->value('person_id');

        return response()->json(['data' => $this->sensitive->present('ContractorEngagement', $engagement, $this->permissions($request), 'api', $person === null ? null : (string) $person)], $status);
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    private function oneInvoice(Request $request, array $invoice, int $status = 200): JsonResponse
    {
        $person = DB::table('contractors')->where('id', $invoice['contractor_id'])->value('person_id');

        return response()->json(['data' => $this->sensitive->present('ContractorInvoice', $invoice, $this->permissions($request), 'api', $person === null ? null : (string) $person)], $status);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function list(array $rows): JsonResponse
    {
        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => max(1, count($rows)), 'next_cursor' => null]]);
    }

    private function userId(Request $request): ?string
    {
        $u = $request->user();

        return $u instanceof Authenticatable ? (string) $u->getAuthIdentifier() : null;
    }

    private function permissions(Request $request): EffectivePermissions
    {
        $p = $request->attributes->get('effective_permissions');

        return $p instanceof EffectivePermissions ? $p : new EffectivePermissions([], [], []);
    }
}
