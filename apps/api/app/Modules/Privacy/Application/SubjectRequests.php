<?php

namespace App\Modules\Privacy\Application;

use App\Modules\Privacy\Application\PrivacyAccess as Access;
use App\Modules\Privacy\Application\Support as S;
use App\Modules\Privacy\Domain\SubjectRequestStateMachine as Machine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PRI-2 · ME-39 · Solicitudes de derechos sobre datos personales (acceso, rectificación, cancelación, oposición,
 * portabilidad e información).
 *
 * - El plazo sale del parámetro legal del tipo de derecho cuando está confirmado; mientras no lo esté, del plazo
 *   interno de la organización (privacidad.plazo_interno_dias_habiles), y la solicitud lo dice (due_basis «internal»).
 *   Se cuenta en días hábiles desde el día siguiente a la recepción.
 * - El formulario público entra en verificación de identidad; admitir registra la identidad verificada.
 * - Denegar exige el fundamento; la exportación de acceso o portabilidad es un archivo JSON con los datos del titular,
 *   sin datos de terceros.
 */
final class SubjectRequests
{
    public const KINDS = ['access', 'rectification', 'cancellation', 'opposition', 'portability', 'information'];

    public function __construct(
        private readonly Access $access,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
        private readonly Machine $machine,
        private readonly Deadlines $deadlines,
        private readonly PersonalDataExport $export,
        private readonly FileService $files,
    ) {}

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = $this->scoped($userId, 'privacy.subject_requests.view');
        foreach (['status', 'kind', 'person_id', 'legal_entity_id'] as $f) {
            if (($filters[$f] ?? '') !== '') {
                $q->where('r.'.$f, $filters[$f]);
            }
        }
        if (($filters['overdue'] ?? '') === 'true') {
            $q->whereIn('r.status', ['received', 'verifying_identity', 'in_progress'])->where('r.due_on', '<', now()->toDateString());
        }

        return array_values($q->orderBy('r.due_on')->limit(500)->get()->map(fn (\stdClass $r): array => $this->present($r))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id, string $permission = 'privacy.subject_requests.view'): array
    {
        return $this->present($this->find($userId, $id, $permission));
    }

