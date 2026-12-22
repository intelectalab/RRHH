<?php

namespace App\Modules\Sst\Application;

use App\Modules\Sst\Domain\MeetingStateMachine as M;
use App\Shared\Audit\AuditLogger;
use App\Shared\Compliance\ComplianceLedger;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * SST-11 · Sesiones del comité, quórum y libro de actas (ME-47).
 *
 * - El quórum es la mitad más uno de los miembros titulares vigentes. RN-SST-16 · Sin quórum, la sesión se
 *   reprograma dentro de sst_sin_quorum_reprogramacion_dias y la nueva sesiona con los asistentes.
 * - RN-SST-18 · Firmada por todos los asistentes, el acta queda en el libro inalterable con su huella y ya no se edita;
 *   sus acuerdos se vuelven tareas con responsable y plazo (SST-7).
 * - RN-SST-17 · Un mes sin sesión ordinaria deja la obligación del comité en incumplimiento, con explicación.
 * - RN-SST-19 · Las inasistencias consecutivas o alternas (parámetros) proponen la vacancia del miembro.
 */
final class Meetings
{
    public const OBLIGATION = 'sst_monthly_session';

    private M $machine;

    public function __construct(
        private readonly SstSupport $support,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly ComplianceLedger $ledger,
    ) {
        $this->machine = new M;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters, string $userId): array
    {
        $q = DB::table('sst_committee_meetings');
        foreach (['sst_committee_id', 'status', 'kind'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }
        $this->scopeToMember($q, $userId);

        return array_values($q->orderByDesc('held_on')->limit(500)->get()->map(fn (\stdClass $m): array => $this->present($m, false))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, ?string $userId = null): array
    {
        $m = $this->find($id);
        if ($userId !== null && ! $this->visibleTo($m, $userId)) {
            throw SstSupport::notFound();
        }

        return $this->present($m, true);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function create(array $in): array
    {
        $committee = (string) SstSupport::ref('sst_committees', $in['sst_committee_id'] ?? null, 'sst_committee_id', true);
        if (DB::table('sst_committees')->where('id', $committee)->value('status') !== 'active') {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.committees.expired'));
        }
        $row = ['sst_committee_id' => $committee, 'held_on' => (string) SstSupport::date($in['held_on'] ?? null, 'held_on', true),
            'kind' => (string) SstSupport::enum($in, 'kind', ['ordinary', 'extraordinary'], false, 'ordinary'), 'agenda' => SstSupport::text($in, 'agenda')];

        return DB::transaction(function () use ($row): array {
            $id = (string) DB::table('sst_committee_meetings')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'status' => 'scheduled'] + $row);
            $this->audit->record('sst_meeting.scheduled', 'sst_committee_meeting', $id, null, $row);

            return $this->show($id);
        });
    }

    /**
     * Edita fecha o agenda antes de sesionar.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function update(string $id, array $in): array
    {
        $m = $this->find($id);
        if (! in_array((string) $m->status, ['scheduled', 'called'], true)) {
            throw SstSupport::conflict('invalid_transition', (string) trans('sst.meetings.not_editable'));
        }
        $row = [];
        if (array_key_exists('held_on', $in)) {
            $row['held_on'] = SstSupport::date($in['held_on'], 'held_on', true);
        }
        if (array_key_exists('agenda', $in)) {
            $row['agenda'] = SstSupport::text($in, 'agenda');
        }
        if ($row !== []) {
            DB::transaction(function () use ($id, $m, $row): void {
                DB::table('sst_committee_meetings')->where('id', $id)->update($row);
                $this->audit->record('sst_meeting.updated', 'sst_committee_meeting', $id, ['held_on' => $m->held_on, 'agenda' => $m->agenda], $row);
            });
        }

        return $this->show($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function call(string $id): array
    {
        $m = $this->find($id);
        $to = $this->machine->getNextState((string) $m->status, M::CALL);
        DB::transaction(function () use ($id, $m, $to): void {
            DB::table('sst_committee_meetings')->where('id', $id)->update(['status' => $to, 'called_on' => LocalDate::string()]);
            $this->audit->record('sst_meeting.called', 'sst_committee_meeting', $id, ['status' => $m->status], ['status' => $to]);
        });
        $users = [];
        foreach (Committees::activeMembers((string) $m->sst_committee_id) as $member) {
            $users = array_merge($users, SstSupport::usersOf((string) $member->employment_id));
        }
        $this->support->notify('sst.meeting_called', $users, ['date' => substr((string) $m->held_on, 0, 10), 'kind' => (string) trans('sst.meetings.kinds.'.$m->kind)], 'sst_committee_meeting', $id);

        return $this->show($id);
    }

    /**
     * Registra la sesión con la asistencia. Sin quórum responde 409 para que se registre la falta de quórum.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function recordSession(string $id, array $in): array
    {
        $m = $this->find($id);
        $to = $this->machine->getNextState((string) $m->status, M::RECORD_SESSION);
        $attendance = $this->attendance($m, $in['attendance'] ?? null);
        $present = count(array_filter($attendance, fn ($a) => in_array($a, ['present', 'replaced_by_alternate'], true)));
        $required = $this->quorumRequired($m);
        if ($present < $required) {
            throw SstSupport::conflict('no_quorum', (string) trans('sst.meetings.no_quorum', ['present' => $present, 'required' => $required]));
        }

        return DB::transaction(function () use ($id, $m, $to, $attendance, $present, $required): array {
            $this->writeAttendance($id, $attendance);
            DB::table('sst_committee_meetings')->where('id', $id)->update(['status' => $to, 'quorum_required' => $required, 'quorum_present' => $present, 'held_at' => now()]);
            $this->audit->record('sst_meeting.held', 'sst_committee_meeting', $id, ['status' => $m->status], ['status' => $to, 'quorum_required' => $required, 'quorum_present' => $present]);
            $this->proposeVacancies((string) $m->sst_committee_id);

            return $this->show($id);
        });
    }

    /**
     * RN-SST-16 · Sin quórum: deja constancia y programa la nueva sesión dentro del plazo del parámetro.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function recordNoQuorum(string $id, array $in): array
    {
        $m = $this->find($id);
        $to = $this->machine->getNextState((string) $m->status, M::RECORD_NO_QUORUM);
        $attendance = isset($in['attendance']) ? $this->attendance($m, $in['attendance']) : [];
        $days = $this->support->legalInt('sst_sin_quorum_reprogramacion_dias', substr((string) $m->held_on, 0, 10));
        $base = CarbonImmutable::parse(substr((string) $m->held_on, 0, 10));
        $limit = $days === null ? null : $base->addDays($days)->toDateString();
        $newDate = SstSupport::date($in['rescheduled_on'] ?? null, 'rescheduled_on') ?? $limit ?? $base->addWeek()->toDateString();
        if ($newDate <= $base->toDateString() || ($limit !== null && $newDate > $limit)) {
            throw SstSupport::invalid('rescheduled_on', (string) trans('sst.meetings.reschedule_range', ['days' => $days ?? '-']));
        }

        return DB::transaction(function () use ($id, $m, $to, $attendance, $newDate): array {
            $this->writeAttendance($id, $attendance);
            DB::table('sst_committee_meetings')->where('id', $id)->update(['status' => $to, 'quorum_required' => $this->quorumRequired($m),
                'quorum_present' => count(array_filter($attendance, fn ($a) => $a === 'present'))]);
            $new = (string) DB::table('sst_committee_meetings')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'sst_committee_id' => $m->sst_committee_id,
                'held_on' => $newDate, 'kind' => $m->kind, 'agenda' => $m->agenda, 'status' => 'scheduled', 'rescheduled_from_meeting_id' => $id]);
            $this->audit->record('sst_meeting.no_quorum', 'sst_committee_meeting', $id, ['status' => $m->status], ['status' => $to, 'rescheduled_meeting_id' => $new, 'rescheduled_on' => $newDate]);
            $this->proposeVacancies((string) $m->sst_committee_id);

            return $this->show($id) + ['rescheduled_meeting_id' => $new];
        });
    }

    /**
     * Redacta (o corrige) el acta y sus acuerdos mientras no esté firmada.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function draftMinutes(string $id, array $in): array
    {
        $m = $this->find($id);
        $to = $this->machine->getNextState((string) $m->status, M::DRAFT_MINUTES);
        $text = (string) SstSupport::text($in, 'minutes_text', true, 50000);
        $agreements = $this->agreements($in['agreements'] ?? []);

        return DB::transaction(function () use ($id, $m, $to, $text, $agreements): array {
            DB::table('sst_committee_meetings')->where('id', $id)->update(['status' => $to, 'minutes_text' => $text, 'agreements' => json_encode($agreements)]);
            // Corregir el borrador anula las firmas que hubiera: se firma el texto final.
            DB::table('sst_committee_meeting_attendees')->where('sst_committee_meeting_id', $id)->update(['signed_minutes_at' => null]);
            $this->audit->record('sst_meeting.minutes_drafted', 'sst_committee_meeting', $id, ['status' => $m->status], ['status' => $to, 'agreements' => count($agreements)]);

            return $this->show($id);
        });
    }

    /**
     * Firma del acta por un asistente. Con la última firma, el acta queda en el libro inalterable y sus acuerdos se
     * vuelven tareas.
     *
     * @return array<string, mixed>
     */
    public function sign(string $id, string $userId): array
    {
        $m = $this->find($id);
        if ((string) $m->status !== 'minutes_drafted') {
            throw SstSupport::conflict('invalid_transition', (string) trans('errors.invalid_transition'));
        }
        $employment = SstSupport::employmentOfUser($userId);
        $attendee = $employment === null ? null : DB::table('sst_committee_meeting_attendees as a')->join('sst_committee_members as c', 'c.id', '=', 'a.sst_committee_member_id')
            ->where('a.sst_committee_meeting_id', $id)->where('c.employment_id', $employment)->whereIn('a.attendance', ['present', 'replaced_by_alternate'])->first(['a.id', 'a.signed_minutes_at']);
        if ($attendee === null) {
            throw SstSupport::conflict('not_attendee', (string) trans('sst.meetings.not_attendee'));
        }
        if ($attendee->signed_minutes_at !== null) {
            return $this->show($id);
        }

        return DB::transaction(function () use ($id, $m, $attendee, $userId): array {
            DB::table('sst_committee_meeting_attendees')->where('id', $attendee->id)->update(['signed_minutes_at' => now()]);
            $this->audit->record('sst_meeting.minutes_signed_by', 'sst_committee_meeting', $id, null, ['attendee_id' => (string) $attendee->id]);
            $pending = DB::table('sst_committee_meeting_attendees')->where('sst_committee_meeting_id', $id)->whereIn('attendance', ['present', 'replaced_by_alternate'])
                ->whereNull('signed_minutes_at')->count();
            if ($pending === 0) {
                $this->seal($id, $m, $userId);
            }

            return $this->show($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(string $id, ?string $reason): array
    {
        $m = $this->find($id);
        $to = $this->machine->getNextState((string) $m->status, M::CANCEL);
        if ($reason === null) {
            throw SstSupport::invalid('reason', (string) trans('sst.validation.reason_required'));
        }
        DB::transaction(function () use ($id, $m, $to, $reason): void {
            DB::table('sst_committee_meetings')->where('id', $id)->update(['status' => $to, 'cancel_reason' => $reason]);
            $this->audit->record('sst_meeting.cancelled', 'sst_committee_meeting', $id, ['status' => $m->status], ['status' => $to], $reason);
        });

        return $this->show($id);
    }

    /**
     * RN-SST-17 · Revisa el mes anterior de cada comité vigente y deja su obligación en cumplimiento o
     * incumplimiento, con explicación.
     *
     * @return array{checked: int, non_compliant: int}
     */
    public function monthlyCheck(?string $month = null): array
    {
        $start = CarbonImmutable::parse(($month ?? now()->subMonth()->format('Y-m')).'-01');
        $end = $start->endOfMonth()->toDateString();
        $checked = 0;
        $bad = 0;
        $committees = DB::table('sst_committees')->whereNull('deleted_at')->where('status', 'active')->whereIn('kind', ['committee', 'subcommittee'])
            ->where('term_start', '<=', $end)->get();
        foreach ($committees as $c) {
            $held = DB::table('sst_committee_meetings')->where('sst_committee_id', $c->id)->where('kind', 'ordinary')
                ->whereIn('status', ['held', 'minutes_drafted', 'minutes_signed'])->whereBetween('held_on', [$start->toDateString(), $end])->exists();
            $explanation = (string) trans($held ? 'sst.meetings.obligation_met' : 'sst.meetings.obligation_missed', ['month' => $start->format('Y-m')]);
            // CUM-2 · La obligación se identifica por empresa y clave (plantilla y, si el comité es de una sede, la sede).
            $key = self::OBLIGATION.($c->site_id === null ? '' : ':'.$c->site_id);
            $existing = DB::table('compliance_obligations')->where('legal_entity_id', $c->legal_entity_id)->where('obligation_key', $key)
                ->whereNull('deleted_at')->first();
            $row = ['applies' => true, 'applicability_explanation' => $explanation, 'status' => $held ? 'compliant' : 'non_compliant', 'last_checked_at' => now(),
                'next_review_on' => $start->addMonths(2)->startOfMonth()->toDateString()];
            DB::transaction(function () use ($existing, $row, $c, $key): void {
                if ($existing === null) {
                    $id = (string) DB::table('compliance_obligations')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'legal_entity_id' => $c->legal_entity_id,
                        'site_id' => $c->site_id, 'template_code' => self::OBLIGATION, 'obligation_key' => $key, 'name' => (string) trans('sst.meetings.obligation_name')] + $row);
                } else {
                    $id = (string) $existing->id;
                    DB::table('compliance_obligations')->where('id', $id)->update($row);
                }
                $this->audit->record('compliance_obligation.checked', 'compliance_obligation', $id, $existing === null ? null : ['status' => $existing->status], ['status' => $row['status']]);
            });
            $checked++;
            $bad += $held ? 0 : 1;
        }

        return ['checked' => $checked, 'non_compliant' => $bad];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(\stdClass $m, bool $detail): array
    {
        $out = [
            'id' => (string) $m->id, 'sst_committee_id' => (string) $m->sst_committee_id, 'held_on' => substr((string) $m->held_on, 0, 10), 'kind' => (string) $m->kind,
            'agenda' => $m->agenda, 'called_on' => $m->called_on === null ? null : substr((string) $m->called_on, 0, 10),
            'quorum_required' => $m->quorum_required === null ? null : (int) $m->quorum_required, 'quorum_present' => $m->quorum_present === null ? null : (int) $m->quorum_present,
            'rescheduled_from_meeting_id' => $m->rescheduled_from_meeting_id === null ? null : (string) $m->rescheduled_from_meeting_id,
            'minutes_hash' => $m->minutes_hash, 'minutes_ledger_entry_id' => $m->minutes_ledger_entry_id === null ? null : (string) $m->minutes_ledger_entry_id,
            'cancel_reason' => $m->cancel_reason, 'status' => (string) $m->status,
            'allowed_actions' => $this->machine->allowedActions((string) $m->status),
            'created_at' => $m->created_at, 'updated_at' => $m->updated_at,
        ];
        if ($detail) {
            $out['minutes_text'] = $m->minutes_text;
            $out['agreements'] = $m->agreements === null ? [] : json_decode((string) $m->agreements, true);
            $out['attendees'] = array_values(DB::table('sst_committee_meeting_attendees as a')->join('sst_committee_members as c', 'c.id', '=', 'a.sst_committee_member_id')
                ->where('a.sst_committee_meeting_id', $m->id)->orderBy('a.created_at')->get(['a.sst_committee_member_id', 'a.attendance', 'a.signed_minutes_at', 'c.employment_id', 'c.represents', 'c.role'])
                ->map(fn (\stdClass $a): array => ['member_id' => (string) $a->sst_committee_member_id, 'employment_id' => (string) $a->employment_id,
                    'person_name' => SstSupport::personName((string) $a->employment_id), 'represents' => (string) $a->represents, 'role' => (string) $a->role,
                    'attendance' => (string) $a->attendance, 'signed_minutes_at' => $a->signed_minutes_at])->all());
        }

        return $out;
    }

    public function find(string $id): \stdClass
    {
        $m = SstSupport::isUuid($id) ? DB::table('sst_committee_meetings')->where('id', $id)->first() : null;
        if ($m === null) {
            throw SstSupport::notFound();
        }

        return $m;
    }

    /** Sin alcance de organización (p. ej. colaborador): solo las sesiones de los comités de los que es miembro. */
    private function scopeToMember(Builder $q, string $userId): void
    {
        if ($this->support->has($userId, 'sst.committee_meetings.create') || $this->support->has($userId, 'sst.committees.update')
            || $this->support->has($userId, 'sst.records.export')) {
            return;
        }
        $employment = SstSupport::employmentOfUser($userId);
        $q->whereIn('sst_committee_id', DB::table('sst_committee_members')->where('employment_id', $employment ?? '00000000-0000-0000-0000-000000000000')->select('sst_committee_id'));
    }

    private function visibleTo(\stdClass $m, string $userId): bool
    {
        $q = DB::table('sst_committee_meetings')->where('id', $m->id);
        $this->scopeToMember($q, $userId);

        return $q->exists();
    }

    private function quorumRequired(\stdClass $m): int
    {
        $titular = count(array_filter(Committees::activeMembers((string) $m->sst_committee_id, substr((string) $m->held_on, 0, 10)), fn ($x) => $x->role !== 'alternate'));
        // RN-SST-16 · La sesión reprogramada por falta de quórum sesiona con los asistentes.
        if ($m->rescheduled_from_meeting_id !== null) {
            return 1;
        }

        return intdiv($titular, 2) + 1;
    }

    /**
     * @return array<string, string> miembro => asistencia
     */
    private function attendance(\stdClass $m, mixed $rows): array
    {
        if (! is_array($rows) || $rows === [] || ! array_is_list($rows)) {
            throw SstSupport::invalid('attendance', (string) trans('sst.meetings.attendance_required'));
        }
        $members = [];
        foreach (Committees::activeMembers((string) $m->sst_committee_id, substr((string) $m->held_on, 0, 10)) as $x) {
            $members[(string) $x->id] = true;
        }
        $out = [];
        foreach ($rows as $n => $r) {
            $id = is_array($r) ? ($r['member_id'] ?? null) : null;
            if (! is_string($id) || ! isset($members[$id])) {
                throw SstSupport::invalid("attendance.{$n}.member_id", (string) trans('sst.validation.reference', ['field' => 'member_id']));
            }
            $out[$id] = (string) SstSupport::enum($r, 'attendance', ['present', 'absent', 'excused', 'replaced_by_alternate'], true);
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $attendance
     */
    private function writeAttendance(string $meetingId, array $attendance): void
    {
        foreach ($attendance as $member => $a) {
            DB::table('sst_committee_meeting_attendees')->upsert([['tenant_id' => TenancyScope::requireTenant(), 'sst_committee_meeting_id' => $meetingId,
                'sst_committee_member_id' => $member, 'attendance' => $a]], ['tenant_id', 'sst_committee_meeting_id', 'sst_committee_member_id'], ['attendance']);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function agreements(mixed $rows): array
    {
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw SstSupport::invalid('agreements', (string) trans('sst.meetings.agreements_invalid'));
        }
        $out = [];
        foreach ($rows as $n => $r) {
            if (! is_array($r)) {
                throw SstSupport::invalid("agreements.{$n}", (string) trans('sst.meetings.agreements_invalid'));
            }
            $out[] = ['description' => (string) SstSupport::text($r, 'description', true, 2000),
                'responsible_user_id' => SstSupport::userRef($r['responsible_user_id'] ?? null, "agreements.{$n}.responsible_user_id"),
                'due_on' => SstSupport::date($r['due_on'] ?? null, "agreements.{$n}.due_on"), 'task_id' => null];
        }

        return $out;
    }

    /** RN-SST-18 · Sella el acta: huella, asiento en el libro inalterable y tareas por acuerdo. */
    private function seal(string $id, \stdClass $m, string $userId): void
    {
        $to = $this->machine->getNextState('minutes_drafted', M::SIGN_MINUTES);
        $agreements = $m->agreements === null ? [] : (array) json_decode((string) $m->agreements, true);
        foreach ($agreements as $n => $a) {
            if (($a['responsible_user_id'] ?? null) === null) {
                continue;
            }
            $task = (string) DB::table('hr_tasks')->insertGetId(['tenant_id' => TenancyScope::requireTenant(),
                'title' => mb_substr((string) trans('sst.meetings.agreement_task', ['description' => mb_substr((string) $a['description'], 0, 120)]), 0, 200),
                'description' => (string) $a['description'], 'assignee_user_id' => $a['responsible_user_id'], 'created_by_user_id' => $userId,
                'subject_type' => 'sst_committee_meeting', 'subject_id' => $id, 'due_on' => $a['due_on'] ?? null, 'priority' => 'normal', 'status' => 'pending']);
            $this->outbox->record(DomainEventTypes::TASK_ASSIGNED, 'task', $task, ['task_id' => $task, 'assignee_user_id' => $a['responsible_user_id'], 'assignee_role_id' => null, 'due_on' => $a['due_on'] ?? null]);
            $agreements[$n]['task_id'] = $task;
        }
        $signers = DB::table('sst_committee_meeting_attendees as a')->join('sst_committee_members as c', 'c.id', '=', 'a.sst_committee_member_id')
            ->where('a.sst_committee_meeting_id', $id)->whereNotNull('a.signed_minutes_at')->orderBy('c.employment_id')->pluck('c.employment_id')->map(fn ($e) => (string) $e)->all();
        $payload = ['meeting_id' => $id, 'committee_id' => (string) $m->sst_committee_id, 'held_on' => substr((string) $m->held_on, 0, 10), 'kind' => (string) $m->kind,
            'minutes_text' => (string) $m->minutes_text, 'agreements' => array_map(fn ($a) => ['description' => $a['description'], 'due_on' => $a['due_on'] ?? null], $agreements),
            'signers' => $signers, 'quorum_present' => $m->quorum_present === null ? null : (int) $m->quorum_present];
        $hash = hash('sha256', ComplianceLedger::canonical($payload));
        $retain = $this->support->legalInt('sst_conservacion_otros_anios');
        $entry = $this->ledger->append('sst_committee:'.$m->sst_committee_id, 'sst.minutes_signed', 'sst_committee_meeting', $id, $payload, $userId,
            $retain === null ? null : LocalDate::today()->addYears($retain)->toDateString(), 'committee');
        DB::table('sst_committee_meetings')->where('id', $id)->update(['status' => $to, 'minutes_hash' => $hash, 'minutes_ledger_entry_id' => $entry['id'],
            'agreements' => json_encode($agreements)]);
        $this->audit->record('sst_meeting.minutes_signed', 'sst_committee_meeting', $id, ['status' => 'minutes_drafted'], ['status' => $to, 'minutes_hash' => $hash]);
        $this->outbox->record(DomainEventTypes::SST_MINUTES_SIGNED, 'sst_committee_meeting', $id, ['meeting_id' => $id, 'committee_id' => (string) $m->sst_committee_id, 'minutes_hash' => $hash]);
    }

    /**
     * RN-SST-19 · Propone la vacancia de quien acumula inasistencias consecutivas o alternas en el mandato.
     */
    private function proposeVacancies(string $committeeId): void
    {
        $consecutive = $this->support->legalInt('sst_vacancia_inasistencias_consecutivas');
        $alternate = $this->support->legalInt('sst_vacancia_inasistencias_alternas');
        if ($consecutive === null && $alternate === null) {
            return;
        }
        foreach (Committees::activeMembers($committeeId) as $member) {
            if ($member->vacancy_proposed_at !== null) {
                continue;
            }
            $history = DB::table('sst_committee_meeting_attendees as a')->join('sst_committee_meetings as m', 'm.id', '=', 'a.sst_committee_meeting_id')
                ->where('a.sst_committee_member_id', $member->id)->orderByDesc('m.held_on')->pluck('a.attendance')->map(fn ($x) => (string) $x)->all();
            $streak = 0;
            foreach ($history as $h) {
                if ($h !== 'absent') {
                    break;
                }
                $streak++;
            }
            $total = count(array_filter($history, fn ($h) => $h === 'absent'));
            $reason = null;
            if ($consecutive !== null && $streak >= $consecutive) {
                $reason = (string) trans('sst.meetings.vacancy_consecutive', ['count' => $streak]);
            } elseif ($alternate !== null && $total >= $alternate) {
                $reason = (string) trans('sst.meetings.vacancy_alternate', ['count' => $total]);
            }
            if ($reason === null) {
                continue;
            }
            DB::table('sst_committee_members')->where('id', $member->id)->update(['vacancy_proposed_at' => now(), 'vacancy_reason' => $reason]);
            $this->audit->record('sst_committee.vacancy_proposed', 'sst_committee', $committeeId, null, ['member_id' => (string) $member->id], $reason);
            $this->support->notify('sst.vacancy_proposed', $this->support->sstUsers(), ['employee' => (string) SstSupport::personName((string) $member->employment_id), 'reason' => $reason],
                'sst_committee', $committeeId);
        }
    }
}
