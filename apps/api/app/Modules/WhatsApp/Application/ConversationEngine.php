<?php

namespace App\Modules\WhatsApp\Application;

use App\Modules\WhatsApp\Domain\DateRangeParser;
use App\Modules\WhatsApp\Domain\MenuOption;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppConversation;
use App\Shared\Audit\AuditLogger;
use App\Shared\Documents\CertificateRequestChannel;
use App\Shared\Exceptions\AyniException;
use App\Shared\Help\ChannelAssistant;
use App\Shared\Imports\ImportLookups;
use App\Shared\Messaging\InboundMessage;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Payroll\PayslipDelivery;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Security\BlindIndex;
use App\Shared\Security\StepUpCodes;
use App\Shared\SelfService\OwnEmployments;
use App\Shared\Time\ChannelPunches;
use App\Shared\Time\LocalDate;
use App\Shared\Time\ScheduledWork;
use App\Shared\Time\VacationBalances;
use App\Shared\Time\VacationRequestChannel;
use App\Shared\Workflow\ApprovalRequests;
use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * WHA-1 a WHA-5 · Conversación guiada de autoservicio por WhatsApp con opciones numeradas. Funciona sin IA; si la organización
 * activa el asistente de ayuda, también entiende texto libre (ver assist).
 *
 * - RN-WHA-01 · Un número sin vincular no recibe ningún dato: solo se le pide el documento y un código que llega por
 *   otro medio (correo o SMS al dato registrado). La respuesta es la misma exista o no el documento.
 * - RN-WHA-02 · Entregar documentos, crear una solicitud o aprobar exige una verificación reciente; vencida
 *   (whatsapp.reverificacion_minutos), se pide un código nuevo y luego se continúa con lo pedido.
 * - Las consultas y trámites usan los mismos servicios y permisos que el portal (puertos de cada módulo) y quedan
 *   auditados a nombre del colaborador, con origen «whatsapp» (RN-WHA-04).
 * - RN-WHA-03 · Boletas y constancias van por enlace de un solo uso o se indica el portal; nunca montos en el chat.
 * - RN-WHA-05 · Marcar exige compartir la ubicación; la geocerca y la política son las de la app.
 * - RN-WHA-06 · Si el usuario ya no está activo o no tiene una relación vigente, el número se revoca.
 * - RN-WHA-07 · Lo que no se entiende se explica con el menú; lo sensible (salud, denuncias, sanciones) se deriva a
 *   RRHH sin tratarse en el chat.
 */
final class ConversationEngine
{
    /** Tipos de documento con que se busca a la persona al vincular (el colaborador solo escribe el número). */
    private const DOC_TYPES = ['dni', 'ce', 'passport', 'ptp', 'cpp', 'foreign_id', 'national_id', 'other'];

    private const MAX_ATTEMPTS = 3;

    /** Un «ok» o un número suelto no se envía a la IA. */
    private const MIN_ASSIST_LENGTH = 6;

    private const LINK_PURPOSE = 'whatsapp_link';

    private const STEP_UP_PURPOSE = 'whatsapp_step_up';

    /** Palabras que llevan la consulta a RRHH sin tratarla en el chat (RN-WHA-07, M-WHA §3). */
    private const SENSITIVE = ['salud', 'enfermedad', 'diagnostic', 'denuncia', 'acoso', 'hostigamiento', 'sancion', 'despido', 'health', 'harassment', 'complaint', 'assedio'];

    private string $locale = 'es';

    public function __construct(
        private readonly Contacts $contacts,
        private readonly Replies $replies,
        private readonly DocumentLinks $links,
        private readonly ChannelSettings $settings,
        private readonly StepUpCodes $codes,
        private readonly PermissionResolver $permissions,
        private readonly ChannelAssistant $assistant,
        private readonly OwnEmployments $employments,
        private readonly VacationBalances $balances,
        private readonly ScheduledWork $schedule,
        private readonly VacationRequestChannel $vacations,
        private readonly ApprovalRequests $approvals,
        private readonly ChannelPunches $punches,
        private readonly PayslipDelivery $payslips,
        private readonly CertificateRequestChannel $certificates,
        private readonly OutboxWriter $outbox,
        private readonly AuditLogger $audit,
    ) {}

    /** Código corto con que el jefe responde a una aprobación (SI ABC123 / NO ABC123 motivo). */
    public static function approvalCode(string $approvalRequestId): string
    {
        return strtoupper(substr(hash('sha256', $approvalRequestId), 0, 6));
    }

