<?php

namespace App\Modules\Platform\Application\Web;

use App\Modules\Platform\Application\Console\ConsoleAudit;
use App\Modules\Platform\Domain\Web\WebComplaintStateMachine;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use App\Shared\Exceptions\AyniException;
use App\Shared\LegalParameters\LegalParameters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WEB-12 · Libro de reclamaciones virtual del sitio. Cada hoja recibe un código correlativo por año (LR-AAAA-NNNNNN)
 * y la fecha límite de respuesta, que sale del parámetro legal libro_reclamaciones_plazo_respuesta_dias (días
 * hábiles; por validar con el asesor legal): sin parámetro vigente la hoja se registra igual y la fecha queda vacía.
 * El consumidor recibe la copia de su hoja y la respuesta por correo (outbox web_messages). La consola revisa,
 * responde y cierra por acción; el libro nunca borra hojas.
 */
final class ComplaintsBook
{
    public const PARAMETER = 'libro_reclamaciones_plazo_respuesta_dias';

    public function __construct(
        private readonly PublicFormGuard $guard,
        private readonly WebMessages $messages,
        private readonly WebComplaintStateMachine $machine,
        private readonly LegalParameters $parameters,
        private readonly ConsoleAudit $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function register(array $input, ?string $ip, ?string $idempotencyKey): array
    {
        $this->guard->check($input, $ip);
        if ($idempotencyKey !== null) {
            $existing = DB::table('web_complaints')->where('idempotency_key', $idempotencyKey)->first();
            if ($existing instanceof \stdClass) {
                return $this->receipt($existing);
            }
        }
        $now = CarbonImmutable::now('America/Lima');
        $due = $this->dueOn($now);
        $id = (string) Str::uuid();

        DB::transaction(function () use ($id, $input, $now, $due, $idempotencyKey): void {
            // Correlativo por año: el bloqueo evita que dos hojas simultáneas reciban el mismo número.
            DB::statement("SELECT pg_advisory_xact_lock(hashtext('web_complaints.code'))");
            $prefix = 'LR-'.$now->format('Y').'-';
            $last = DB::table('web_complaints')->where('code', 'like', $prefix.'%')->orderByDesc('code')->value('code');
            $next = $last === null ? 1 : ((int) substr((string) $last, strlen($prefix))) + 1;
            $code = $prefix.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
            $amount = $input['claimed_amount'] ?? null;

            DB::table('web_complaints')->insert([
                'id' => $id, 'code' => $code, 'kind' => (string) $input['kind'],
                'consumer_name' => trim((string) $input['consumer_name']),
                'consumer_doc_type' => $input['consumer_doc_type'] ?? null, 'consumer_doc' => $input['consumer_doc'] ?? null,
                'consumer_email' => mb_strtolower(trim((string) $input['consumer_email'])), 'consumer_phone' => $input['consumer_phone'] ?? null,
                'consumer_address' => $input['consumer_address'] ?? null,
                'is_minor' => (bool) ($input['is_minor'] ?? false), 'guardian_name' => $input['guardian_name'] ?? null,
                'good_type' => (string) ($input['good_type'] ?? 'service'), 'good_description' => $input['good_description'] ?? null,
                'claimed_amount' => is_array($amount) ? (string) $amount['amount'] : null,
                'claimed_currency' => is_array($amount) ? strtoupper((string) $amount['currency']) : null,
                'detail' => (string) $input['detail'], 'request' => (string) $input['request'],
                'due_on' => $due, 'locale' => $input['locale'] ?? 'es', 'idempotency_key' => $idempotencyKey,
            ]);
            $this->mailCopy($id, $code, $input, $now, $due);
        });

        $row = DB::table('web_complaints')->where('id', $id)->first();
        if (! $row instanceof \stdClass) {
            throw new AyniException('not_found', 404);
        }

        return $this->receipt($row);
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function list(?string $status, ?string $q, int $page, int $perPage): array
    {
        $query = DB::table('web_complaints')
            ->when($status !== null && $status !== '', fn ($w) => $w->where('status', $status))
            ->when($q !== null && $q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'ilike', '%'.$q.'%')->orWhere('consumer_email', 'ilike', '%'.$q.'%')->orWhere('consumer_name', 'ilike', '%'.$q.'%')));
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('created_at')->forPage($page, $perPage)->get();

        return ['data' => array_values($rows->map(fn ($r): array => $this->present($r))->all()), 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total]];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function review(string $id, PlatformUser $actor): array
    {
        $row = $this->find($id);
        $next = $this->machine->getNextState((string) $row->status, WebComplaintStateMachine::REVIEW);
        DB::transaction(function () use ($row, $next, $actor): void {
            DB::table('web_complaints')->where('id', $row->id)->update(['status' => $next, 'assigned_platform_user_id' => $actor->id]);
            $this->audit->record('web_complaint.review', $actor, 'web_complaint', (string) $row->id, ['status' => $row->status], ['status' => $next]);
        });

        return $this->show((string) $row->id);
    }

