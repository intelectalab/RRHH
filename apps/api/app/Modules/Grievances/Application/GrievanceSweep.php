<?php

namespace App\Modules\Grievances\Application;

use App\Shared\Notifications\Notifier;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * DEN-3 · DEN-6 · DEN-8 · Barrido diario de denuncias.
 *
 * - RN-DEN-16: el plazo vencido sin su acto pasa a «vencido» con sus días de atraso, se alerta a los asignados y al
 *   representante de Recursos Humanos del comité (si no está mencionado) y se asienta en el libro del caso.
 * - Aviso previo `denuncias.alerta_dias_antes` días antes de cada vencimiento.
 * - Las denuncias nuevas y los mensajes del denunciante se avisan en un resumen diario, no al llegar: el aviso no delata
 *   la hora en que se escribió (RN-DEN-01).
 */
final class GrievanceSweep
{
    public function __construct(
        private readonly GrievanceAccess $access,
        private readonly CaseLedger $ledger,
        private readonly Notifier $notifier,
        private readonly ParameterResolver $parameters,
        private readonly ComplaintCases $cases,
    ) {}

    /**
     * @return array{overdue: int, warned: int, communications_overdue: int, digests: int}
     */
    public function run(): array
    {
        $out = ['overdue' => 0, 'warned' => 0, 'communications_overdue' => 0, 'digests' => 0];
        $rows = DB::table('compliance_deadlines')->where('subject_type', LegalDeadlines::SUBJECT)->where('status', 'running')->get();
        foreach ($rows as $d) {
            $complaint = (string) $d->subject_id;
            $today = Today::for((string) $d->legal_entity_id);
            $due = substr((string) $d->due_at, 0, 10);
            $users = $this->recipients($complaint);
            if ($today > $due) {
                $late = (int) CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse($today));
                DB::transaction(function () use ($d, $complaint, $today, $late): void {
                    $entry = $this->ledger->append($complaint, 'deadline_overdue', $today, ['deadline' => (string) $d->deadline_code, 'due_on' => substr((string) $d->due_at, 0, 10), 'days_late' => $late], 'system');
                    DB::table('compliance_deadlines')->where('id', $d->id)->update(['status' => 'overdue', 'ledger_entry_id' => $entry, 'updated_at' => now()]);
                });
                if ($users !== []) {
                    $this->notifier->notify('grievances.deadline_overdue', $users, ['case' => $this->cases->number($complaint), 'deadline' => (string) trans('grievances.deadlines.'.$d->deadline_code), 'due_on' => $due], ComplaintCases::SUBJECT, $complaint);
                }
                $out['overdue']++;

                continue;
            }
            $before = $this->parameters->value('denuncias.alerta_dias_antes', (string) $d->legal_entity_id);
            $warnOn = CarbonImmutable::parse($due)->subDays(is_numeric($before) ? (int) $before : 1)->toDateString();
            if ($today === $warnOn && $users !== []) {
                $this->notifier->notify('grievances.deadline_due', $users, ['case' => $this->cases->number($complaint), 'deadline' => (string) trans('grievances.deadlines.'.$d->deadline_code), 'due_on' => $due], ComplaintCases::SUBJECT, $complaint);
                $out['warned']++;
            }
        }
        foreach (DB::table('authority_communications')->where('subject_type', ComplaintCases::SUBJECT)->where('status', 'pending')->whereNotNull('due_at')->get() as $a) {
            if (Today::for((string) $a->legal_entity_id) > substr((string) $a->due_at, 0, 10)) {
                DB::table('authority_communications')->where('id', $a->id)->update(['status' => 'overdue', 'updated_at' => now()]);
                $out['communications_overdue']++;
            }
        }
        $out['digests'] = $this->digests();

        return $out;
    }

    /**
     * Resumen diario: a los receptores, cuántas denuncias esperan admisión; a los asignados, mensajes sin leer.
     */
    private function digests(): int
    {
        $sent = 0;
        $pending = DB::table('complaints')->where('status', 'received')->get(['id']);
        $byUser = [];
        foreach (PermissionHolders::of('grievances.cases.admit') as $u) {
            foreach ($pending as $c) {
                if ($this->access->isReceiverOf((string) $c->id, $u, true)) {
                    $byUser[$u] = ($byUser[$u] ?? 0) + 1;
                }
            }
        }
        foreach ($byUser as $u => $n) {
            $this->notifier->notify('grievances.pending_admission', [$u], ['count' => $n], null, null);
            $sent++;
        }
        $unread = DB::table('complaint_messages')->where('author_kind', 'reporter')->where('read_by_counterpart', false)->distinct()->pluck('complaint_id');
        foreach ($unread as $complaint) {
            $users = $this->access->audience((string) $complaint);
            if ($users !== []) {
                $this->notifier->notify('grievances.reporter_message', $users, ['case' => $this->cases->number((string) $complaint)], ComplaintCases::SUBJECT, (string) $complaint);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Asignados al caso y el representante de RRHH del comité del caso, sin los mencionados.
     *
     * @return list<string>
     */
    private function recipients(string $complaintId): array
    {
        $users = $this->access->audience($complaintId);
        $committee = DB::table('complaints')->where('id', $complaintId)->value('harassment_committee_id');
        if ($committee !== null) {
            $hr = DB::table('harassment_committee_members as m')->join('employments as e', 'e.id', '=', 'm.employment_id')->join('users as u', 'u.person_id', '=', 'e.person_id')
                ->where('m.harassment_committee_id', $committee)->where('m.is_hr_representative', true)->whereNull('m.ends_on')->pluck('u.id')->map(fn ($v) => (string) $v)->values()->all();
            foreach ($hr as $u) {
                if (! $this->access->isInvolved($complaintId, $u)) {
                    $users[] = $u;
                }
            }
        }

        return array_values(array_unique($users));
    }
}