    public function handle(WhatsAppContact $contact, WhatsAppConversation $conversation, InboundMessage $message): void
    {
        $this->expireSession($conversation);
        $text = trim($message->body);
        if ($contact->status !== WhatsAppContact::LINKED || $contact->user_id === null) {
            $this->locale = $this->settings->locale();
            $this->unlinked($contact, $conversation, $message, $text);
        } else {
            $this->linked($contact, $conversation, $message, $text);
        }
        $conversation->forceFill(['last_message_at' => now()])->save();
    }

    // ------------------------------------------------------------------ Vinculación (WHA-1)

    private function unlinked(WhatsAppContact $contact, WhatsAppConversation $conversation, InboundMessage $message, string $text): void
    {
        $intent = $conversation->intent;
        if ($intent === 'link_code' && $message->kind === InboundMessage::KIND_TEXT && preg_match('/^\d{6}$/', $text) === 1) {
            $this->verifyLinkCode($contact, $conversation, $text);

            return;
        }
        if ($intent === 'link_code' && $message->kind === InboundMessage::KIND_TEXT && ! $this->looksLikeDocument($text)) {
            $this->failAttempt($conversation, 'link');

            return;
        }
        if ($message->kind === InboundMessage::KIND_TEXT && ($intent === 'link_document' || $intent === 'link_code' || $this->looksLikeDocument($text))) {
            $this->requestLinkCode($conversation, $text);

            return;
        }
        $this->state($conversation, 'link_document', null);
        $this->say($conversation, 'link.welcome', ['organization' => $this->organization()]);
    }

    private function requestLinkCode(WhatsAppConversation $conversation, string $text): void
    {
        $number = ImportLookups::normalizeDocument((string) preg_replace('/^(DNI|CE|PAS|PTP)\s*/i', '', $text));
        if (strlen($number) < 6 || strlen($number) > 15) {
            $this->say($conversation, 'link.document_invalid');

            return;
        }
        $candidate = $this->userByDocument($number);
        $sent = false;
        if ($candidate !== null) {
            try {
                $sent = $this->codes->send($candidate, self::LINK_PURPOSE) !== null;
            } catch (Throwable) {
                $sent = false; // Reenvío demasiado seguido u otro motivo: la respuesta no lo revela.
            }
        }
        // Misma respuesta exista o no el documento (no se revela quién trabaja en la organización).
        $this->state($conversation, 'link_code', ['candidate' => $sent ? $candidate : null], resetAttempts: true);
        $this->say($conversation, 'link.code_sent');
    }

    private function verifyLinkCode(WhatsAppContact $contact, WhatsAppConversation $conversation, string $code): void
    {
        $candidate = $conversation->context['candidate'] ?? null;
        if (! is_string($candidate) || ! $this->codes->verify($candidate, self::LINK_PURPOSE, $code)) {
            $this->failAttempt($conversation, 'link');

            return;
        }
        if (! $this->permissions->for($candidate)->has('integrations.whatsapp.use') || $this->employment($candidate) === null) {
            $this->state($conversation, null, null, resetAttempts: true);
            $this->say($conversation, 'not_enabled');

            return;
        }
        $user = DB::table('users')->where('id', $candidate)->first(['person_id', 'display_name', 'locale']);
        $this->locale = $this->localeOf($user->locale ?? null);
        $this->as($candidate, fn () => $this->contacts->link($contact, (string) $user?->person_id, $candidate, $conversation));
        $this->state($conversation, null, null, resetAttempts: true);
        $this->say($conversation, 'link.linked', ['name' => (string) ($user->display_name ?? '')]);
        $this->menu($conversation, $this->permissions->for($candidate));
    }

    private function userByDocument(string $number): ?string
    {
        $hashes = array_map(fn (string $type): string => BlindIndex::for('national_id', $type.':'.$number), self::DOC_TYPES);
        $id = DB::table('person_documents as d')->join('users as u', 'u.person_id', '=', 'd.person_id')
            ->whereIn('d.number_hash', $hashes)->whereNull('d.deleted_at')
            ->where('u.status', 'active')->whereNull('u.deleted_at')->orderBy('u.created_at')->value('u.id');

        return $id === null ? null : (string) $id;
    }

    private function looksLikeDocument(string $text): bool
    {
        return preg_match('/^\s*(DNI|CE|PAS|PTP)?\s*[0-9A-Z]{6,15}\s*$/i', $text) === 1 && preg_match('/\d{6,}/', $text) === 1 && preg_match('/^\d{6}$/', trim($text)) !== 1;
    }

