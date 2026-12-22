<?php

namespace App\Modules\Notifications\Application\Messaging;

use App\Modules\Notifications\Application\TemplateService;
use App\Modules\Notifications\Infrastructure\Models\NotificationDelivery;
use App\Modules\Notifications\Infrastructure\Models\NotificationTemplate;
use App\Shared\Integrations\WhatsApp\MetaTemplate;
use App\Shared\Messaging\ProviderUpdates;
use App\Shared\Messaging\TemplateDecision;
use Illuminate\Support\Facades\DB;

/**
 * NOT-5 · Lo que el proveedor cuenta después: entregado, leído o fallido, y plantilla aprobada o rechazada. Los avisos
 * pueden llegar repetidos o en desorden, así que un estado nunca retrocede.
 */
final class ProviderUpdateService implements ProviderUpdates
{
    private const ORDER = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    public function __construct(private readonly TemplateService $templates) {}

    public function apply(array $statuses, array $templates): void
    {
        foreach ($statuses as $status) {
            DB::transaction(function () use ($status): void {
                $this->message($status);
                $this->delivery($status);
            });
        }
        foreach ($templates as $template) {
            DB::transaction(fn () => $this->template($template));
        }
    }

    /** @param  array{id: string, status: string, error: string|null}  $status */
    private function message(array $status): void
    {
        $row = DB::table('whatsapp_messages')->where('provider_message_id', $status['id'])->where('direction', 'outbound')->lockForUpdate()->first(['id', 'status']);
        if ($row === null) {
            return;
        }
        if ($status['status'] === 'failed') {
            if (in_array($row->status, ['queued', 'sent'], true)) {
                DB::table('whatsapp_messages')->where('id', $row->id)->update(['status' => 'failed', 'error' => $status['error']]);
            }

            return;
        }
        if ((self::ORDER[$status['status']] ?? 0) > (self::ORDER[$row->status] ?? 99)) {
            DB::table('whatsapp_messages')->where('id', $row->id)->update(['status' => $status['status']]);
        }
    }

    /** @param  array{id: string, status: string, error: string|null}  $status */
    private function delivery(array $status): void
    {
        /** @var NotificationDelivery|null $delivery */
        $delivery = NotificationDelivery::query()->where('channel', 'whatsapp')->where('provider_message_id', $status['id'])->lockForUpdate()->first();
        if ($delivery === null || $delivery->status !== 'sent') {
            return;
        }
        if (in_array($status['status'], ['delivered', 'read'], true)) {
            $delivery->forceFill(['status' => 'delivered', 'delivered_at' => now()])->save();
        } elseif ($status['status'] === 'failed') {
            // No se reintenta: el proveedor ya lo aceptó y lo dio por perdido. Queda visible para RRHH.
            $delivery->forceFill(['status' => 'bounced', 'error' => $status['error']])->save();
        }
    }

    /** @param  array{ref: string, status: string, reason: string|null}  $update */
    private function template(array $update): void
    {
        [, $locale] = MetaTemplate::parse($update['ref']);
        $pending = NotificationTemplate::query()->where('channel', 'whatsapp')->where('locale', $locale)->where('approval_status', 'pending')->lockForUpdate()->get();
        foreach ($pending as $template) {
            if (MetaTemplate::reference(MetaTemplate::name($template->code, $template->body), $template->locale) === $update['ref']) {
                $this->templates->applyDecision($template, new TemplateDecision($update['status'], $update['ref'], $update['reason']));
            }
        }
    }
}