    /**
     * Solicitud registrada por el personal (papel, correo) o desde el portal del titular.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, array $input): array
    {
        if (! $this->access->orgWide($userId, 'privacy.subject_requests.create')) {
            throw Access::notFound();
        }
        $person = S::uuid($input, 'person_id');
        $candidate = S::uuid($input, 'candidate_id');
        if ($person !== null && ! DB::table('people')->where('id', $person)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('person_id', (string) trans('privacy.errors.person'));
        }
        if ($candidate !== null && ! DB::table('candidates')->where('id', $candidate)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('candidate_id', (string) trans('privacy.errors.candidate'));
        }
        $name = S::text($input, 'requester_name', $person === null && $candidate === null, 200);
        $id = $this->insert([
            'person_id' => $person, 'candidate_id' => $candidate, 'kind' => (string) S::choice($input, 'kind', self::KINDS, true),
            'description' => S::text($input, 'description', false, 5000), 'channel' => S::choice($input, 'channel', ['email', 'paper', 'portal']) ?? 'paper',
            'received_on' => S::dateInput($input, 'received_on') ?? now()->toDateString(), 'legal_entity_id' => $this->entity($input, $person),
            'requester_name' => $name, 'requester_contact' => S::text($input, 'requester_contact', false, 200),
            'requester_document' => S::text($input, 'requester_document', false, 40), 'assignee_user_id' => S::uuid($input, 'assignee_user_id'),
        ], 'received');

        return $this->show($userId, $id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $userId, string $id, array $input): array
    {
        $r = $this->find($userId, $id, 'privacy.subject_requests.update');
        $this->machine->getNextState((string) $r->status, Machine::UPDATE);
        $values = [];
        if (array_key_exists('description', $input)) {
            $values['description'] = S::text($input, 'description', false, 5000);
        }
        if (array_key_exists('assignee_user_id', $input)) {
            $assignee = S::uuid($input, 'assignee_user_id');
            if ($assignee !== null && ! DB::table('users')->where('id', $assignee)->whereNull('deleted_at')->exists()) {
                throw Access::invalid('assignee_user_id', (string) trans('privacy.errors.user'));
            }
            $values['assignee_user_id'] = $assignee;
        }
        if (array_key_exists('requester_contact', $input)) {
            $contact = S::text($input, 'requester_contact', false, 200);
            $values['requester_contact_enc'] = $contact === null ? null : FieldCipher::encrypt($contact);
        }
        if ($values !== []) {
            DB::transaction(function () use ($id, $r, $values): void {
                DB::table('data_subject_requests')->where('id', $id)->update($values);
                $this->audit->record('privacy.request_updated', 'SubjectRequest', $id, ['assignee_user_id' => $r->assignee_user_id],
                    array_diff_key($values, ['requester_contact_enc' => true]));
            });
        }

        return $this->show($userId, $id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function act(string $userId, string $id, string $action, array $input): array
    {
        $permission = match ($action) {
            Machine::RESOLVE => 'privacy.subject_requests.resolve',
            Machine::REJECT => 'privacy.subject_requests.reject',
            default => 'privacy.subject_requests.update',
        };
        $r = $this->find($userId, $id, $permission);
        $next = $this->machine->getNextState((string) $r->status, $action);
        $values = ['status' => $next];
        switch ($action) {
            case Machine::ADMIT:
                $values['identity_verified_at'] = now();
                $values['identity_evidence'] = S::text($input, 'identity_evidence', true, 1000);
                break;
            case Machine::RESOLVE:
                $values['resolution'] = S::text($input, 'resolution', true, 5000);
                $values['retained_parts'] = S::text($input, 'retained_parts', false, 2000);
                $values['answered_on'] = now()->toDateString();
                if (in_array($r->kind, ['access', 'portability'], true) && $r->export_file_id === null && $r->person_id !== null) {
                    throw Access::invalid('export_file_id', (string) trans('privacy.errors.export_first'));
                }
                break;
            case Machine::REJECT:
                // RN-PRI · La denegación lleva su fundamento legal.
                $values['rejection_reason'] = S::text($input, 'reason', true, 2000);
                $values['answered_on'] = now()->toDateString();
                break;
            case Machine::CLOSE:
                $values['closed_at'] = now();
                break;
        }
        DB::transaction(function () use ($id, $r, $values, $action): void {
            DB::table('data_subject_requests')->where('id', $id)->update($values);
            $this->audit->record('privacy.request_'.$action, 'SubjectRequest', $id, ['status' => $r->status], array_diff_key($values, ['identity_evidence' => true]));
            if (in_array($action, [Machine::RESOLVE, Machine::REJECT], true)) {
                $this->outbox->record(DomainEventTypes::PRIVACY_REQUEST_RESOLVED, 'subject_request', $id, ['request_id' => $id, 'kind' => (string) $r->kind, 'status' => $values['status']]);
            }
        });

        return $this->show($userId, $id, $permission);
    }

    /**
     * Exportación estructurada (JSON) de los datos del titular para atender el acceso o la portabilidad.
     *
     * @return array<string, mixed>
     */
    public function exportData(string $userId, string $id): array
    {
        $r = $this->find($userId, $id, 'privacy.subject_requests.resolve');
        $this->machine->getNextState((string) $r->status, Machine::EXPORT);
        if ($r->person_id === null) {
            throw Access::conflict('no_person', (string) trans('privacy.errors.export_no_person'));
        }
        $data = $this->export->build((string) $r->person_id);
        $file = $this->files->upload(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'datos-personales-'.now()->format('Ymd').'.json', 'application/json', null, $userId, StoredFile::CLASSIFICATION_CONFIDENTIAL);
        DB::transaction(function () use ($id, $r, $file, $userId): void {
            DB::table('data_subject_requests')->where('id', $id)->update(['export_file_id' => $file->id]);
            $this->audit->record('privacy.request_exported', 'SubjectRequest', $id, null, ['export_file_id' => $file->id]);
            $this->export->logAccess((string) $r->person_id, $userId, 'export', 'SubjectRequest', $id);
        });

        return $this->show($userId, $id, 'privacy.subject_requests.resolve') + ['download_url' => $this->files->getSignedUrl((string) $file->id, null, $userId)];
    }

    // ---------- Portal ----------