    // ------------------------------------------------------------------ Número vinculado (WHA-2 a WHA-5)

    private function linked(WhatsAppContact $contact, WhatsAppConversation $conversation, InboundMessage $message, string $text): void
    {
        $userId = (string) $contact->user_id;
        $user = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->first(['status', 'display_name', 'locale']);
        $this->locale = $this->localeOf($user->locale ?? null);
        $employment = $user !== null && $user->status === 'active' ? $this->employment($userId) : null;
        if ($employment === null) {
            // RN-WHA-06 · Sin usuario activo o sin relación vigente, el número deja de servir.
            $this->contacts->revokeForPerson((string) $contact->person_id, 'employment_ended');
            $this->say($conversation, 'link.revoked');

            return;
        }
        $perms = $this->permissions->for($userId);
        if (! $perms->has('integrations.whatsapp.use')) {
            $this->say($conversation, 'not_enabled');

            return;
        }

        $this->as($userId, function () use ($contact, $conversation, $message, $text, $userId, $employment, $perms): void {
            try {
                $this->route($contact, $conversation, $message, $text, $userId, $employment, $perms);
            } catch (ValidationException $e) {
                $this->say($conversation, 'error', ['message' => (string) collect($e->errors())->flatten()->first()]);
            } catch (AyniException $e) {
                $this->say($conversation, 'error', ['message' => $e->getMessage() !== '' ? $e->getMessage() : (string) trans('whatsapp.failed', [], $this->locale)]);
            }
        });
    }

