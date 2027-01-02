<?php

namespace App\Modules\Compliance\Application;

use App\Modules\Compliance\Domain\MailboxNoticeStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CUM-7 · Bandeja de la casilla electrónica (ME-45). Cada notificación se registra con el instante de su depósito
 * (RN-CUM-15): surte efectos ese día o el primer hábil siguiente, y el plazo que fija el documento corre desde el día
 * hábil siguiente a los efectos, con el calendario de la empresa. El plazo corre aunque nadie la abra (RN-CUM-08) y
 * queda como plazo legal en curso (compliance_deadlines) con el valor con que se calculó.
 *
 * La revisión diaria de la casilla se asienta en el libro (cadena mailbox:{empresa}); cada día hábil sin revisión
 * alerta al responsable y, al segundo, al administrador (RN-CUM-16). Responder exige el documento de respuesta y su
 * cargo de presentación; ambos quedan archivados con la notificación.
 */
final class MailboxNotices
{
    public const KINDS = ['information_requirement', 'appearance_summons', 'inspection_measure', 'infraction_record', 'charges', 'final_report', 'resolution', 'coercive', 'other'];

    public function __construct(
        private readonly ComplianceAccess $access,
        private readonly BusinessCalendar $calendar,
        private readonly ComplianceLedger $ledger,
        private readonly ParameterResolver $parameters,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly M $machine,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = $this->base()->whereIn('n.legal_entity_id', $this->access->entities($userId, 'compliance.notices.view') ?: ['00000000-0000-0000-0000-000000000000']);
        if (is_string($filters['legal_entity_id'] ?? null) && $filters['legal_entity_id'] !== '') {
            $q->where('n.legal_entity_id', $filters['legal_entity_id']);
        }
        if (is_string($filters['status'] ?? null) && $filters['status'] !== '') {
            $q->where('n.status', $filters['status']);
        }

        return array_values($q->orderByRaw("n.status = 'archived'")->orderBy('n.due_on')->get()->map(fn (\stdClass $n): array => $this->present($n))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        return $this->present($this->find($userId, $id, 'compliance.notices.view'));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, array $input): array
    {
        $entity = is_string($input['legal_entity_id'] ?? null) ? $input['legal_entity_id'] : '';
        if ($entity === '' || ! DB::table('legal_entities')->where('id', $entity)->whereNull('deleted_at')->exists()) {
            throw ComplianceAccess::invalid('legal_entity_id', (string) trans('compliance.errors.legal_entity'));
        }
        if (! $this->access->reachesEntity($userId, 'compliance.notices.create', $entity)) {
            throw ComplianceAccess::notFound();
        }
        $reference = is_string($input['notice_reference'] ?? null) ? trim($input['notice_reference']) : '';
        if ($reference === '') {
            throw ComplianceAccess::invalid('notice_reference', (string) trans('compliance.errors.reference'));
        }
        $deposited = is_string($input['deposited_at'] ?? null) ? $input['deposited_at'] : '';
        try {
            $depositedAt = CarbonImmutable::parse($deposited);
        } catch (\Throwable) {
            $depositedAt = null;
        }
        if ($deposited === '' || $depositedAt === null || ! str_contains($deposited, 'T') && ! str_contains($deposited, ' ')) {
            throw ComplianceAccess::invalid('deposited_at', (string) trans('compliance.errors.deposited_at'));
        }
        $kind = $input['notice_kind'] ?? 'other';
        if (! is_string($kind) || ! in_array($kind, self::KINDS, true)) {
            throw ComplianceAccess::invalid('notice_kind', (string) trans('compliance.errors.notice_kind'));
        }
        $authority = in_array($input['authority'] ?? 'sunafil', ['sunafil', 'mtpe', 'sunat', 'other'], true) ? (string) ($input['authority'] ?? 'sunafil') : 'sunafil';
        $dayKind = ($input['response_day_kind'] ?? 'business') === 'calendar' ? 'calendar' : 'business';
        $days = $input['response_days'] ?? $this->parameters->value('cumplimiento.casilla_plazo_respuesta_dias_habiles', $entity);
        if (! is_numeric($days) || (int) $days < 1 || (int) $days > 365) {
            throw ComplianceAccess::invalid('response_days', (string) trans('compliance.errors.response_days'));
        }
        if (DB::table('mailbox_notices')->where('legal_entity_id', $entity)->where('authority', $authority)->where('notice_reference', $reference)->exists()) {
            throw ComplianceAccess::conflict('duplicate_notice', (string) trans('compliance.errors.duplicate_notice'));
        }
        $responsible = $input['responsible_user_id'] ?? null;
        if ($responsible !== null && (! is_string($responsible) || ! DB::table('users')->where('id', $responsible)->where('status', 'active')->exists())) {
            throw ComplianceAccess::invalid('responsible_user_id', (string) trans('compliance.errors.responsible'));
        }
        $local = $depositedAt->setTimezone((string) (DB::table('legal_entities')->where('id', $entity)->value('timezone') ?: config('app.timezone')))->toDateString();
        $effective = $this->calendar->onOrNext($entity, $local);
        $due = $dayKind === 'business' ? $this->calendar->addBusinessDays($entity, $effective, (int) $days) : CarbonImmutable::parse($effective)->addDays((int) $days)->toDateString();
        $content = is_string($input['content'] ?? null) ? $input['content'] : null;

        $id = DB::transaction(function () use ($userId, $entity, $authority, $reference, $depositedAt, $local, $effective, $due, $kind, $days, $dayKind, $responsible, $input, $content): string {
            $id = (string) DB::table('mailbox_notices')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $entity, 'authority' => $authority,
                'notice_reference' => mb_substr($reference, 0, 120), 'received_on' => $local, 'deposited_at' => $depositedAt, 'effective_on' => $effective, 'due_on' => $due,
                'notice_kind' => $kind, 'response_days' => (string) $days, 'response_day_kind' => $dayKind, 'responsible_user_id' => $responsible,
                'subject' => is_string($input['subject'] ?? null) ? mb_substr($input['subject'], 0, 500) : null,
                'document_id' => is_string($input['document_id'] ?? null) ? $input['document_id'] : null, 'captured_by_user_id' => $userId,
                'content_sha256' => $content === null ? null : hash('sha256', $content), 'status' => $responsible === null ? 'new' : 'assigned']);
            $deadline = (string) DB::table('compliance_deadlines')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $entity,
                'subject_type' => 'mailbox_notice', 'subject_id' => $id, 'deadline_code' => 'mailbox_response', 'parameter_code' => 'cumplimiento.casilla_plazo_respuesta_dias_habiles',
                'parameter_value' => (string) $days, 'day_kind' => $dayKind, 'starts_at' => CarbonImmutable::parse($effective)->startOfDay(),
                'due_at' => CarbonImmutable::parse($due)->endOfDay(), 'responsible_user_id' => $responsible, 'status' => 'running']);
            $this->ledger->append('mailbox:'.$entity, 'notice.registered', 'mailbox_notice', $id,
                ['notice_reference' => $reference, 'authority' => $authority, 'deposited_at' => $depositedAt->utc()->format('Y-m-d\TH:i:s\Z'),
                    'effective_on' => $effective, 'due_on' => $due, 'response_days' => (int) $days, 'day_kind' => $dayKind, 'deadline_id' => $deadline], 'user', $userId);
            $this->outbox->record(DomainEventTypes::AUTHORITY_REQUEST_REGISTERED, 'mailbox_notice', $id,
                ['notice_id' => $id, 'legal_entity_id' => $entity, 'deposited_at' => $depositedAt->utc()->toIso8601String(), 'due_on' => $due]);
            $this->audit->record('compliance.notice_registered', 'SunafilNotice', $id, null, ['notice_reference' => $reference, 'due_on' => $due]);

