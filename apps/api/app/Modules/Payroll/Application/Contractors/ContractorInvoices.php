<?php

namespace App\Modules\Payroll\Application\Contractors;

use App\Modules\Payroll\Domain\ContractorInvoiceStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\BusinessRuleViolatedException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use App\Shared\Workflow\ApprovalRequests;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * LOC-2 · LOC-3 · Recibos por honorarios del locador.
 *
 * - El recibo electrónico lo emite el prestador en SUNAT; aquí se registra con su archivo, se validan los datos básicos
 *   y se vincula al contrato y al periodo del servicio. Serie y número no se repiten por prestador (RN-LOC-04) y no
 *   se aceptan recibos de periodos posteriores al fin del contrato sin renovación (RN-LOC-06).
 * - La conformidad la da el responsable del servicio del contrato o, si la organización publicó un flujo para los
 *   recibos, el flujo (WFL-2). Sin conformidad el recibo no entra al pago (RN-LOC-03).
 * - La retención de cuarta categoría se calcula al registrar (vista previa a la fecha de emisión) y se fija al pagar,
 *   con los parámetros y la suspensión vigentes a la fecha de pago (RN-LOC-02); la traza queda en withholding_detail.
 */
final class ContractorInvoices
{
    public const SUBJECT_TYPE = 'contractor_invoice';

