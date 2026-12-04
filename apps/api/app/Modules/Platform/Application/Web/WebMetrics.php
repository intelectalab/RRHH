<?php

namespace App\Modules\Platform\Application\Web;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * WEB-13 · Resumen del sitio para la consola en un rango de fechas (hora de Lima): leads por tipo y estado,
 * registros iniciados y completados, demos, lista de espera, boletín, chatbot y libro de reclamaciones. Las visitas
 * no se cuentan aquí: las mide la herramienta de medición del sitio, solo con consentimiento (WEB-11).
 */
final class WebMetrics
{
    /**
     * @return array<string, mixed>
     */
    public function summary(?string $from, ?string $to): array
    {
        $tz = 'America/Lima';
        $end = $to !== null ? CarbonImmutable::parse($to, $tz)->endOfDay() : CarbonImmutable::now($tz)->endOfDay();
        $start = $from !== null ? CarbonImmutable::parse($from, $tz)->startOfDay() : $end->subDays(29)->startOfDay();
        $range = [$start->utc(), $end->utc()];

        $byKind = DB::table('web_leads')->whereBetween('created_at', $range)->groupBy('kind')->selectRaw('kind, count(*) AS n')->pluck('n', 'kind');
        $byStatus = DB::table('web_leads')->whereBetween('created_at', $range)->groupBy('status')->selectRaw('status, count(*) AS n')->pluck('n', 'status');
        $signupsStarted = DB::table('web_signups')->whereBetween('created_at', $range)->count();
        $signupsDone = DB::table('web_signups')->whereBetween('created_at', $range)->whereNotNull('completed_at')->count();
        $demos = DB::table('web_demo_bookings')->whereBetween('created_at', $range)->groupBy('status')->selectRaw('status, count(*) AS n')->pluck('n', 'status');
        $chats = DB::table('web_chat_sessions')->whereBetween('started_at', $range)->groupBy('handoff')->selectRaw('handoff, count(*) AS n')->pluck('n', 'handoff');
        $today = CarbonImmutable::now($tz)->toDateString();

        $ints = fn ($c): array => array_map(fn ($n): int => (int) $n, $c->all());

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'leads' => ['total' => (int) array_sum($ints($byKind)), 'by_kind' => $ints($byKind), 'by_status' => $ints($byStatus)],
            'signups' => ['started' => $signupsStarted, 'completed' => $signupsDone],
            'demos' => ['total' => (int) array_sum($ints($demos)), 'by_status' => $ints($demos)],
            'waitlist' => ['waiting' => DB::table('web_leads')->where('kind', 'waitlist')->whereNull('notified_at')->count()],
            'newsletter' => [
                'confirmed' => DB::table('web_newsletter_subscriptions')->where('status', 'confirmed')->count(),
                'pending' => DB::table('web_newsletter_subscriptions')->where('status', 'pending')->count(),
            ],
            'chatbot' => ['sessions' => (int) array_sum($ints($chats)), 'by_handoff' => $ints($chats)],
            'complaints' => [
                'open' => DB::table('web_complaints')->whereIn('status', ['received', 'in_review'])->count(),
                'overdue' => DB::table('web_complaints')->whereIn('status', ['received', 'in_review'])->whereNotNull('due_on')->where('due_on', '<', $today)->count(),
            ],
            'comments_pending' => DB::table('web_comments')->where('status', 'pending')->count(),
        ];
    }
}
