<?php

namespace App\Modules\Recruiting\Infrastructure\Subscribers;

use App\Modules\Recruiting\Application\InternalMobility;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * ATS-5 · ATS-8 · Efectos de un cambio de etapa: la tarea automática de la etapa para el reclutador y, en una
 * postulación interna, el aviso al jefe actual cuando llega a la etapa que define la política (una sola vez).
 */
final class StageChangeEffects implements DomainEventSubscriber
{
    public function __construct(
        private readonly Notifier $notifier,
        private readonly InternalMobility $mobility,
    ) {}

    public function consumerName(): string
    {
        return 'recruiting.stage_change_effects';
    }

    public function handles(): array
    {
        return [DomainEventTypes::APPLICATION_STAGE_CHANGED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            /** @var array<string, mixed> $p */
            $p = $event->payload;
            $applicationId = (string) ($p['application_id'] ?? '');
            $r = DB::table('job_requisitions')->where('id', $p['requisition_id'] ?? null)->first(['id', 'title', 'recruiter_user_id']);
            $candidate = DB::table('applications AS a')->join('candidates AS c', 'c.id', '=', 'a.candidate_id')->where('a.id', $applicationId)
                ->first(['c.first_names', 'c.surnames']);
            if ($r === null || $candidate === null) {
                return;
            }
            $name = trim($candidate->first_names.' '.$candidate->surnames);
            $stage = isset($p['to_stage_id']) ? DB::table('pipeline_stages')->where('id', $p['to_stage_id'])->first(['name', 'automation']) : null;
            $auto = $stage?->automation === null ? [] : (array) json_decode((string) $stage->automation, true);
            if ($r->recruiter_user_id !== null && is_string($auto['recruiter_task'] ?? null) && $auto['recruiter_task'] !== '') {
                $this->notifier->notify('recruiting.stage_task', [(string) $r->recruiter_user_id],
                    ['candidate' => $name, 'stage' => (string) $stage?->name, 'task' => (string) $auto['recruiter_task']], 'application', $applicationId);
            }
            $managers = $this->mobility->managerNotice($applicationId, is_string($p['stage_kind'] ?? null) ? (string) $p['stage_kind'] : null);
            if ($managers !== []) {
                $this->notifier->notify('recruiting.internal_application', $managers, ['employee' => $name, 'title' => (string) $r->title], 'application', $applicationId);
            }
        });
    }
}
