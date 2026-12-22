<?php

namespace App\Modules\Offboarding\Application;

use App\Modules\Offboarding\Domain\OffboardingStateMachine;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingProcess;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingTask;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Esquema OffboardingProcess del contrato. El motivo detallado, la marca de recontratable y la justificación del
 * despido salen siempre aquí y SensitiveFields los quita sin onboarding.offboardings.exit_reason.view (RN-OFF-05):
 * el jefe solo ve el tipo de salida.
 */
final class OffboardingPresenter
{
    public function __construct(private readonly OffboardingProcesses $processes, private readonly OffboardingStateMachine $machine) {}

    /**
     * @return array<string, mixed>
     */
    public function present(OffboardingProcess $p, bool $detail = false, ?string $viewerId = null): array
    {
        $t = DB::table('terminations as t')->join('termination_reasons as r', 'r.id', '=', 't.termination_reason_id')->where('t.id', $p->termination_id)
            ->first(['t.notice_date', 't.last_working_day', 't.termination_date', 't.detail', 't.is_rehire_eligible', 'r.code', 'r.name', 'r.category']);
        $e = DB::table('employments as e')->join('people as pe', 'pe.id', '=', 'e.person_id')->where('e.id', $p->employment_id)
            ->first(['e.employee_code', 'e.legal_entity_id', 'pe.first_names', 'pe.paternal_surname', 'pe.maternal_surname']);
        $successor = $p->successor_employment_id === null ? null : DB::table('employments as e')->join('people as pe', 'pe.id', '=', 'e.person_id')
            ->where('e.id', $p->successor_employment_id)->first(['pe.first_names', 'pe.paternal_surname']);
        $date = fn ($v): ?string => $v === null ? null : substr((string) $v, 0, 10);
        $iso = fn ($v): ?string => $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
        $row = [
            'id' => (string) $p->id,
            'employment_id' => (string) $p->employment_id,
            'employee_name' => $e === null ? null : trim($e->first_names.' '.$e->paternal_surname.' '.($e->maternal_surname ?? '')),
            'employee_code' => $e?->employee_code,
            'legal_entity_id' => $e === null || $e->legal_entity_id === null ? null : (string) $e->legal_entity_id,
            'termination_id' => (string) $p->termination_id,
            'termination_category' => (string) ($t->category ?? 'other'),
            'reason_code' => $t === null ? null : (string) $t->code,
            'reason_name' => $t === null ? null : (string) $t->name,
            'reason_detail' => $t?->detail === null ? null : (string) $t->detail,
            'is_rehire_eligible' => $t?->is_rehire_eligible === null ? null : (bool) $t->is_rehire_eligible,
            'notice_date' => $date($t->notice_date ?? null),
            'last_working_day' => (string) $date($t->last_working_day ?? $p->reference_date),
            'termination_date' => (string) $date($t->termination_date ?? $p->reference_date),
            'template_id' => $p->onboarding_template_id,
            'template_name' => $p->onboarding_template_id === null ? null : DB::table('onboarding_templates')->where('id', $p->onboarding_template_id)->value('name'),
            'successor_employment_id' => $p->successor_employment_id,
            'successor_name' => $successor === null ? null : trim($successor->first_names.' '.$successor->paternal_surname),
            'letter_document_id' => $p->letter_document_id,
            'charge_letter_document_id' => $p->charge_letter_document_id,
            'disciplinary_case_id' => $p->disciplinary_case_id,
            'dismissal_justification' => $p->dismissal_justification,
            'progress' => (int) $p->progress_pct,
            'exit_interview_recorded' => DB::table('exit_interviews')->where('termination_id', $p->termination_id)->whereNotNull('conducted_at')->exists(),
            'exit_survey_sent_at' => $iso($p->exit_survey_sent_at),
            'access_revoked_at' => $iso($p->access_revoked_at),
            'status' => (string) $p->status,
            'allowed_actions' => array_values(array_diff($this->machine->allowedActions((string) $p->status), [OffboardingStateMachine::WAIT_SETTLEMENT])),
            'completed_at' => $iso($p->completed_at),
            'created_at' => $iso($p->created_at),
            'updated_at' => $iso($p->updated_at),
        ];
        if ($detail) {
            $row['tasks'] = OffboardingTask::query()->where('onboarding_process_id', $p->id)->orderBy('sort_order')->get()
                ->map(fn (OffboardingTask $task): array => $this->task($task, $viewerId))->values()->all();
            // OFF-5 · Liquidación y documentos de cese de solo lectura: cada módulo conserva su proceso.
            $settlement = DB::table('settlements')->where('employment_id', $p->employment_id)->whereNull('deleted_at')->where('status', '<>', 'voided')
                ->orderByRaw("status IN ('paid', 'documents_delivered') DESC")->orderByDesc('created_at')->first(['id', 'status', 'paid_on']);
            $row['settlement'] = $settlement === null ? null : ['id' => (string) $settlement->id, 'status' => (string) $settlement->status, 'paid_on' => $date($settlement->paid_on)];
            $row['termination_documents'] = DB::table('termination_documents')->where('employment_id', $p->employment_id)->orderBy('created_at')
                ->get(['id', 'kind', 'title', 'status', 'document_id', 'delivered_at', 'signed_at'])
                ->map(fn ($d): array => ['id' => (string) $d->id, 'kind' => (string) $d->kind, 'title' => (string) $d->title, 'status' => (string) $d->status,
                    'document_id' => (string) $d->document_id, 'delivered_at' => $iso($d->delivered_at), 'signed_at' => $iso($d->signed_at)])->values()->all();
            $row['pending_assets'] = $this->processes->pendingAssets($p);
            $row['assets_to_return'] = $this->processes->assetsToReturn($p);
            $row['direct_reports'] = $this->processes->directReports($p);
            $row['pending_approvals'] = $this->processes->pendingApprovals($p);
            $row['requirements'] = in_array($p->status, ['completed', 'cancelled'], true) ? [] : $this->processes->requirements($p, $p->status !== 'not_started');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public function task(OffboardingTask $task, ?string $viewerId = null): array
    {
        $assignee = $task->assignee_user_id !== null
            ? DB::table('users')->where('id', $task->assignee_user_id)->value('display_name')
            : ($task->assignee_role_id !== null ? DB::table('roles')->where('id', $task->assignee_role_id)->value('name') : null);
        $open = in_array($task->status, ['pending', 'in_progress', 'blocked'], true);

        return [
            'id' => (string) $task->id,
            'title' => (string) $task->title,
            'task_kind' => (string) $task->task_kind,
            'assignee_user_id' => $task->assignee_user_id,
            'assignee_role_id' => $task->assignee_role_id,
            'assignee_name' => $assignee === null ? null : (string) $assignee,
            'due_on' => $task->due_on === null ? null : substr((string) $task->due_on, 0, 10),
            'overdue' => $open && $task->due_on !== null && substr((string) $task->due_on, 0, 10) < LocalDate::string(),
            'is_required' => (bool) $task->is_required,
            'automatic' => in_array($task->task_kind, OffboardingTemplates::AUTOMATIC, true),
            'status' => (string) $task->status,
            'notes' => $task->notes,
            'completed_at' => $task->completed_at === null ? null : CarbonImmutable::parse((string) $task->completed_at)->toIso8601String(),
            'mine' => $viewerId !== null && $this->processes->isAssignee($task, $viewerId),
        ];
    }
}