    /**
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function route(WhatsAppContact $contact, WhatsAppConversation $conversation, InboundMessage $message, string $text, string $userId, array $employment, EffectivePermissions $perms): void
    {
        $upper = mb_strtoupper($text);
        if (in_array($upper, ['MENU', 'MENÚ', 'HOLA', 'INICIO', '0', 'HELLO', 'OI', 'OLÁ'], true)) {
            $this->state($conversation, null, null, resetAttempts: true);
            $this->menu($conversation, $perms);

            return;
        }
        if (in_array($upper, ['CANCELAR', 'CANCEL'], true)) {
            $this->state($conversation, null, null, resetAttempts: true);
            $this->say($conversation, 'cancelled');

            return;
        }
        if (preg_match('/^(SI|SÍ|YES|SIM|NO|NAO|NÃO)\s+([A-F0-9]{6})(?:\s+(.+))?$/iu', $text, $m) === 1) {
            $approve = in_array(mb_strtoupper($m[1]), ['SI', 'SÍ', 'YES', 'SIM'], true);
            $this->stepUp($contact, $conversation, $userId, ['action' => 'decide', 'code' => strtoupper($m[2]), 'approve' => $approve, 'reason' => trim($m[3] ?? '')], $employment, $perms);

            return;
        }

        switch ($conversation->intent) {
            case 'step_up':
                $this->verifyStepUp($contact, $conversation, $text, $userId, $employment, $perms);

                return;
            case 'vac_dates':
                $this->vacationDates($conversation, $text, $employment);

                return;
            case 'vac_confirm':
                if ($text === '1') {
                    $this->stepUp($contact, $conversation, $userId, ['action' => 'vac_submit'] + (array) $conversation->context, $employment, $perms);
                } elseif ($text === '2') {
                    $this->state($conversation, null, null);
                    $this->say($conversation, 'vacation.cancelled');
                } else {
                    $this->say($conversation, 'vacation.confirm');
                }

                return;
            case 'punch_kind':
                if (in_array($text, ['1', '2'], true)) {
                    $this->state($conversation, 'punch_location', ['kind' => $text === '1' ? 'in' : 'out']);
                    $this->say($conversation, 'punch.ask_location');
                } else {
                    $this->say($conversation, 'punch.ask_kind');
                }

                return;
            case 'punch_location':
                if ($message->kind === InboundMessage::KIND_LOCATION && $message->latitude !== null && $message->longitude !== null) {
                    $this->punch($conversation, $message, $userId, $employment, (string) ($conversation->context['kind'] ?? 'in'));
                } else {
                    $this->say($conversation, 'punch.location_required');
                }

                return;
            case 'cert_pick':
                $this->certificatePick($contact, $conversation, $upper, $userId, $employment, $perms);

                return;
        }

        $options = MenuOption::all();
        if (isset($options[$text])) {
            $this->option($contact, $conversation, $text, $userId, $employment, $perms);

            return;
        }
        if ($this->isSensitive($text)) {
            $this->handoff($conversation, 'sensitive');

            return;
        }
        $this->assist($contact, $conversation, $text, $userId, $employment, $perms);
    }

    /**
     * Texto libre con el ayudante de IA, si la organización lo activó para la persona: abre una opción del menú, con las
     * mismas verificaciones de siempre, o responde con la ayuda. Nunca envía una solicitud, marca ni aprueba.
     *
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function assist(WhatsAppContact $contact, WhatsAppConversation $conversation, string $text, string $userId, array $employment, EffectivePermissions $perms): void
    {
        if (mb_strlen($text) >= self::MIN_ASSIST_LENGTH) {
            $options = [];
            foreach ($this->available($perms) as $number) {
                $options[(string) $number] = (string) trans('whatsapp.assistant.'.MenuOption::all()[$number]['key'], [], $this->locale);
            }
            $option = $this->assistant->option($text, $options, $userId, $this->locale);
            if ($option !== null) {
                $this->option($contact, $conversation, $option, $userId, $employment, $perms);

                return;
            }
            $answer = $this->assistant->answer($text, $userId, $this->locale);
            if ($answer !== null) {
                $this->say($conversation, 'assistant.answer', ['text' => $answer]);

                return;
            }
        }
        $this->say($conversation, 'not_understood');
    }

    /**
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function option(WhatsAppContact $contact, WhatsAppConversation $conversation, string $option, string $userId, array $employment, EffectivePermissions $perms): void
    {
        if (! in_array($option, $this->available($perms), true)) {
            $this->say($conversation, 'option_unavailable');

            return;
        }
        switch ($option) {
            case MenuOption::BALANCE:
                $balance = $this->balances->balance($employment['id']);
                $this->say($conversation, 'balance', ['available' => self::number((string) $balance['totals']['available']), 'date' => $this->date($balance['as_of'])]);
                break;
            case MenuOption::SCHEDULE:
                $this->say($conversation, 'schedule.text', ['today' => $this->day($employment['id'], LocalDate::today()), 'tomorrow' => $this->day($employment['id'], LocalDate::today()->addDay())]);
                break;
            case MenuOption::REQUESTS:
                $this->requests($conversation, $userId);
                break;
            case MenuOption::PAYSLIP:
                $this->stepUp($contact, $conversation, $userId, ['action' => 'payslip'], $employment, $perms);
                break;
            case MenuOption::CERTIFICATES:
                $items = $this->certificates->issuedFor($this->employmentIds($userId));
                $lines = [];
                foreach ($items as $i => $item) {
                    $lines[] = trans('whatsapp.certificates.item', ['n' => $i + 1, 'name' => $item['name'], 'date' => $this->date($item['issued_at'])], $this->locale);
                }
                $this->state($conversation, 'cert_pick', ['items' => array_column($items, 'id')]);
                $this->say($conversation, 'certificates.list', ['items' => $lines === [] ? trans('whatsapp.certificates.none', [], $this->locale) : implode("\n", $lines)]);
                break;
            case MenuOption::VACATION:
                $balance = $this->balances->balance($employment['id']);
                $this->state($conversation, 'vac_dates', null);
                $this->say($conversation, 'vacation.ask_dates', ['available' => self::number((string) $balance['totals']['available'])]);
                break;
            case MenuOption::PUNCH:
                $this->state($conversation, 'punch_kind', null);
                $this->say($conversation, 'punch.ask_kind');
                break;
            case MenuOption::APPROVALS:
                $this->pendingApprovals($conversation, $userId);
                break;
            case MenuOption::HANDOFF:
                $this->handoff($conversation, 'requested');
                break;
        }
    }

    /** @return list<string> opciones visibles para el usuario */
    private function available(EffectivePermissions $perms): array
    {
        $actions = $this->settings->allowedActions();
        $out = [];
        foreach (MenuOption::all() as $number => $def) {
            if (($def['action'] === null || in_array($def['action'], $actions, true)) && ($def['permission'] === null || $perms->has($def['permission']))) {
                $out[] = (string) $number;
            }
        }

        return $out;
    }

