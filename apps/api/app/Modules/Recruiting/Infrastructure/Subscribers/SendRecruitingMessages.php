<?php

namespace App\Modules\Recruiting\Infrastructure\Subscribers;

use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * ENT-1 · ENT-5 · ENT-6 · Correos de reclutamiento por el puerto de correo (regla 8):
 * - invitación, reprogramación y cancelación de la entrevista con archivo de calendario (.ics) a entrevistadores y
 *   candidato; el candidato recibe además su enlace para confirmar o pedir reprogramación;
 * - enlace seguro de la oferta al candidato, con su vencimiento;
 * - aviso de cierre del proceso a los candidatos no elegidos.
 * Correos y enlaces viajan cifrados en el evento.
 */
final class SendRecruitingMessages implements DomainEventSubscriber
{
    public function __construct(private readonly IntegrationManager $integrations) {}

    public function consumerName(): string
    {
        return 'recruiting.send_messages';
    }

    public function handles(): array
    {
        return [DomainEventTypes::INTERVIEW_SCHEDULED, DomainEventTypes::INTERVIEW_RESCHEDULED, DomainEventTypes::INTERVIEW_CANCELLED,
            DomainEventTypes::OFFER_SENT, DomainEventTypes::APPLICATION_CLOSING_NOTICE];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            /** @var array<string, mixed> $p */
            $p = $event->payload;
            $company = (string) (DB::table('current_tenant')->value('name') ?? '');
            $mail = $this->integrations->email();
            $dec = fn (mixed $v): ?string => is_string($v) && $v !== '' ? Crypt::decryptString($v) : null;
            switch ($event->event_type) {
                case DomainEventTypes::INTERVIEW_SCHEDULED:
                case DomainEventTypes::INTERVIEW_RESCHEDULED:
                case DomainEventTypes::INTERVIEW_CANCELLED:
                    $cancelled = $event->event_type === DomainEventTypes::INTERVIEW_CANCELLED;
                    $key = $cancelled ? 'cancelled' : ($event->event_type === DomainEventTypes::INTERVIEW_RESCHEDULED ? 'rescheduled' : 'scheduled');
                    $when = isset($p['starts_at']) ? CarbonImmutable::parse((string) $p['starts_at'])->format('d/m/Y H:i') : '';
                    $vars = ['company' => $company, 'job' => (string) ($p['job_title'] ?? ''), 'when' => $when,
                        'place' => (string) ($p['meeting_url'] ?? ($p['location'] ?? '')), 'candidate' => (string) ($p['candidate_name'] ?? '')];
                    $ics = $cancelled ? [] : ['entrevista.ics' => self::ics($p, false)];
                    $candidate = $dec($p['candidate_email_enc'] ?? null);
                    if ($candidate !== null) {
                        $body = (string) trans('interviews.mail.candidate_'.$key.'_body', $vars);
                        if (! $cancelled && is_string($p['token_enc'] ?? null)) {
                            $body .= "\n\n".(string) trans('interviews.mail.candidate_link', ['link' => rtrim((string) ($p['origin'] ?? ''), '/').'/entrevista/'.urlencode(Crypt::decryptString((string) $p['token_enc']))]);
                        }
                        $mail->send($candidate, (string) trans('interviews.mail.'.$key.'_subject', $vars), $body, $ics);
                    }
                    foreach ((array) ($p['interviewer_emails_enc'] ?? []) as $enc) {
                        $to = $dec($enc);
                        if ($to !== null) {
                            $mail->send($to, (string) trans('interviews.mail.'.$key.'_subject', $vars), (string) trans('interviews.mail.interviewer_'.$key.'_body', $vars), $ics);
                        }
                    }
                    break;
                case DomainEventTypes::OFFER_SENT:
                    $to = $dec($p['email_enc'] ?? null);
                    if ($to !== null && is_string($p['token_enc'] ?? null)) {
                        $mail->send($to, (string) trans('interviews.mail.offer_subject', ['company' => $company]), (string) trans('interviews.mail.offer_body', [
                            'company' => $company, 'name' => (string) ($p['candidate_name'] ?? ''),
                            'expires' => isset($p['expires_at']) ? CarbonImmutable::parse((string) $p['expires_at'])->format('d/m/Y') : '',
                            'link' => rtrim((string) ($p['origin'] ?? ''), '/').'/oferta/'.urlencode(Crypt::decryptString((string) $p['token_enc']))]));
                    }
                    break;
                case DomainEventTypes::APPLICATION_CLOSING_NOTICE:
                    $to = $dec($p['email_enc'] ?? null);
                    if ($to !== null) {
                        $mail->send($to, (string) trans('interviews.mail.closing_subject', ['company' => $company, 'job' => (string) ($p['job_title'] ?? '')]),
                            (string) trans('interviews.mail.closing_body', ['company' => $company, 'job' => (string) ($p['job_title'] ?? ''), 'name' => (string) ($p['first_names'] ?? '')]));
                    }
                    break;
            }
        });
    }

    /**
     * Archivo de calendario (iCalendar) de la entrevista. El UID es el de la entrevista y SEQUENCE sube al reprogramar,
     * así los calendarios actualizan el mismo evento.
     *
     * @param  array<string, mixed>  $p
     */
    public static function ics(array $p, bool $cancel): string
    {
        $fmt = fn (string $iso): string => CarbonImmutable::parse($iso)->utc()->format('Ymd\THis\Z');
        $esc = fn (string $s): string => str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], $s);
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//GestiaHR//Entrevistas//ES', 'METHOD:'.($cancel ? 'CANCEL' : 'REQUEST'), 'BEGIN:VEVENT',
            'UID:interview-'.(string) ($p['interview_id'] ?? '').'@gestiahr', 'SEQUENCE:'.(int) ($p['sequence'] ?? 0),
            'DTSTAMP:'.CarbonImmutable::now()->utc()->format('Ymd\THis\Z'),
            'DTSTART:'.$fmt((string) ($p['starts_at'] ?? 'now')), 'DTEND:'.$fmt((string) ($p['ends_at'] ?? 'now')),
            'SUMMARY:'.$esc((string) trans('interviews.mail.ics_summary', ['job' => (string) ($p['job_title'] ?? '')])),
            'LOCATION:'.$esc((string) ($p['meeting_url'] ?? ($p['location'] ?? ''))), 'STATUS:'.($cancel ? 'CANCELLED' : 'CONFIRMED'),
            'END:VEVENT', 'END:VCALENDAR'];

        return implode("\r\n", $lines)."\r\n";
    }
}