    /** Formatos aceptados para el archivo del recibo (PDF o XML del comprobante, o su imagen). */
    private const FILE_TYPES = ['pdf' => 'application/pdf', 'xml' => 'application/xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];

    public function __construct(
        private readonly ContractorInvoiceStateMachine $machine,
        private readonly FourthCategoryWithholding $withholding,
        private readonly ApprovalRequests $approvals,
        private readonly FileService $files,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId): array
    {
        $errors = [];
        $engagementId = $input['contractor_engagement_id'] ?? null;
        $e = is_string($engagementId) && preg_match('/^[0-9a-f-]{36}$/i', $engagementId) === 1
            ? DB::table('contractor_engagements')->where('id', $engagementId)->whereNull('deleted_at')->first() : null;
        if ($e === null) {
            $errors['contractor_engagement_id'] = [(string) trans('validation.exists', ['attribute' => 'contractor_engagement_id'])];
        }
        $data = $this->validate($input, true, $errors);
        $file = $this->fileInput($input, $errors);
        if ($errors !== [] || $e === null) {
            throw ValidationException::withMessages($errors);
        }
        $this->assertWithinEngagement($e, $data);
        $data['currency'] ??= (string) ($e->currency ?? 'PEN');
        $data['period_code'] ??= substr((string) ($data['service_to'] ?? $data['issued_on']), 0, 7);

        return DB::transaction(function () use ($e, $data, $file, $userId): array {
            $this->assertUnique((string) $e->contractor_id, $data['invoice_series'] ?? null, (string) $data['invoice_number'], null);
            $calc = $this->withholding->compute((string) $e->contractor_id, (string) $data['gross_amount'], (string) $data['currency'], (string) $data['issued_on'], false);
            $fileId = null;
            if ($file !== null) {
                $fileId = (string) $this->files->upload($file['content'], $file['name'], $file['mime'], null, $userId, StoredFile::CLASSIFICATION_CONFIDENTIAL)->id;
            }
            try {
                $id = (string) DB::table('contractor_invoices')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'contractor_id' => $e->contractor_id,
                    'contractor_engagement_id' => $e->id, 'file_id' => $fileId, 'status' => 'received', 'registered_by_user_id' => $userId,
                    'withholding_amount' => $calc['withholding'], 'net_amount' => $calc['net'], 'withholding_rate' => $calc['applies'] ? $calc['rate'] : null,
                    'withholding_detail' => json_encode($calc['detail'] + ['preview' => true])] + $data);
            } catch (UniqueConstraintViolationException) {
                throw new AyniException('duplicate_invoice', 409, (string) trans('contractors.duplicate_invoice'));
            }
            $this->audit->record('contractor_invoice.registered', 'contractor_invoice', $id, null, ['contractor_id' => (string) $e->contractor_id,
                'number' => $this->number($data['invoice_series'] ?? null, (string) $data['invoice_number']), 'gross' => $data['gross_amount'], 'has_file' => $fileId !== null]);
            $this->outbox->record(DomainEventTypes::FEE_RECEIPT_REGISTERED, 'contractor_invoice', $id, ['contractor_invoice_id' => $id, 'contractor_id' => (string) $e->contractor_id]);
            // WFL-2 · Si la organización publicó un flujo para los recibos, la conformidad la da el flujo.
            if ($userId !== null && $this->hasFlow()) {
                try {
                    $this->approvals->start(self::SUBJECT_TYPE, $id, $userId, ['contractor_id' => (string) $e->contractor_id, 'responsible_user_id' => $e->responsible_user_id]);
                } catch (BusinessRuleViolatedException) {
                    // Ningún flujo aplica: lo aprueba el responsable del servicio.
                }
            }

            return $this->show($id);
        });
    }

    /**
     * Corregir datos de un recibo aún sin conformidad (recalcula la vista previa de la retención).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $errors = [];
        $data = $this->validate($input, false, $errors);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($id, $data): array {
            $i = $this->lock($id);
            if ((string) $i->status !== 'received') {
                throw new InvalidTransitionException((string) $i->status, $this->machine->allowedActions((string) $i->status));
            }
            $e = DB::table('contractor_engagements')->where('id', $i->contractor_engagement_id)->first();
            $merged = array_merge((array) $i, $data);
            if ($e !== null) {
                $this->assertWithinEngagement($e, ['issued_on' => substr((string) $merged['issued_on'], 0, 10),
                    'service_from' => $merged['service_from'] === null ? null : substr((string) $merged['service_from'], 0, 10),
                    'service_to' => $merged['service_to'] === null ? null : substr((string) $merged['service_to'], 0, 10)]);
            }
            if (array_key_exists('invoice_number', $data) || array_key_exists('invoice_series', $data)) {
                $this->assertUnique((string) $i->contractor_id, $merged['invoice_series'], (string) $merged['invoice_number'], $id);
            }
            $calc = $this->withholding->compute((string) $i->contractor_id, (string) $merged['gross_amount'], trim((string) $merged['currency']), substr((string) $merged['issued_on'], 0, 10), false);
            $data += ['withholding_amount' => $calc['withholding'], 'net_amount' => $calc['net'], 'withholding_rate' => $calc['applies'] ? $calc['rate'] : null,
                'withholding_detail' => json_encode($calc['detail'] + ['preview' => true])];
            try {
                DB::table('contractor_invoices')->where('id', $id)->update($data);
            } catch (UniqueConstraintViolationException) {
                throw new AyniException('duplicate_invoice', 409, (string) trans('contractors.duplicate_invoice'));
            }
            $changed = array_diff_key($data, array_flip(['withholding_detail']));
            $this->audit->record('contractor_invoice.updated', 'contractor_invoice', $id, $this->auditable(array_intersect_key((array) $i, $changed)), $this->auditable($changed));

            return $this->show($id);
        });
    }

    /**
     * Conformidad, rechazo o anulación por acción explícita.
     *
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, ?string $userId, ?string $reason, bool $onlyAsResponsible): array
    {
        return DB::transaction(function () use ($id, $action, $userId, $reason, $onlyAsResponsible): array {
            $i = $this->lock($id);
            $status = (string) $i->status;
            if (! $this->machine->can($status, $action)) {
                throw new InvalidTransitionException($status, $this->machine->allowedActions($status));
            }
            if ($action !== 'void') {
                if ($this->runningApproval($id) !== null) {
                    throw new AyniException('managed_by_flow', 409, (string) trans('contractors.managed_by_flow'));
                }
                // Alcance «propio o asignado»: solo el responsable del servicio del contrato da (o niega) la conformidad.
                $responsible = DB::table('contractor_engagements')->where('id', $i->contractor_engagement_id)->value('responsible_user_id');
                if ($onlyAsResponsible && ($responsible === null || (string) $responsible !== $userId)) {
                    abort(404);
                }
            } elseif (DB::table('payroll_payment_items AS pi')->join('payroll_payment_batches AS b', 'b.id', '=', 'pi.payroll_payment_batch_id')
                ->where('pi.contractor_invoice_id', $id)->whereNotIn('b.status', ['cancelled', 'rejected'])->whereNotIn('pi.status', ['rejected', 'returned'])->exists()) {
                throw new AyniException('in_payment_batch', 409, (string) trans('contractors.in_payment_batch'));
            }
            if (in_array($action, ['reject', 'void'], true) && ($reason === null || trim($reason) === '')) {
                throw ValidationException::withMessages(['reason' => [(string) trans('contractors.reason_required')]]);
            }
            $this->apply($i, $action, $userId, $reason);
            if ($action === 'void' && ($flow = $this->runningApproval($id)) !== null) {
                $this->approvals->cancel($flow, $reason);
            }

            return $this->show($id);
        });
    }

    /** WFL-2 · El flujo aprobó: conformidad a nombre de quien decidió. Idempotente. */
    public function approvedByFlow(string $id, ?string $userId): void
    {
        DB::transaction(function () use ($id, $userId): void {
            $i = DB::table('contractor_invoices')->where('id', $id)->lockForUpdate()->first();
            if ($i !== null && (string) $i->status === 'received') {
                $this->apply($i, 'approve', $userId, null);
            }
        });
    }

    /** WFL-2 · El flujo rechazó o se canceló: el recibo queda rechazado con el motivo. Idempotente. */
    public function rejectedByFlow(string $id, ?string $reason): void
    {
        DB::transaction(function () use ($id, $reason): void {
            $i = DB::table('contractor_invoices')->where('id', $id)->lockForUpdate()->first();
            if ($i !== null && (string) $i->status === 'received') {
                $this->apply($i, 'reject', null, $reason ?? (string) trans('contractors.rejected_by_flow'));
            }
        });
    }

    private function apply(\stdClass $i, string $action, ?string $userId, ?string $reason): void
    {
        $next = $this->machine->getNextState((string) $i->status, $action);
        $changes = match ($action) {
            'approve' => ['approved_by_user_id' => $userId, 'approved_at' => now()],
            'reject' => ['rejection_reason' => $reason === null ? null : trim($reason)],
            'void' => ['void_reason' => $reason === null ? null : trim($reason)],
            default => [],
        };
        DB::table('contractor_invoices')->where('id', $i->id)->update(['status' => $next] + $changes);
        $this->audit->record('contractor_invoice.'.$action, 'contractor_invoice', (string) $i->id, ['status' => (string) $i->status], ['status' => $next], $reason);
        if ($action === 'approve') {
            $this->outbox->record(DomainEventTypes::FEE_RECEIPT_APPROVED, 'contractor_invoice', (string) $i->id, ['contractor_invoice_id' => (string) $i->id, 'contractor_id' => (string) $i->contractor_id]);
        }
    }

    /**
     * LOC-3 · Pago registrado fuera de un lote (transferencia o cheque): fija la retención a la fecha de pago.
     *
     * @return array<string, mixed>
     */
    public function markPaid(string $id, string $paidOn, string $reference, ?string $userId): array
    {
        return DB::transaction(function () use ($id, $paidOn, $reference): array {
            $i = $this->lock($id);
            if ((string) $i->status === 'paid' && (string) $i->payment_reference === $reference) {
                return $this->show($id); // Regla 9: repetir el registro con la misma referencia no duplica el efecto.
            }
            if (! $this->machine->can((string) $i->status, 'mark_paid')) {
                throw new InvalidTransitionException((string) $i->status, $this->machine->allowedActions((string) $i->status));
            }
            if (DB::table('payroll_payment_items AS pi')->join('payroll_payment_batches AS b', 'b.id', '=', 'pi.payroll_payment_batch_id')
                ->where('pi.contractor_invoice_id', $id)->whereNotIn('b.status', ['cancelled', 'rejected'])->whereNotIn('pi.status', ['rejected', 'returned'])->exists()) {
                throw new AyniException('in_payment_batch', 409, (string) trans('contractors.in_payment_batch'));
            }
            $this->settle($i, $paidOn, $reference, null);

            return $this->show($id);
        });
    }

    /**
     * Fija la retención a la fecha de pago y deja el recibo pagado (lo usan el pago directo y la confirmación del lote).
     */
    public function settle(\stdClass $i, string $paidOn, string $reference, ?string $paymentItemId): void
    {
        $calc = $this->withholding->compute((string) $i->contractor_id, (string) $i->gross_amount, trim((string) $i->currency), $paidOn, true);
        DB::table('contractor_invoices')->where('id', $i->id)->update(['status' => 'paid', 'paid_on' => $paidOn, 'payment_reference' => $reference,
            'payroll_payment_item_id' => $paymentItemId, 'withholding_amount' => $calc['withholding'], 'net_amount' => $calc['net'],
            'withholding_rate' => $calc['applies'] ? $calc['rate'] : null, 'withholding_detail' => json_encode($calc['detail'] + ['preview' => false])]);
        $this->audit->record('contractor_invoice.mark_paid', 'contractor_invoice', (string) $i->id, ['status' => (string) $i->status, 'withholding' => (string) $i->withholding_amount],
            ['status' => 'paid', 'paid_on' => $paidOn, 'payment_reference' => $reference, 'withholding' => $calc['withholding']]);
        $this->outbox->record(DomainEventTypes::FEE_RECEIPT_PAID, 'contractor_invoice', (string) $i->id, ['contractor_invoice_id' => (string) $i->id,
            'contractor_id' => (string) $i->contractor_id, 'paid_on' => $paidOn]);
    }

    /**
     * Recalcula la retención de un recibo aprobado a la fecha de pago prevista (al armar el lote).
     *
     * @return array{withholding: string, net: string}
     */
    public function prepareForPayment(\stdClass $i, string $paymentDate): array
    {
        $calc = $this->withholding->compute((string) $i->contractor_id, (string) $i->gross_amount, trim((string) $i->currency), $paymentDate, true);
        DB::table('contractor_invoices')->where('id', $i->id)->update(['withholding_amount' => $calc['withholding'], 'net_amount' => $calc['net'],
            'withholding_rate' => $calc['applies'] ? $calc['rate'] : null, 'withholding_detail' => json_encode($calc['detail'] + ['preview' => true])]);

        return ['withholding' => $calc['withholding'], 'net' => $calc['net']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, list<string>>  $errors
     * @return array<string, mixed>
     */
    private function validate(array $input, bool $creating, array &$errors): array
    {
        $out = [];
        if (array_key_exists('invoice_series', $input)) {
            $s = $input['invoice_series'];
            if ($s !== null && (! is_string($s) || preg_match('/^[A-Z0-9]{1,4}$/', strtoupper(trim($s))) !== 1)) {
                $errors['invoice_series'] = [(string) trans('contractors.invalid_series')];
            } else {
                $out['invoice_series'] = $s === null ? null : strtoupper(trim($s));
            }
        }
        if (array_key_exists('invoice_number', $input) || $creating) {
            $n = $input['invoice_number'] ?? null;
            $n = is_int($n) ? (string) $n : $n;
            if (! is_string($n) || preg_match('/^\d{1,8}$/', trim($n)) !== 1) {
                $errors['invoice_number'] = [(string) trans('contractors.invalid_number')];
            } else {
                $out['invoice_number'] = ltrim(trim($n), '0') === '' ? '0' : ltrim(trim($n), '0');
            }
        }
        foreach (['issued_on' => $creating, 'service_from' => false, 'service_to' => false] as $field => $required) {
            if (! array_key_exists($field, $input) && ! $required) {
                continue;
            }
            $d = $input[$field] ?? null;
            if ($d === null && ! $required) {
                $out[$field] = null;
            } elseif (! is_string($d) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1 || CarbonImmutable::createFromFormat('Y-m-d', $d) === null) {
                $errors[$field] = [(string) trans('validation.date', ['attribute' => $field])];
            } else {
                $out[$field] = $d;
            }
        }
        if (isset($out['issued_on']) && $out['issued_on'] > LocalDate::string()) {
            $errors['issued_on'] = [(string) trans('contractors.issued_in_future')];
        }
        if (isset($out['service_from'], $out['service_to']) && $out['service_to'] < $out['service_from']) {
            $errors['service_to'] = [(string) trans('contractors.end_before_start')];
        }
        if (array_key_exists('period_code', $input)) {
            $p = $input['period_code'];
            if ($p !== null && (! is_string($p) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p) !== 1)) {
                $errors['period_code'] = [(string) trans('contractors.invalid_period')];
            } else {
                $out['period_code'] = $p;
            }
        }
        if (array_key_exists('description', $input)) {
            $out['description'] = is_string($input['description']) ? mb_substr(trim($input['description']), 0, 1000) : null;
        }
        $gross = $input['gross'] ?? $input['gross_amount'] ?? null;
        if (is_array($gross)) {
            if (is_string($gross['currency'] ?? null) && preg_match('/^[A-Z]{3}$/', $gross['currency']) === 1) {
                $out['currency'] = $gross['currency'];
            }
            $gross = $gross['amount'] ?? null;
        }
        if ($gross !== null || $creating) {
            if (! is_numeric($gross) || BigDecimal::of((string) $gross)->isLessThanOrEqualTo(0) || BigDecimal::of((string) $gross)->getScale() > 2) {
                $errors['gross'] = [(string) trans('contractors.invalid_amount')];
            } else {
                $out['gross_amount'] = (string) BigDecimal::of((string) $gross)->toScale(2);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, list<string>>  $errors
     * @return array{content: string, name: string, mime: string}|null
     */
    private function fileInput(array $input, array &$errors): ?array
    {
        if (! isset($input['file_base64'])) {
            return null;
        }
        $name = is_string($input['file_name'] ?? null) ? basename(trim($input['file_name'])) : '';
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $content = is_string($input['file_base64']) ? base64_decode($input['file_base64'], true) : false;
        if ($name === '' || ! isset(self::FILE_TYPES[$ext])) {
            $errors['file_name'] = [(string) trans('contractors.invalid_file')];

            return null;
        }
        if ($content === false || $content === '' || strlen($content) > 10 * 1024 * 1024) {
            $errors['file_base64'] = [(string) trans('contractors.invalid_file')];

            return null;
        }

        return ['content' => $content, 'name' => $name, 'mime' => self::FILE_TYPES[$ext]];
    }

    /**
     * RN-LOC-06 · El periodo del servicio cae dentro de un contrato activo o terminado (sin renovación no se aceptan
     * recibos de periodos posteriores a su fin); un borrador o un contrato anulado no recibe recibos.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertWithinEngagement(\stdClass $e, array $data): void
    {
        if (! in_array((string) $e->status, ['active', 'ended'], true)) {
            throw new AyniException('business_rule_violated', 422, (string) trans('contractors.engagement_not_active'), [], ['rule' => 'engagement_not_active']);
        }
        $to = (string) ($data['service_to'] ?? $data['issued_on'] ?? '');
        $from = (string) ($data['service_from'] ?? $to);
        $starts = substr((string) $e->starts_on, 0, 10);
        $ends = $e->ends_on === null ? null : substr((string) $e->ends_on, 0, 10);
        if (($ends !== null && $to > $ends && ($data['service_to'] ?? null) !== null) || ($ends !== null && $from > $ends) || $to < $starts) {
            throw new AyniException('business_rule_violated', 422, (string) trans('contractors.outside_engagement'), [], ['rule' => 'engagement_expired']);
        }
    }

    private function assertUnique(string $contractorId, ?string $series, string $number, ?string $exceptId): void
    {
        $q = DB::table('contractor_invoices')->where('contractor_id', $contractorId)->where('invoice_number', $number)
            ->where(fn ($w) => $series === null ? $w->whereNull('invoice_series') : $w->where('invoice_series', $series));
        if ($exceptId !== null) {
            $q->where('id', '<>', $exceptId);
        }
        if ($q->exists()) {
            throw new AyniException('duplicate_invoice', 409, (string) trans('contractors.duplicate_invoice'));
        }
    }

    public function runningApproval(string $id): ?string
    {
        $v = DB::table('workflow_instances')->where('subject_type', self::SUBJECT_TYPE)->where('subject_id', $id)
            ->whereIn('status', ['pending', 'running', 'escalated'])->orderByDesc('started_at')->value('id');

        return $v === null ? null : (string) $v;
    }

    private function hasFlow(): bool
    {
        return DB::table('workflow_definitions')->where('kind', 'approval')->where('subject_type', self::SUBJECT_TYPE)
            ->where('status', 'active')->whereNotNull('current_version_id')->whereNull('deleted_at')->exists();
    }

    /** @return array{name: string, mime: string, contents: string} */
    public function file(string $id, ?string $userId): array
    {
        $fileId = DB::table('contractor_invoices')->where('id', $id)->value('file_id');
        if ($fileId === null) {
            throw new AyniException('no_file', 409, (string) trans('contractors.no_file'));
        }
        $this->audit->record('contractor_invoice.file_downloaded', 'contractor_invoice', $id, null, ['file_id' => (string) $fileId]);

        return $this->files->contentsForDownload((string) $fileId, null, $userId);
    }

    private function lock(string $id): \stdClass
    {
        $i = DB::table('contractor_invoices')->where('id', $id)->lockForUpdate()->first();
        if ($i === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $i;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function auditable(array $data): array
    {
        $map = ['gross_amount' => 'gross', 'withholding_amount' => 'withholding', 'net_amount' => 'net'];
        foreach ($map as $from => $to) {
            if (array_key_exists($from, $data)) {
                $data[$to] = (string) $data[$from];
                unset($data[$from]);
            }
        }

        return $data;
    }

    private function number(?string $series, string $number): string
    {
        return $series === null ? $number : $series.'-'.$number;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        $row = $this->baseQuery()->where('i.id', $id)->first();
        if ($row === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $this->present($row, true);
    }

    public function baseQuery(): Builder
    {
        return DB::table('contractor_invoices AS i')->join('contractors AS c', 'c.id', '=', 'i.contractor_id')
            ->join('contractor_engagements AS e', 'e.id', '=', 'i.contractor_engagement_id')->leftJoin('people AS p', 'p.id', '=', 'c.person_id')
            ->leftJoin('payroll_payment_items AS pi', 'pi.id', '=', 'i.payroll_payment_item_id')
            ->select(['i.*', 'c.legal_entity_id', 'c.business_name', 'c.person_id', 'e.title AS engagement_title', 'e.responsible_user_id', 'p.first_names', 'p.paternal_surname',
                'pi.payroll_payment_batch_id']);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $i, bool $detail): array
    {
        $cur = trim((string) $i->currency);
        $flow = $detail ? $this->runningApproval((string) $i->id) : null;
        $detailJson = $i->withholding_detail === null ? null : json_decode((string) $i->withholding_detail, true);
        $out = [
            'id' => (string) $i->id, 'contractor_id' => (string) $i->contractor_id, 'contractor_engagement_id' => (string) $i->contractor_engagement_id,
            'contractor_name' => (string) ($i->business_name ?? trim(($i->first_names ?? '').' '.($i->paternal_surname ?? ''))),
            'engagement_title' => $i->engagement_title ?? null, 'legal_entity_id' => (string) $i->legal_entity_id,
            'responsible_user_id' => $i->responsible_user_id === null ? null : (string) $i->responsible_user_id,
            'invoice_series' => $i->invoice_series, 'invoice_number' => (string) $i->invoice_number,
            'number' => $this->number($i->invoice_series === null ? null : (string) $i->invoice_series, (string) $i->invoice_number),
            'issued_on' => substr((string) $i->issued_on, 0, 10), 'period_code' => $i->period_code,
            'service_from' => $i->service_from === null ? null : substr((string) $i->service_from, 0, 10),
            'service_to' => $i->service_to === null ? null : substr((string) $i->service_to, 0, 10), 'description' => $i->description,
            'gross' => ['amount' => (string) BigDecimal::of((string) $i->gross_amount)->toScale(2), 'currency' => $cur],
            'withholding' => ['amount' => (string) BigDecimal::of((string) $i->withholding_amount)->toScale(2), 'currency' => $cur],
            'net' => ['amount' => (string) BigDecimal::of((string) $i->net_amount)->toScale(2), 'currency' => $cur],
            'withholding_rate' => $i->withholding_rate === null ? null : (string) BigDecimal::of((string) $i->withholding_rate)->stripTrailingZeros(),
            'withholding_applies' => is_array($detailJson) ? (bool) ($detailJson['applies'] ?? false) : false,
            'withholding_reason' => is_array($detailJson) ? ($detailJson['reason'] ?? null) : null,
            'pending_validation' => is_array($detailJson) && ($detailJson['pending_validation'] ?? []) !== [],
            'has_file' => $i->file_id !== null, 'status' => (string) $i->status,
            'approved_by_user_id' => $i->approved_by_user_id === null ? null : (string) $i->approved_by_user_id,
            'approved_at' => $i->approved_at === null ? null : CarbonImmutable::parse((string) $i->approved_at)->toIso8601String(), 'rejection_reason' => $i->rejection_reason, 'void_reason' => $i->void_reason,
            'paid_on' => $i->paid_on === null ? null : substr((string) $i->paid_on, 0, 10), 'payment_reference' => $i->payment_reference,
            'payment_batch_id' => ($i->payroll_payment_batch_id ?? null) === null ? null : (string) $i->payroll_payment_batch_id,
            'managed_by_flow' => $flow !== null,
            'allowed_actions' => $flow !== null ? array_values(array_intersect($this->machine->allowedActions((string) $i->status), ['void'])) : $this->machine->allowedActions((string) $i->status),
        ];
        if ($detail) {
            $out['withholding_detail'] = is_array($detailJson) ? $detailJson : null;
            $out['approval'] = $flow === null ? null : $this->approvals->summary($flow);
        }

        return $out;
    }
}