            return $id;
        });
        if ($responsible !== null) {
            $this->notifyResponsible($id);
        }

        return $this->show($userId, $id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $userId, string $id, array $input): array
    {
        $n = $this->find($userId, $id, 'compliance.notices.update');
        $this->machine->getNextState((string) $n->status, M::UPDATE);
        $changes = [];
        foreach (['subject' => 500, 'close_reason' => 2000] as $f => $len) {
            if (array_key_exists($f, $input) && $f !== 'close_reason') {
                $changes[$f] = is_string($input[$f]) ? mb_substr($input[$f], 0, $len) : null;
            }
        }
        if (array_key_exists('document_id', $input)) {
            $changes['document_id'] = is_string($input['document_id']) ? $input['document_id'] : null;
        }
        if ($changes === []) {
            throw ComplianceAccess::invalid('subject', (string) trans('compliance.errors.nothing_to_update'));
        }
        DB::table('mailbox_notices')->where('id', $id)->update($changes);
        $this->audit->record('compliance.notice_updated', 'SunafilNotice', $id, array_intersect_key((array) $n, $changes), $changes);

        return $this->show($userId, $id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function assign(string $userId, string $id, array $input): array
    {
        $n = $this->find($userId, $id, 'compliance.notices.assign');
        $responsible = $input['responsible_user_id'] ?? null;
        if (! is_string($responsible) || ! DB::table('users')->where('id', $responsible)->where('status', 'active')->whereNull('deleted_at')->exists()) {
            throw ComplianceAccess::invalid('responsible_user_id', (string) trans('compliance.errors.responsible'));
        }
        $to = $this->machine->getNextState((string) $n->status, M::ASSIGN);
        DB::transaction(function () use ($id, $to, $responsible, $n, $userId): void {
            DB::table('mailbox_notices')->where('id', $id)->update(['status' => $to, 'responsible_user_id' => $responsible]);
            DB::table('compliance_deadlines')->where('subject_type', 'mailbox_notice')->where('subject_id', $id)->update(['responsible_user_id' => $responsible]);
            $this->ledger->append('mailbox:'.$n->legal_entity_id, 'notice.assigned', 'mailbox_notice', $id, ['responsible_user_id' => $responsible, 'status' => $to], 'user', $userId);
            $this->audit->record('compliance.notice_assigned', 'SunafilNotice', $id, ['responsible_user_id' => $n->responsible_user_id], ['responsible_user_id' => $responsible]);
        });
        $this->notifyResponsible($id);

        return $this->show($userId, $id);
    }

    /** @return array<string, mixed> */
    public function prepare(string $userId, string $id): array
    {
        $n = $this->find($userId, $id, 'compliance.notices.update');
        $to = $this->machine->getNextState((string) $n->status, M::PREPARE);
        DB::transaction(function () use ($id, $to, $n, $userId): void {
            DB::table('mailbox_notices')->where('id', $id)->update(['status' => $to, 'read_at' => $n->read_at ?? now()]);
            $this->ledger->append('mailbox:'.$n->legal_entity_id, 'notice.in_preparation', 'mailbox_notice', $id, ['status' => $to], 'user', $userId);
        });

        return $this->show($userId, $id);
    }

    /**
     * Respuesta enviada: exige el documento de respuesta y el cargo de presentación (se archivan con la notificación).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function answer(string $userId, string $id, array $input): array
    {
        $n = $this->find($userId, $id, 'compliance.notices.answer');
        foreach (['response_document_id', 'receipt_document_id'] as $f) {
            if (! is_string($input[$f] ?? null) || ! DB::table('documents')->where('id', $input[$f])->whereNull('deleted_at')->exists()) {
                throw ComplianceAccess::invalid($f, (string) trans('compliance.errors.'.$f));
            }
        }
        $to = $this->machine->getNextState((string) $n->status, M::ANSWER);
        $late = (string) $n->status === 'overdue';
        DB::transaction(function () use ($id, $to, $input, $n, $userId, $late): void {
            DB::table('mailbox_notices')->where('id', $id)->update(['status' => $to, 'response_document_id' => $input['response_document_id'],
                'receipt_document_id' => $input['receipt_document_id'], 'answered_at' => now()]);
            DB::table('compliance_deadlines')->where('subject_type', 'mailbox_notice')->where('subject_id', $id)->update(['met_at' => now(), 'status' => $late ? 'met_late' : 'met']);
            $this->ledger->append('mailbox:'.$n->legal_entity_id, 'notice.answered', 'mailbox_notice', $id,
                ['response_document_id' => $input['response_document_id'], 'receipt_document_id' => $input['receipt_document_id'], 'late' => $late], 'user', $userId);
            $this->audit->record('compliance.notice_answered', 'SunafilNotice', $id, ['status' => $n->status], ['status' => $to]);
        });

        return $this->show($userId, $id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function close(string $userId, string $id, array $input): array
    {
        $n = $this->find($userId, $id, 'compliance.notices.close');
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ((string) $n->status === 'overdue' && $reason === '') {
            throw ComplianceAccess::invalid('reason', (string) trans('compliance.errors.close_reason'));
        }
        $to = $this->machine->getNextState((string) $n->status, M::CLOSE);
        DB::transaction(function () use ($id, $to, $reason, $n, $userId): void {
            DB::table('mailbox_notices')->where('id', $id)->update(['status' => $to, 'closed_at' => now(), 'close_reason' => $reason === '' ? null : mb_substr($reason, 0, 2000)]);
            $this->ledger->append('mailbox:'.$n->legal_entity_id, 'notice.closed', 'mailbox_notice', $id, ['reason' => $reason === '' ? null : $reason], 'user', $userId);
        });

        return $this->show($userId, $id);
    }

    /**
     * Revisión diaria de la casilla de una empresa (RN-CUM-16), asentada en el libro.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function check(string $userId, array $input): array
    {
        $entity = is_string($input['legal_entity_id'] ?? null) ? $input['legal_entity_id'] : '';
        if ($entity === '' || ! DB::table('legal_entities')->where('id', $entity)->whereNull('deleted_at')->exists()) {
            throw ComplianceAccess::invalid('legal_entity_id', (string) trans('compliance.errors.legal_entity'));
        }
        if (! $this->access->reachesEntity($userId, 'compliance.notices.update', $entity)) {
            throw ComplianceAccess::notFound();
        }
        $found = (int) ($input['notices_found'] ?? 0);
        $entry = DB::transaction(fn (): array => $this->ledger->append('mailbox:'.$entity, 'mailbox.checked', 'legal_entity', $entity,
            ['checked_on' => LocalDate::string(), 'notices_found' => max(0, $found)], 'user', $userId));

        return ['legal_entity_id' => $entity, 'checked_on' => LocalDate::string(), 'checked_at' => now()->toIso8601String(), 'notices_found' => max(0, $found), 'ledger_seq' => $entry['seq']];
    }

    /**
     * Últimas revisiones de la casilla por empresa.
     *
     * @return list<array<string, mixed>>
     */
    public function checks(string $userId, ?string $entityId): array
    {
        $out = [];
        foreach ($this->access->entities($userId, 'compliance.notices.view') as $entity) {
            if ($entityId !== null && $entity !== $entityId) {
                continue;
            }
            $last = DB::table('compliance_ledger_entries as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_user_id')->where('e.chain_key', 'mailbox:'.$entity)
                ->where('e.entry_type', 'mailbox.checked')->orderByDesc('e.seq')->first(['e.occurred_at', 'u.display_name']);
            $out[] = ['legal_entity_id' => $entity, 'last_checked_at' => $last === null ? null : (string) $last->occurred_at, 'checked_by' => $last?->display_name,
                'checked_today' => $last !== null && substr((string) $last->occurred_at, 0, 10) === LocalDate::string()];
        }

        return $out;
    }

    /**
     * Barrido diario: vence los requerimientos sin respuesta, avisa antes del vencimiento (una vez) y alerta la falta de
     * revisión diaria (RN-CUM-08, RN-CUM-16). Idempotente por día.
     *
     * @return array{overdue: int, due_alerts: int, unchecked_alerts: int}
     */
    public function sweep(string $today): array
    {
        $stats = ['overdue' => 0, 'due_alerts' => 0, 'unchecked_alerts' => 0];
        foreach (DB::table('mailbox_notices')->whereIn('status', ['new', 'assigned', 'in_preparation'])->whereNotNull('due_on')->get() as $n) {
            if ((string) $n->due_on < $today) {
                DB::transaction(function () use ($n): void {
                    DB::table('mailbox_notices')->where('id', $n->id)->update(['status' => $this->machine->getNextState((string) $n->status, M::EXPIRE)]);
                    DB::table('compliance_deadlines')->where('subject_type', 'mailbox_notice')->where('subject_id', $n->id)->update(['status' => 'overdue']);
                    $this->ledger->append('mailbox:'.$n->legal_entity_id, 'notice.overdue', 'mailbox_notice', (string) $n->id, ['due_on' => (string) $n->due_on]);
                });
                $this->send('compliance.notice_overdue', $n);
                $stats['overdue']++;

                continue;
            }
            $notice = (int) ($this->parameters->value('cumplimiento.casilla_aviso_dias_habiles', (string) $n->legal_entity_id) ?? 2);
            $left = $this->calendar->businessDaysUntil((string) $n->legal_entity_id, $today, (string) $n->due_on);
            $alerted = DB::table('compliance_ledger_entries')->where('chain_key', 'mailbox:'.$n->legal_entity_id)->where('subject_id', $n->id)->where('entry_type', 'notice.due_alerted')->exists();
            if ($left <= $notice && ! $alerted) {
                DB::transaction(function () use ($n, $left): void {
                    $this->ledger->append('mailbox:'.$n->legal_entity_id, 'notice.due_alerted', 'mailbox_notice', (string) $n->id, ['business_days_left' => $left]);
                    $this->outbox->record(DomainEventTypes::AUTHORITY_REQUEST_DUE, 'mailbox_notice', (string) $n->id, ['notice_id' => (string) $n->id, 'due_on' => (string) $n->due_on]);
                });
                $this->send('compliance.notice_due', $n);
                $stats['due_alerts']++;
            }
        }
        // Revisión diaria: el día hábil anterior sin revisión alerta al responsable; dos seguidos, también al administrador.
        foreach (DB::table('legal_entities')->whereNull('deleted_at')->get(['id', 'legal_name']) as $e) {
            if (! $this->calendar->isBusinessDay((string) $e->id, $today) || ! DB::table('compliance_ledger_entries')->where('chain_key', 'mailbox:'.$e->id)->exists()
                && ! DB::table('mailbox_notices')->where('legal_entity_id', $e->id)->exists()) {
                continue;
            }
            $missed = 0;
            $day = CarbonImmutable::parse($today);
            for ($i = 0; $i < 10 && $missed < 2; $i++) {
                $day = $day->subDay();
                if (! $this->calendar->isBusinessDay((string) $e->id, $day->toDateString())) {
                    continue;
                }
                $checked = DB::table('compliance_ledger_entries')->where('chain_key', 'mailbox:'.$e->id)->where('entry_type', 'mailbox.checked')
                    ->whereRaw('(occurred_at AT TIME ZONE ?)::date = ?', [LocalDate::timezone(), $day->toDateString()])->exists();
                if ($checked) {
                    break;
                }
                $missed++;
            }
            if ($missed === 0) {
                continue;
            }
            $users = $this->access->usersWith('compliance.notices.answer');
            if ($missed >= 2) {
                $users = array_values(array_unique(array_merge($users, $this->access->usersWith('org.legal_entities.update'))));
            }
            $stats['unchecked_alerts'] += $this->notifier->notify('compliance.mailbox_unchecked', $users, ['company' => (string) $e->legal_name, 'days' => $missed], 'legal_entity', (string) $e->id) > 0 ? 1 : 0;
        }

        return $stats;
    }

    private function notifyResponsible(string $id): void
    {
        $n = DB::table('mailbox_notices')->where('id', $id)->first();
        if ($n !== null && $n->responsible_user_id !== null) {
            $this->send('compliance.notice_assigned', $n);
        }
    }

    private function send(string $category, \stdClass $n): void
    {
        $users = $n->responsible_user_id !== null ? [(string) $n->responsible_user_id] : $this->access->usersWith('compliance.notices.assign');
        if ($category === 'compliance.notice_overdue') {
            $users = array_values(array_unique(array_merge($users, $this->access->usersWith('compliance.notices.assign'))));
        }
        $this->notifier->notify($category, $users, ['reference' => (string) $n->notice_reference, 'company' => (string) DB::table('legal_entities')->where('id', $n->legal_entity_id)->value('legal_name'),
            'due_on' => (string) $n->due_on], 'mailbox_notice', (string) $n->id);
    }

    private function find(string $userId, string $id, string $permission): \stdClass
    {
        $n = $this->base()->where('n.id', $id)->first();
        if ($n === null || ! $this->access->reachesEntity($userId, $permission, (string) $n->legal_entity_id)) {
            throw ComplianceAccess::notFound();
        }

        return $n;
    }

    private function base(): Builder
    {
        return DB::table('mailbox_notices as n')->join('legal_entities as le', 'le.id', '=', 'n.legal_entity_id')->leftJoin('users as u', 'u.id', '=', 'n.responsible_user_id')
            ->select(['n.*', 'le.legal_name', 'u.display_name as responsible_name']);
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $n): array
    {
        $today = LocalDate::string();
        $left = $n->due_on === null || in_array((string) $n->status, ['answered', 'archived'], true) ? null
            : $this->calendar->businessDaysUntil((string) $n->legal_entity_id, $today, (string) $n->due_on);

        return ['id' => (string) $n->id, 'legal_entity_id' => (string) $n->legal_entity_id, 'legal_entity_name' => (string) $n->legal_name, 'authority' => (string) $n->authority,
            'notice_reference' => (string) $n->notice_reference, 'notice_kind' => $n->notice_kind, 'subject' => $n->subject,
            'deposited_at' => $n->deposited_at === null ? null : CarbonImmutable::parse((string) $n->deposited_at)->toIso8601String(),
            'received_on' => (string) $n->received_on, 'effective_on' => $n->effective_on, 'due_on' => $n->due_on, 'business_days_left' => $left,
            'response_days' => $n->response_days === null ? null : (int) $n->response_days, 'response_day_kind' => $n->response_day_kind,
            'responsible_user_id' => $n->responsible_user_id, 'responsible_name' => $n->responsible_name, 'document_id' => $n->document_id,
            'response_document_id' => $n->response_document_id, 'receipt_document_id' => $n->receipt_document_id,
            'answered_at' => $n->answered_at === null ? null : (string) $n->answered_at, 'closed_at' => $n->closed_at === null ? null : (string) $n->closed_at,
            'close_reason' => $n->close_reason, 'status' => (string) $n->status, 'allowed_actions' => $this->machine->allowedActions((string) $n->status)];
    }
}