    /** @return list<array<string, mixed>> */
    public function mine(string $userId): array
    {
        $person = $this->personOf($userId);

        return array_values($this->base()->where('r.person_id', $person)->orderByDesc('r.received_on')->get()->map(fn (\stdClass $r): array => $this->present($r))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createMine(string $userId, array $input): array
    {
        $person = $this->personOf($userId);
        $id = $this->insert(['person_id' => $person, 'candidate_id' => null, 'kind' => (string) S::choice($input, 'kind', self::KINDS, true),
            'description' => S::text($input, 'description', false, 5000), 'channel' => 'portal', 'received_on' => now()->toDateString(),
            'legal_entity_id' => $this->entity([], $person), 'requester_name' => null, 'requester_contact' => null, 'requester_document' => null,
            'assignee_user_id' => null], 'received');

        return $this->present($this->base()->where('r.id', $id)->firstOrFail());
    }

    // ---------- Formulario público ----------

    /**
     * La organización sale del host. Entra en verificación de identidad y devuelve un código de seguimiento.
     *
     * @param  array<string, mixed>  $input
     * @return array{tracking_code: string, kind: string, status: string, due_on: string, due_basis: string}
     */
    public function createPublic(array $input): array
    {
        $code = strtoupper(Str::random(10));
        $id = $this->insert(['person_id' => null, 'candidate_id' => null, 'kind' => (string) S::choice($input, 'kind', self::KINDS, true),
            'description' => S::text($input, 'description', false, 5000), 'channel' => 'public_form', 'received_on' => now()->toDateString(),
            'legal_entity_id' => null, 'requester_name' => S::text($input, 'requester_name', true, 200),
            'requester_contact' => S::text($input, 'requester_contact', true, 200), 'requester_document' => S::text($input, 'requester_document', true, 40),
            'assignee_user_id' => null, 'tracking_code_hash' => hash('sha256', $code)], 'verifying_identity');
        $r = DB::table('data_subject_requests')->where('id', $id)->first();

        return ['tracking_code' => $code, 'kind' => (string) $r?->kind, 'status' => (string) $r?->status, 'due_on' => (string) S::date($r?->due_on),
            'due_basis' => (string) $r?->due_basis];
    }

    /** @return array{kind: string, status: string, received_on: string, due_on: string, answered_on: string|null} */
    public function track(mixed $code): array
    {
        $r = is_string($code) && $code !== '' ? DB::table('data_subject_requests')->where('tracking_code_hash', hash('sha256', strtoupper(trim($code))))->first() : null;
        if ($r === null) {
            throw Access::notFound();
        }

        return ['kind' => (string) $r->kind, 'status' => (string) $r->status, 'received_on' => (string) S::date($r->received_on),
            'due_on' => (string) S::date($r->due_on), 'answered_on' => S::date($r->answered_on)];
    }

    // ---------- Internos ----------

    /** @param  array<string, mixed>  $v */
    private function insert(array $v, string $status): string
    {
        $due = $this->deadlines->forRequest((string) $v['kind'], (string) $v['received_on'], $v['legal_entity_id']);

        return DB::transaction(function () use ($v, $status, $due): string {
            $id = (string) DB::table('data_subject_requests')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'person_id' => $v['person_id'], 'candidate_id' => $v['candidate_id'],
                'legal_entity_id' => $v['legal_entity_id'], 'kind' => $v['kind'], 'description' => $v['description'], 'channel' => $v['channel'],
                'received_on' => $v['received_on'], 'due_on' => $due['due_on'], 'due_basis' => $due['basis'], 'status' => $status,
                'requester_name_enc' => $v['requester_name'] === null ? null : FieldCipher::encrypt((string) $v['requester_name']),
                'requester_contact_enc' => $v['requester_contact'] === null ? null : FieldCipher::encrypt((string) $v['requester_contact']),
                'requester_document_enc' => $v['requester_document'] === null ? null : FieldCipher::encrypt((string) $v['requester_document']),
                'assignee_user_id' => $v['assignee_user_id'], 'tracking_code_hash' => $v['tracking_code_hash'] ?? null,
            ]);
            $this->audit->record('privacy.request_received', 'SubjectRequest', $id, null, ['kind' => $v['kind'], 'channel' => $v['channel'],
                'due_on' => $due['due_on'], 'due_basis' => $due['basis']]);
            $this->outbox->record(DomainEventTypes::PRIVACY_REQUEST_RECEIVED, 'subject_request', $id, ['request_id' => $id, 'kind' => (string) $v['kind'], 'due_on' => $due['due_on']]);

            return $id;
        });
    }