    /**
     * Responde por escrito y envía la respuesta al correo del consumidor en la misma transacción (outbox).
     *
     * @return array<string, mixed>
     */
    public function answer(string $id, string $answer, PlatformUser $actor): array
    {
        $row = $this->find($id);
        $next = $this->machine->getNextState((string) $row->status, WebComplaintStateMachine::ANSWER);
        DB::transaction(function () use ($row, $next, $answer, $actor): void {
            DB::table('web_complaints')->where('id', $row->id)->update([
                'status' => $next, 'answer' => $answer, 'answered_at' => now(),
                'assigned_platform_user_id' => $row->assigned_platform_user_id ?? $actor->id,
            ]);
            $locale = (string) ($row->locale ?? 'es');
            $this->messages->queue('complaint_answer', (string) $row->consumer_email, $locale,
                'platform.web.mail.complaint_answer_subject', 'platform.web.mail.complaint_answer_body',
                ['name' => (string) $row->consumer_name, 'code' => (string) $row->code, 'kind' => $this->kindLabel((string) $row->kind, $locale), 'answer' => $answer],
                'web_complaint', (string) $row->id);
            $this->audit->record('web_complaint.answer', $actor, 'web_complaint', (string) $row->id, ['status' => $row->status], ['status' => $next, 'answer' => $answer]);
        });

        return $this->show((string) $row->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function close(string $id, PlatformUser $actor): array
    {
        $row = $this->find($id);
        $next = $this->machine->getNextState((string) $row->status, WebComplaintStateMachine::CLOSE);
        DB::transaction(function () use ($row, $next, $actor): void {
            DB::table('web_complaints')->where('id', $row->id)->update(['status' => $next, 'closed_at' => now()]);
            $this->audit->record('web_complaint.close', $actor, 'web_complaint', (string) $row->id, ['status' => $row->status], ['status' => $next]);
        });

        return $this->show((string) $row->id);
    }

    /**
     * Fecha límite en días hábiles desde el registro: se saltan sábados, domingos y feriados nacionales del catálogo.
     */
    public function dueOn(CarbonImmutable $from): ?string
    {
        $param = $this->parameters->at('PE', self::PARAMETER, $from->toDateString());
        if ($param === null || ! is_numeric($param['value'])) {
            return null;
        }
        $days = (int) $param['value'];
        $holidays = DB::table('country_holidays')->where('country_code', 'PE')->whereNull('region_code')
            ->whereBetween('holiday_date', [$from->toDateString(), $from->addDays($days * 3 + 15)->toDateString()])
            ->pluck('holiday_date')->map(fn ($d): string => substr((string) $d, 0, 10))->all();
        $day = $from->startOfDay();
        $counted = 0;
        while ($counted < $days) {
            $day = $day->addDay();
            if ($day->isWeekend() || in_array($day->toDateString(), $holidays, true)) {
                continue;
            }
            $counted++;
        }

        return $day->toDateString();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function mailCopy(string $id, string $code, array $input, CarbonImmutable $now, ?string $due): void
    {
        $locale = (string) ($input['locale'] ?? 'es');
        $replace = [
            'name' => (string) $input['consumer_name'], 'code' => $code, 'kind' => $this->kindLabel((string) $input['kind'], $locale),
            'date' => $now->format('d/m/Y H:i'), 'detail' => (string) $input['detail'], 'request' => (string) $input['request'],
            'due' => $due === null ? (string) trans('platform.web.mail.complaint_due_pending', [], $locale) : CarbonImmutable::parse($due)->format('d/m/Y'),
        ];
        $this->messages->queue('complaint_received', mb_strtolower(trim((string) $input['consumer_email'])), $locale,
            'platform.web.mail.complaint_subject', 'platform.web.mail.complaint_body', $replace, 'web_complaint', $id);
    }

    private function kindLabel(string $kind, string $locale): string
    {
        return (string) trans('platform.web.complaint_kinds.'.$kind, [], $locale);
    }

    private function find(string $id): \stdClass
    {
        $row = Str::isUuid($id) ? DB::table('web_complaints')->where('id', $id)->first() : null;
        if (! $row instanceof \stdClass) {
            throw new AyniException('not_found', 404);
        }

        return $row;
    }

    /**
     * Lo que ve el consumidor al registrar su hoja.
     *
     * @return array<string, mixed>
     */
    private function receipt(\stdClass $r): array
    {
        return [
            'id' => (string) $r->id, 'code' => (string) $r->code, 'kind' => (string) $r->kind, 'status' => (string) $r->status,
            'due_on' => $r->due_on === null ? null : substr((string) $r->due_on, 0, 10),
            'consumer_email' => (string) $r->consumer_email, 'created_at' => (string) $r->created_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r): array
    {
        $today = CarbonImmutable::now('America/Lima')->toDateString();
        $due = $r->due_on === null ? null : substr((string) $r->due_on, 0, 10);

        $out = [
            'id' => (string) $r->id,
            'code' => (string) $r->code,
            'kind' => (string) $r->kind,
            'consumer_name' => (string) $r->consumer_name,
            'consumer_doc_type' => $r->consumer_doc_type ?? null,
            'consumer_doc' => $r->consumer_doc,
            'consumer_email' => (string) $r->consumer_email,
            'consumer_phone' => $r->consumer_phone,
            'consumer_address' => $r->consumer_address ?? null,
            'is_minor' => (bool) ($r->is_minor ?? false),
            'guardian_name' => $r->guardian_name ?? null,
            'good_type' => (string) ($r->good_type ?? 'service'),
            'good_description' => $r->good_description ?? null,
            'detail' => (string) $r->detail,
            'request' => (string) $r->request,
            'status' => (string) $r->status,
            'answer' => $r->answer,
            'answered_at' => $r->answered_at,
            'due_on' => $due,
            'overdue' => $due !== null && in_array($r->status, ['received', 'in_review'], true) && $due < $today,
            'closed_at' => $r->closed_at ?? null,
            'assigned_platform_user_id' => $r->assigned_platform_user_id,
            'allowed_actions' => $this->machine->allowedActions((string) $r->status),
            'created_at' => (string) $r->created_at,
            'updated_at' => (string) $r->updated_at,
        ];
        // El monto reclamado va como {amount, currency} solo si la hoja lo indica.
        if (($r->claimed_amount ?? null) !== null) {
            $out['claimed_amount'] = ['amount' => (string) $r->claimed_amount, 'currency' => (string) $r->claimed_currency];
        }

        return $out;
    }
}
