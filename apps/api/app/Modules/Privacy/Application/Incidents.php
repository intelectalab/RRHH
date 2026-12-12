<?php

namespace App\Modules\Privacy\Application;

use App\Modules\Privacy\Application\PrivacyAccess as Access;
use App\Modules\Privacy\Application\Support as S;
use App\Modules\Privacy\Domain\PrivacyIncidentStateMachine as Machine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * PRI-4 · Incidentes de seguridad de datos personales: registro con el plazo de notificación a la autoridad (parámetro
 * legal en horas desde la detección), contención, notificación con su cargo archivado y cierre. La respuesta muestra
 * el tiempo que queda para notificar.
 */
final class Incidents
{
    public const SEVERITIES = ['low', 'medium', 'high'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
        private readonly Machine $machine,
        private readonly Deadlines $deadlines,
        private readonly FileService $files,
    ) {}

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters): array
    {
        $q = DB::table('privacy_incidents');
        foreach (['status', 'severity', 'legal_entity_id'] as $f) {
            if (($filters[$f] ?? '') !== '') {
                $q->where($f, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('detected_at')->limit(500)->get()->map(fn (\stdClass $i): array => $this->present($i))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, array $input): array
    {
        $entity = S::uuid($input, 'legal_entity_id');
        if ($entity !== null && ! DB::table('legal_entities')->where('id', $entity)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('legal_entity_id', (string) trans('privacy.errors.legal_entity'));
        }
        $detected = $this->datetime($input, 'detected_at') ?? CarbonImmutable::now();
        if ($detected->isFuture()) {
            throw Access::invalid('detected_at', (string) trans('privacy.errors.future'));
        }
        $due = $this->deadlines->incidentDue($detected, $entity);
        $values = ['legal_entity_id' => $entity, 'title' => (string) S::text($input, 'title', true, 200), 'detected_at' => $detected, 'notification_due_at' => $due,
            'description_enc' => Crypt::encryptString((string) S::text($input, 'description', true, 10000)),
            'data_categories' => S::pgArray(S::list($input, 'data_categories') ?? []), 'affected_count' => $this->int($input, 'affected_count'),
            'severity' => S::choice($input, 'severity', self::SEVERITIES), 'owner_user_id' => $this->owner($input, $userId), 'status' => 'detected'];
        $id = DB::transaction(function () use ($values): string {
            $id = (string) DB::table('privacy_incidents')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $values);
            $this->audit->record('privacy.incident_opened', 'PrivacyIncident', $id, null, array_diff_key($values, ['description_enc' => true]));
            $this->outbox->record(DomainEventTypes::PRIVACY_INCIDENT_OPENED, 'privacy_incident', $id, ['incident_id' => $id,
                'notification_due_at' => $values['notification_due_at']->toIso8601String()]);

            return $id;
        });

        return $this->show($id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $i = $this->find($id);
        $this->machine->getNextState((string) $i->status, Machine::UPDATE);
        $values = [];
        foreach (['title' => 200, 'measures' => 5000] as $k => $max) {
            if (array_key_exists($k, $input)) {
                $values[$k] = S::text($input, $k, $k === 'title', $max);
            }
        }
        if (array_key_exists('description', $input)) {
            $values['description_enc'] = Crypt::encryptString((string) S::text($input, 'description', true, 10000));
        }
        if (array_key_exists('data_categories', $input)) {
            $values['data_categories'] = S::pgArray(S::list($input, 'data_categories') ?? []);
        }
        if (array_key_exists('affected_count', $input)) {
            $values['affected_count'] = $this->int($input, 'affected_count');
        }
        if (array_key_exists('severity', $input)) {
            $values['severity'] = S::choice($input, 'severity', self::SEVERITIES);
        }
        if (array_key_exists('owner_user_id', $input)) {
            $values['owner_user_id'] = $this->owner($input, null);
        }
        if ($values !== []) {
            DB::transaction(function () use ($id, $values): void {
                DB::table('privacy_incidents')->where('id', $id)->update($values);
                $this->audit->record('privacy.incident_updated', 'PrivacyIncident', $id, null, array_diff_key($values, ['description_enc' => true]));
            });
        }

        return $this->show($id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function act(string $id, string $action, array $input): array
    {
        $i = $this->find($id);
        $next = $this->machine->getNextState((string) $i->status, $action);
        $values = ['status' => $next];
        switch ($action) {
            case Machine::CONTAIN:
                $values['containment'] = S::text($input, 'containment', true, 5000);
                break;
            case Machine::MARK_NOTIFIED:
                // El cargo de la notificación se adjunta antes: la notificación completa queda archivada con él.
                if ($i->notification_receipt_file_id === null) {
                    throw Access::invalid('notification_receipt_file_id', (string) trans('privacy.errors.receipt_required'));
                }
                $values['notification_reference'] = S::text($input, 'notification_reference', true, 200);
                $values['authority_notified_at'] = $this->datetime($input, 'notified_at') ?? now();
                if (S::bool($input, 'subjects_notified', false)) {
                    $values['subjects_notified_at'] = $values['authority_notified_at'];
                }
                break;
            case Machine::CLOSE:
                if ($i->containment === null) {
                    throw Access::invalid('containment', (string) trans('privacy.errors.close_needs_containment'));
                }
                if ($i->authority_notified_at === null && $i->severity !== 'low') {
                    throw Access::invalid('authority_notified_at', (string) trans('privacy.errors.close_needs_notification'));
                }
                $values['closed_at'] = now();
                $values['measures'] = S::text($input, 'measures', false, 5000) ?? $i->measures;
                break;
        }
        DB::transaction(function () use ($id, $i, $values, $action): void {
            DB::table('privacy_incidents')->where('id', $id)->update($values);
            $this->audit->record('privacy.incident_'.$action, 'PrivacyIncident', $id, ['status' => $i->status], $values);
        });

        return $this->show($id);
    }

    /** @return array<string, mixed> */
    public function attachReceipt(string $userId, string $id, mixed $file): array
    {
        $i = $this->find($id);
        $this->machine->getNextState((string) $i->status, Machine::ATTACH_RECEIPT);
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            throw Access::invalid('file', (string) trans('privacy.errors.file'));
        }
        $stored = $this->files->upload($file, $file->getClientOriginalName(), (string) $file->getMimeType(), null, $userId, StoredFile::CLASSIFICATION_CONFIDENTIAL);
        DB::transaction(function () use ($id, $stored): void {
            DB::table('privacy_incidents')->where('id', $id)->update(['notification_receipt_file_id' => $stored->id]);
            $this->audit->record('privacy.incident_receipt_attached', 'PrivacyIncident', $id, null, ['notification_receipt_file_id' => $stored->id]);
        });

        return $this->show($id);
    }

    private function find(string $id): \stdClass
    {
        $i = DB::table('privacy_incidents')->where('id', $id)->first();
        if ($i === null) {
            throw Access::notFound();
        }

        return $i;
    }

    /** @param  array<string, mixed>  $input */
    private function owner(array $input, ?string $default): ?string
    {
        $owner = S::uuid($input, 'owner_user_id') ?? $default;
        if ($owner !== null && ! DB::table('users')->where('id', $owner)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('owner_user_id', (string) trans('privacy.errors.user'));
        }

        return $owner;
    }

    /** @param  array<string, mixed>  $input */
    private function int(array $input, string $key): ?int
    {
        $v = $input[$key] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw Access::invalid($key, (string) trans('privacy.errors.invalid', ['field' => $key]));
        }

        return (int) $v;
    }

    /** @param  array<string, mixed>  $input */
    private function datetime(array $input, string $key): ?CarbonImmutable
    {
        $v = S::text($input, $key, false, 40);
        if ($v === null) {
            return null;
        }
        try {
            return CarbonImmutable::parse($v);
        } catch (\Throwable) {
            throw Access::invalid($key, (string) trans('privacy.errors.invalid', ['field' => $key]));
        }
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $i): array
    {
        $due = CarbonImmutable::parse((string) $i->notification_due_at);
        $pending = $i->authority_notified_at === null && $i->status !== 'closed';
        try {
            $description = Crypt::decryptString((string) $i->description_enc);
        } catch (\Throwable) {
            $description = '';
        }

        return ['id' => (string) $i->id, 'legal_entity_id' => $i->legal_entity_id === null ? null : (string) $i->legal_entity_id, 'title' => (string) $i->title,
            'description' => $description, 'data_categories' => S::fromPg($i->data_categories), 'affected_count' => $i->affected_count === null ? null : (int) $i->affected_count,
            'severity' => $i->severity, 'detected_at' => S::iso($i->detected_at), 'notification_due_at' => $due->toIso8601String(),
            'hours_left' => $pending ? round(CarbonImmutable::now()->diffInMinutes($due, false) / 60, 1) : null,
            'overdue' => $pending && $due->isPast(), 'containment' => $i->containment, 'measures' => $i->measures,
            'authority_notified_at' => S::iso($i->authority_notified_at), 'subjects_notified_at' => S::iso($i->subjects_notified_at),
            'notification_reference' => $i->notification_reference,
            'notification_receipt_file_id' => $i->notification_receipt_file_id === null ? null : (string) $i->notification_receipt_file_id,
            'status' => $i->status, 'owner_user_id' => $i->owner_user_id === null ? null : (string) $i->owner_user_id,
            'allowed_actions' => array_values(array_map(fn (string $a): string => str_replace('_', '-', $a),
                array_diff($this->machine->allowedActions((string) $i->status), [Machine::UPDATE, Machine::ATTACH_RECEIPT]))),
            'created_at' => S::iso($i->created_at), 'updated_at' => S::iso($i->updated_at)];
    }
}