    /** @param  array<string, mixed>  $input */
    private function entity(array $input, ?string $person): ?string
    {
        $entity = S::uuid($input, 'legal_entity_id');
        if ($entity !== null) {
            if (! DB::table('legal_entities')->where('id', $entity)->whereNull('deleted_at')->exists()) {
                throw Access::invalid('legal_entity_id', (string) trans('privacy.errors.legal_entity'));
            }

            return $entity;
        }
        if ($person === null) {
            return null;
        }
        $e = DB::table('employments')->where('person_id', $person)->whereNull('deleted_at')->orderByRaw("status = 'active' DESC")->orderByDesc('hire_date')->value('legal_entity_id');

        return $e === null ? null : (string) $e;
    }

    private function scoped(string $userId, string $permission): Builder
    {
        $q = $this->base();
        $people = $this->access->personIds($userId, $permission);
        if ($people !== null) {
            $q->whereIn('r.person_id', $people === [] ? ['00000000-0000-0000-0000-000000000000'] : $people);
        }

        return $q;
    }

    private function find(string $userId, string $id, string $permission): \stdClass
    {
        $r = $this->scoped($userId, $permission)->where('r.id', $id)->first();
        if ($r === null) {
            throw Access::notFound();
        }

        return $r;
    }

    private function personOf(string $userId): string
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        if ($person === null) {
            throw Access::invalid('person_id', (string) trans('privacy.errors.no_person'));
        }

        return (string) $person;
    }

    private function base(): Builder
    {
        return DB::table('data_subject_requests AS r')->leftJoin('people AS p', 'p.id', '=', 'r.person_id')
            ->select('r.*', 'p.first_names', 'p.paternal_surname', 'p.maternal_surname');
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $r): array
    {
        $open = in_array($r->status, ['received', 'verifying_identity', 'in_progress'], true);
        $today = CarbonImmutable::now()->toDateString();
        $due = (string) S::date($r->due_on);
        $daysLeft = $open ? $this->deadlines->businessDaysLeft($r->legal_entity_id, $today, $due) : null;
        $name = $r->requester_name_enc !== null ? self::decrypt((string) $r->requester_name_enc) : S::personName($r->person_id === null ? null : $r);

        return ['id' => (string) $r->id, 'person_id' => $r->person_id === null ? null : (string) $r->person_id,
            'candidate_id' => $r->candidate_id === null ? null : (string) $r->candidate_id,
            'legal_entity_id' => $r->legal_entity_id === null ? null : (string) $r->legal_entity_id,
            'requester_name' => $name, 'requester_contact' => $r->requester_contact_enc === null ? null : self::decrypt((string) $r->requester_contact_enc),
            'kind' => $r->kind, 'description' => $r->description, 'channel' => $r->channel, 'received_on' => S::date($r->received_on), 'due_on' => $due,
            'due_basis' => $r->due_basis ?? 'internal', 'days_left' => $daysLeft, 'overdue' => $open && $due < $today, 'status' => $r->status,
            'assignee_user_id' => $r->assignee_user_id === null ? null : (string) $r->assignee_user_id, 'identity_verified_at' => S::iso($r->identity_verified_at),
            'resolution' => $r->resolution, 'rejection_reason' => $r->rejection_reason, 'retained_parts' => $r->retained_parts,
            'export_file_id' => $r->export_file_id === null ? null : (string) $r->export_file_id, 'answered_on' => S::date($r->answered_on),
            'allowed_actions' => array_values(array_map(fn (string $a): string => str_replace('_', '-', $a),
                array_diff($this->machine->allowedActions((string) $r->status), [Machine::UPDATE]))),
            'created_at' => S::iso($r->created_at), 'updated_at' => S::iso($r->updated_at)];
    }

    private static function decrypt(string $v): ?string
    {
        try {
            return FieldCipher::decrypt($v);
        } catch (\Throwable) {
            return null;
        }
    }
}