    private function menu(WhatsAppConversation $conversation, EffectivePermissions $perms): void
    {
        $lines = [];
        foreach ($this->available($perms) as $number) {
            $lines[] = $number.'. '.trans('whatsapp.menu.'.MenuOption::all()[$number]['key'], [], $this->locale);
        }
        $this->say($conversation, 'menu.text', ['options' => implode("\n", $lines)]);
    }

    // ------------------------------------------------------------------ Reverificación (RN-WHA-02)

    /**
     * @param  array<string, mixed>  $resume
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function stepUp(WhatsAppContact $contact, WhatsAppConversation $conversation, string $userId, array $resume, array $employment, EffectivePermissions $perms): void
    {
        $minutes = $this->settings->integer(ChannelSettings::STEP_UP, 15);
        if ($conversation->step_up_at !== null && $conversation->step_up_at->gt(now()->subMinutes($minutes))) {
            $this->run($contact, $conversation, $userId, $resume, $employment, $perms);

            return;
        }
        try {
            $sent = $this->codes->send($userId, self::STEP_UP_PURPOSE);
        } catch (Throwable) {
            $sent = null;
        }
        if ($sent === null) {
            $this->state($conversation, null, null);
            $this->say($conversation, 'step_up.unavailable');

            return;
        }
        $this->state($conversation, 'step_up', ['resume' => $resume], resetAttempts: true);
        $this->say($conversation, 'step_up.sent');
    }

    /**
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function verifyStepUp(WhatsAppContact $contact, WhatsAppConversation $conversation, string $code, string $userId, array $employment, EffectivePermissions $perms): void
    {
        if (preg_match('/^\d{6}$/', $code) !== 1 || ! $this->codes->verify($userId, self::STEP_UP_PURPOSE, $code)) {
            $this->failAttempt($conversation, 'step_up');

            return;
        }
        /** @var array<string, mixed> $resume */
        $resume = (array) ($conversation->context['resume'] ?? []);
        $conversation->forceFill(['step_up_at' => now()]);
        $this->state($conversation, null, null, resetAttempts: true);
        $this->run($contact, $conversation, $userId, $resume, $employment, $perms);
    }

    /**
     * @param  array<string, mixed>  $resume
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function run(WhatsAppContact $contact, WhatsAppConversation $conversation, string $userId, array $resume, array $employment, EffectivePermissions $perms): void
    {
        match ($resume['action'] ?? null) {
            'payslip' => $this->payslip($contact, $conversation, $userId),
            'cert_link' => $this->certificateLink($contact, $conversation, $userId, (string) ($resume['id'] ?? '')),
            'cert_request' => $this->certificateRequest($contact, $conversation, $userId, $employment),
            'vac_submit' => $this->vacationSubmit($conversation, $userId, $employment, (string) ($resume['from'] ?? ''), (string) ($resume['to'] ?? '')),
            'decide' => $this->decide($conversation, $userId, $perms, (string) ($resume['code'] ?? ''), (bool) ($resume['approve'] ?? false), (string) ($resume['reason'] ?? '')),
            default => $this->say($conversation, 'not_understood'),
        };
    }

    // ------------------------------------------------------------------ Consultas (WHA-2)

    private function requests(WhatsAppConversation $conversation, string $userId): void
    {
        $ids = $this->employmentIds($userId);
        $lines = [];
        $vacations = DB::table('vacation_requests')->whereIn('employment_id', $ids)->whereNull('deleted_at')->where('status', '<>', 'draft')
            ->orderByDesc('created_at')->limit(5)->get(['starts_on', 'ends_on', 'days', 'status']);
        foreach ($vacations as $v) {
            $lines[] = trans('whatsapp.requests.vacation', ['from' => $this->date((string) $v->starts_on), 'to' => $this->date((string) $v->ends_on),
                'days' => self::number((string) $v->days), 'status' => trans('whatsapp.statuses.vacation.'.$v->status, [], $this->locale)], $this->locale);
        }
        $certificates = DB::table('certificate_requests')->whereIn('employment_id', $ids)->orderByDesc('created_at')->limit(3)->get(['kind', 'status', 'created_at']);
        foreach ($certificates as $c) {
            $lines[] = trans('whatsapp.requests.certificate', ['name' => trans('certificates.kinds.'.$c->kind, [], $this->locale),
                'date' => $this->date(substr((string) $c->created_at, 0, 10)), 'status' => trans('whatsapp.statuses.certificate.'.$c->status, [], $this->locale)], $this->locale);
        }
        $this->say($conversation, 'requests.text', ['items' => $lines === [] ? trans('whatsapp.requests.none', [], $this->locale) : implode("\n", $lines)]);
    }

    private function day(string $employmentId, CarbonImmutable $date): string
    {
        $d = $this->schedule->day($employmentId, $date->toDateString());
        $localized = $date->locale($this->locale);
        $label = $localized instanceof CarbonImmutable ? $localized->isoFormat('ddd DD/MM') : $date->format('d/m');
        if ($d['is_holiday'] && $d['segments'] === []) {
            return trans('whatsapp.schedule.holiday', ['day' => $label, 'name' => (string) $d['holiday_name']], $this->locale);
        }
        if ($d['is_rest_day'] || $d['segments'] === []) {
            return trans('whatsapp.schedule.rest', ['day' => $label], $this->locale);
        }
        $segments = array_map(fn (array $s): string => self::time($s['starts_at']).'–'.self::time($s['ends_at']), $d['segments']);

        return trans('whatsapp.schedule.work', ['day' => $label, 'segments' => implode(', ', $segments)], $this->locale);
    }

    private function pendingApprovals(WhatsAppConversation $conversation, string $userId): void
    {
        $pending = $this->approvals->pendingFor($userId, 'vacation_request');
        if ($pending === []) {
            $this->say($conversation, 'approvals.none');

            return;
        }
        $lines = [];
        foreach (array_slice($pending, 0, 10) as $p) {
            $v = DB::table('vacation_requests as v')->join('employments as e', 'e.id', '=', 'v.employment_id')->join('people as p', 'p.id', '=', 'e.person_id')
                ->where('v.id', $p['subject_id'])->first(['v.starts_on', 'v.ends_on', 'v.days', 'p.first_names', 'p.paternal_surname']);
            if ($v === null) {
                continue;
            }
            $lines[] = trans('whatsapp.approvals.item', ['code' => self::approvalCode($p['approval_request_id']), 'name' => trim($v->first_names.' '.$v->paternal_surname),
                'from' => $this->date((string) $v->starts_on), 'to' => $this->date((string) $v->ends_on), 'days' => self::number((string) $v->days)], $this->locale);
        }
        $this->say($conversation, 'approvals.list', ['items' => implode("\n", $lines)]);
    }

    // ------------------------------------------------------------------ Trámites

    private function payslip(WhatsAppContact $contact, WhatsAppConversation $conversation, string $userId): void
    {
        $payslip = $this->payslips->latestFor($this->employmentIds($userId));
        if ($payslip === null) {
            $this->say($conversation, 'payslip.none');

            return;
        }
        if ($this->settings->delivery() === 'portal') {
            $this->say($conversation, 'payslip.portal', ['period' => $payslip['period']]);

            return;
        }
        $link = $this->links->create($contact, $userId, 'payslip', $payslip['id']);
        $this->say($conversation, 'payslip.link', ['period' => $payslip['period'], 'url' => $link['url'], 'minutes' => $link['minutes']], 'payslip_link', $link['id']);
    }

    /**
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function certificatePick(WhatsAppContact $contact, WhatsAppConversation $conversation, string $choice, string $userId, array $employment, EffectivePermissions $perms): void
    {
        $items = (array) ($conversation->context['items'] ?? []);
        if ($choice === 'R') {
            $this->state($conversation, null, null);
            $this->stepUp($contact, $conversation, $userId, ['action' => 'cert_request'], $employment, $perms);

            return;
        }
        if (ctype_digit($choice) && isset($items[(int) $choice - 1])) {
            $this->state($conversation, null, null);
            $this->stepUp($contact, $conversation, $userId, ['action' => 'cert_link', 'id' => (string) $items[(int) $choice - 1]], $employment, $perms);

            return;
        }
        $this->say($conversation, 'certificates.pick');
    }

    private function certificateLink(WhatsAppContact $contact, WhatsAppConversation $conversation, string $userId, string $id): void
    {
        $owned = collect($this->certificates->issuedFor($this->employmentIds($userId), 50))->firstWhere('id', $id);
        if ($owned === null) {
            $this->say($conversation, 'certificates.pick');

            return;
        }
        if ($this->settings->delivery() === 'portal') {
            $this->say($conversation, 'certificates.portal', ['name' => $owned['name']]);

            return;
        }
        $link = $this->links->create($contact, $userId, 'certificate', $id);
        $this->say($conversation, 'certificates.link', ['name' => $owned['name'], 'url' => $link['url'], 'minutes' => $link['minutes']], 'certificate_link', $link['id']);
    }

    /**
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function certificateRequest(WhatsAppContact $contact, WhatsAppConversation $conversation, string $userId, array $employment): void
    {
        $r = $this->certificates->request($employment['id'], 'employment_certificate', $userId);
        if ($r['status'] === 'issued') {
            $this->say($conversation, 'certificates.requested_issued', [], 'certificate_request', $r['id']);
            $this->certificateLink($contact, $conversation, $userId, $r['id']);

            return;
        }
        $this->say($conversation, 'certificates.requested_pending', [], 'certificate_request', $r['id']);
    }

    /**
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function vacationDates(WhatsAppConversation $conversation, string $text, array $employment): void
    {
        $range = DateRangeParser::parse($text, LocalDate::today());
        if ($range === null) {
            $this->say($conversation, 'vacation.invalid_dates');

            return;
        }
        [$from, $to] = $range;
        $check = $this->vacations->evaluate($employment['id'], $from, $to);
        if ($check['blocking'] !== []) {
            $this->say($conversation, 'vacation.blocked', ['reasons' => implode("\n", $check['blocking'])]);

            return;
        }
        $this->state($conversation, 'vac_confirm', ['from' => $from, 'to' => $to]);
        $warnings = $check['warnings'] === [] ? '' : "\n".implode("\n", $check['warnings']);
        $this->say($conversation, 'vacation.preview', ['from' => $this->date($from), 'to' => $this->date($to), 'days' => self::number($check['days']),
            'available' => self::number($check['available']), 'warnings' => $warnings]);
    }

    /**
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function vacationSubmit(WhatsAppConversation $conversation, string $userId, array $employment, string $from, string $to): void
    {
        $this->state($conversation, null, null);
        if ($from === '' || $to === '') {
            $this->say($conversation, 'vacation.invalid_dates');

            return;
        }
        $r = $this->vacations->requestAndSubmit($employment['id'], $from, $to, $userId, 'whatsapp');
        $key = $r['status'] === 'approved' ? 'vacation.sent_approved' : 'vacation.sent_pending';
        $this->say($conversation, $key, ['from' => $this->date($from), 'to' => $this->date($to), 'days' => self::number($r['days'])], 'vacation_request', $r['id']);
    }

    private function decide(WhatsAppConversation $conversation, string $userId, EffectivePermissions $perms, string $code, bool $approve, string $reason): void
    {
        if (! $perms->has('workflow.approval_requests.approve')) {
            $this->say($conversation, 'option_unavailable');

            return;
        }
        $match = collect($this->approvals->pendingFor($userId, 'vacation_request'))->first(fn (array $p): bool => self::approvalCode($p['approval_request_id']) === $code);
        if ($match === null) {
            $this->say($conversation, 'approvals.unknown_code', ['code' => $code]);

            return;
        }
        if (! $approve && $reason === '') {
            $this->say($conversation, 'approvals.reason_required', ['code' => $code]);

            return;
        }
        $status = $this->approvals->decide($match['approval_request_id'], $userId, $approve ? 'approve' : 'reject', $approve ? null : $reason);
        $this->say($conversation, $approve ? 'approvals.approved' : 'approvals.rejected', ['code' => $code, 'status' => trans('whatsapp.statuses.approval.'.$status, [], $this->locale)],
            'approval_decision', $match['approval_request_id']);
    }

    /**
     * @param  array{id: string, legal_entity_id: string}  $employment
     */
    private function punch(WhatsAppConversation $conversation, InboundMessage $message, string $userId, array $employment, string $kind): void
    {
        $this->state($conversation, null, null);
        $r = $this->punches->punch($employment['id'], $kind, (float) $message->latitude, (float) $message->longitude, 'wa:'.$message->providerMessageId, $userId, 'whatsapp');
        $time = CarbonImmutable::parse($r['punched_at'])->setTimezone($this->timezone($employment['legal_entity_id']))->format('H:i');
        $label = trans('whatsapp.punch.kinds.'.$r['kind'], [], $this->locale);
        $this->say($conversation, $r['outside_geofence'] ? 'punch.observed' : 'punch.done', ['kind' => $label, 'time' => $time], 'time_punch', $r['id']);
    }

    private function handoff(WhatsAppConversation $conversation, string $reason): void
    {
        $this->state($conversation, 'handoff', ['reason' => $reason], resetAttempts: true);
        if ($conversation->handoff_requested_at === null) {
            $conversation->forceFill(['handoff_requested_at' => now()])->save();
            $this->outbox->record(DomainEventTypes::WHATSAPP_HANDOFF_REQUESTED, 'whatsapp_conversation', $conversation->id, ['conversation_id' => $conversation->id, 'reason' => $reason]);
            $this->audit->record('whatsapp.handoff_requested', 'whatsapp_conversation', $conversation->id, null, ['reason' => $reason]);
        }
        $this->say($conversation, $reason === 'sensitive' ? 'handoff.sensitive' : 'handoff.requested');
    }

    // ------------------------------------------------------------------ Apoyo

    private function failAttempt(WhatsAppConversation $conversation, string $flow): void
    {
        $attempts = $conversation->failed_attempts + 1;
        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->state($conversation, $flow === 'link' ? 'link_document' : null, null, resetAttempts: true);
            $this->say($conversation, $flow === 'link' ? 'link.failed' : 'step_up.failed');

            return;
        }
        $conversation->forceFill(['failed_attempts' => $attempts])->save();
        $this->say($conversation, $flow === 'link' ? 'link.code_invalid' : 'step_up.invalid', ['left' => self::MAX_ATTEMPTS - $attempts]);
    }

    /**
     * @param  array<string, mixed>|null  $context
     */
    private function state(WhatsAppConversation $conversation, ?string $intent, ?array $context, bool $resetAttempts = false): void
    {
        $conversation->forceFill(['intent' => $intent, 'context' => $context] + ($resetAttempts ? ['failed_attempts' => 0] : []))->save();
    }

    private function expireSession(WhatsAppConversation $conversation): void
    {
        $minutes = $this->settings->integer(ChannelSettings::SESSION, 30);
        if ($conversation->intent !== null && $conversation->last_message_at !== null && $conversation->last_message_at->lt(now()->subMinutes($minutes))) {
            $conversation->forceFill(['intent' => null, 'context' => null, 'failed_attempts' => 0])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $vars
     */
    private function say(WhatsAppConversation $conversation, string $key, array $vars = [], ?string $actionType = null, ?string $actionRef = null): void
    {
        $this->replies->queue($conversation, (string) trans('whatsapp.'.$key, $vars, $this->locale), $actionType, $actionRef);
    }

    /**
     * Relación vigente con que opera el colaborador (la activa más reciente, como el portal).
     *
     * @return array{id: string, legal_entity_id: string}|null
     */
    private function employment(string $userId): ?array
    {
        foreach ($this->employments->list($userId) as $e) {
            if (! $e['read_only']) {
                return ['id' => $e['id'], 'legal_entity_id' => $e['legal_entity_id']];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function employmentIds(string $userId): array
    {
        return array_map(fn (array $e): string => $e['id'], $this->employments->list($userId));
    }

    /** Las acciones del colaborador quedan a su nombre (auditoría y autor de las decisiones). */
    private function as(string $userId, callable $callback): void
    {
        $guard = Auth::guard('ayni');
        $previous = $guard->user();
        $guard->setUser(new GenericUser(['id' => $userId]));
        try {
            $callback();
        } finally {
            if ($previous !== null) {
                $guard->setUser($previous);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }
    }

    private function isSensitive(string $text): bool
    {
        $plain = mb_strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT', $text));
        foreach (self::SENSITIVE as $word) {
            if (str_contains($plain, $word)) {
                return true;
            }
        }

        return false;
    }

    private function organization(): string
    {
        $entity = DB::table('legal_entities')->whereNull('deleted_at')->orderBy('created_at')->first(['trade_name', 'legal_name']);

        return $entity === null ? (string) config('app.name', 'GestiaHR') : (string) ($entity->trade_name ?: $entity->legal_name);
    }

    private function timezone(string $legalEntityId): string
    {
        return (string) (DB::table('legal_entities')->where('id', $legalEntityId)->value('timezone') ?: config('app.timezone', 'UTC'));
    }

    private function localeOf(?string $locale): string
    {
        return in_array($locale, ['es', 'en', 'pt'], true) ? $locale : $this->settings->locale();
    }

    private function date(string $date): string
    {
        return CarbonImmutable::parse(substr($date, 0, 10))->format('d/m/Y');
    }

    private static function time(string $value): string
    {
        return preg_match('/(\d{2}):(\d{2})/', $value, $m) === 1 ? $m[1].':'.$m[2] : $value;
    }

    /** «15.00» → «15», «7.50» → «7.5». */
    private static function number(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
