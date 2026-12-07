<?php

namespace App\Modules\Recruiting\Infrastructure\Subscribers;

use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * ATS-2 · Publica o retira una oferta en la bolsa externa por el adaptador (regla 8). Idempotente: publicar usa la
 * oferta como clave y solo publica si la oferta sigue publicada; retirar solo si la bolsa la tiene.
 */
final class SyncJobBoardPosting implements DomainEventSubscriber
{
    public function __construct(private readonly IntegrationManager $integrations) {}

    public function consumerName(): string
    {
        return 'recruiting.job_board_sync';
    }

    public function handles(): array
    {
        return [DomainEventTypes::JOB_POSTING_SYNC_REQUESTED];
    }

    public function handle(OutboxEvent $event): void
    {
        $id = (string) ($event->payload['job_posting_id'] ?? '');
        $operation = (string) ($event->payload['operation'] ?? '');
        if ($id === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($id, $operation): void {
            $p = DB::table('job_postings AS p')->join('job_requisitions AS r', 'r.id', '=', 'p.job_requisition_id')->leftJoin('sites AS s', 's.id', '=', 'r.site_id')
                ->where('p.id', $id)->first(['p.*', 'r.work_modality', 's.name AS site_name']);
            if ($p === null || $p->channel !== 'job_board' || $p->job_board_code === null) {
                return;
            }
            $boards = $this->integrations->jobBoards();
            if ($operation === 'publish' && $p->status === 'published') {
                $ref = $boards->publish((string) $p->job_board_code, 'job_posting:'.$id, ['title' => (string) $p->title, 'description' => (string) $p->body,
                    'location' => $p->site_name, 'modality' => $p->work_modality, 'url' => '/empleos', 'expires_at' => $p->expires_at === null ? null : (string) $p->expires_at]);
                DB::table('job_postings')->where('id', $id)->update(['external_reference' => $ref]);
            } elseif ($operation === 'withdraw' && $p->status !== 'published' && $p->external_reference !== null) {
                $boards->withdraw((string) $p->job_board_code, (string) $p->external_reference);
            }
        });
    }
}
