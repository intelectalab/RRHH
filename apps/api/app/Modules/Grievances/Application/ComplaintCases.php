<?php

namespace App\Modules\Grievances\Application;

use App\Modules\Grievances\Domain\ComplaintStateMachine;
use App\Modules\Grievances\Domain\HarassmentProcedureStateMachine;
use App\Shared\Documents\SimplePdf;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Security\FieldCipher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * DEN-4 a DEN-8 · Gestión del caso de denuncia.
 *
 * - ME-37: recibida → admitida → en investigación → informe → resuelta → cerrada, o descartada. Cada cambio deja
 *   responsable y fecha en la bitácora del caso (complaint_events), no en la auditoría general: el caso no existe para
 *   quien no es receptor o investigador asignado (RN-DEN-03) y la auditoría general solo muestra actividad del canal.
 * - ME-48 · Ley 27942 y DS 014-2019-MIMP: la queja por hostigamiento sexual sigue además su procedimiento con plazos
 *   leídos de parámetros legales con vigencia (LegalDeadlines) y cada acto asentado en el libro del caso (CaseLedger).
 * - La IA no interviene: toda decisión la registra una persona asignada, con fundamento.
 */
final class ComplaintCases
{
    public const SUBJECT = 'complaint';

    public function __construct(
        private readonly ComplaintStateMachine $machine,
        private readonly HarassmentProcedureStateMachine $procedure,
        private readonly GrievanceAccess $access,
        private readonly LegalDeadlines $deadlines,
        private readonly CaseLedger $ledger,
        private readonly PublicChannel $channel,
        private readonly FileService $files,
        private readonly Notifier $notifier,
        private readonly OutboxWriter $outbox,
    ) {}

    // ------------------------------------------------------------------ Lectura

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, EffectivePermissions $p, array $filters): array
    {
        $ids = $this->access->visibleIds($userId, $p->has('grievances.cases.admit'));
        if ($ids === []) {
            return [];
        }
        $q = DB::table('complaints')->whereIn('id', $ids);
        foreach (['status', 'category', 'procedure_stage'] as $f) {
            if (isset($filters[$f])) {
                $q->where($f, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('received_on')->get()->map(fn (stdClass $c): array => $this->summary($c, $userId, $p))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id, string $userId, EffectivePermissions $p): array
    {
        $c = $this->visible($id, $userId, $p);
        $this->access->logAccess($id, $userId, 'case', $this->today($c));

        return $this->detail($c, $userId, $p);
    }

    /**
     * @return array<string, mixed>
     */
    public function ledgerOf(string $id, string $userId, EffectivePermissions $p): array
    {
        $c = $this->visible($id, $userId, $p);
        // DEN-8 · Solo los asignados leen los asientos, y la lectura queda registrada.
        if (! $this->access->isAssigned($id, $userId)) {
            throw Errors::forbidden('grievances.errors.assigned_only');
        }
        $this->access->logAccess($id, $userId, 'ledger', $this->today($c));

        return $this->ledger->read($id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function messages(string $id, string $userId, EffectivePermissions $p): array
    {
        $c = $this->visible($id, $userId, $p);
        $this->access->logAccess($id, $userId, 'messages', $this->today($c));
        DB::table('complaint_messages')->where('complaint_id', $id)->where('author_kind', 'reporter')->where('read_by_counterpart', false)->update(['read_by_counterpart' => true]);

        return array_values(DB::table('complaint_messages')->where('complaint_id', $id)->orderBy('seq')->get()
            ->map(fn (stdClass $m): array => ['id' => (string) $m->id, 'author' => (string) $m->author_kind, 'investigator_user_id' => $m->investigator_user_id,
                'body' => FieldCipher::decrypt((string) $m->body_enc), 'sent_on' => (string) $m->sent_on,
                'attachments' => $this->attachments($id, (string) $m->id)])->all());
    }

    /**
     * @return array{name: string, mime: string, contents: string}
     */
    public function attachment(string $id, string $attachmentId, string $userId, EffectivePermissions $p): array
    {
        $c = $this->visible($id, $userId, $p);
        $a = DB::table('complaint_attachments')->where('complaint_id', $id)->where('id', Errors::uuid($attachmentId) ?? '')->first();
        if ($a === null) {
            throw Errors::notFound();
        }
        $this->access->logAccess($id, $userId, 'attachment', $this->today($c));

        return $this->files->contentsForDownload((string) $a->stored_file_id, null, $userId);
    }

    // ------------------------------------------------------------------ Recepción

    /**
     * RN-DEN-12 · Registro por un tercero (receptor del canal), con consentimiento del denunciante.
     *
     * @param  array<string, mixed>  $input
     * @param  list<UploadedFile>  $uploads
     * @return array<string, mixed>
     */
    public function registerByThirdParty(string $channelId, array $input, array $uploads, string $userId): array
    {
        $channel = DB::table('complaint_channels')->where('id', Errors::uuid($channelId) ?? '')->whereNull('deleted_at')->first();
        if ($channel === null) {
            throw Errors::notFound();
        }
        $receivers = is_string($channel->receiver_user_ids) ? json_decode($channel->receiver_user_ids, true) : null;
        if (is_array($receivers) && $receivers !== [] && ! in_array($userId, $receivers, true)) {
            throw Errors::notFound();
        }

        return $this->channel->registerByThirdParty((string) $channel->id, $input, $uploads);
    }

    /**
     * ME-37 · admit. Clasifica y, si es hostigamiento sexual, abre los plazos del procedimiento desde la recepción.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function admit(string $id, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->asReceiver($id, $userId, $p);
        $this->assertTransition($c, ComplaintStateMachine::ADMIT);
        $severity = $input['severity'] ?? null;
        if ($severity !== null && ! in_array($severity, ['low', 'medium', 'high', 'critical'], true)) {
            throw Errors::invalid('severity', 'grievances.errors.severity', 'in');
        }
        $category = $input['category'] ?? $c->category;
        if (! is_string($category) || ! in_array($category, PublicChannel::CATEGORIES, true)) {
            throw Errors::invalid('category', 'grievances.errors.category', 'in');
        }
        $entity = Errors::uuid($input['legal_entity_id'] ?? null) ?? ($c->legal_entity_id === null ? null : (string) $c->legal_entity_id);
        if ($entity !== null && ! DB::table('legal_entities')->where('id', $entity)->exists()) {
            throw Errors::invalid('legal_entity_id', 'grievances.errors.legal_entity', 'exists');
        }
        $harassment = $category === 'sexual_harassment';
        if ($harassment && $entity === null) {
            // Los plazos y las comunicaciones a la autoridad son por empresa empleadora.
            throw Errors::invalid('legal_entity_id', 'grievances.errors.legal_entity_required', 'required');
        }
        $today = Today::for($entity);

        DB::transaction(function () use ($c, $userId, $severity, $category, $entity, $harassment, $today): void {
            $this->move($c, ComplaintStateMachine::ADMIT, ['admitted_on' => $today, 'severity' => $severity, 'category' => $category, 'legal_entity_id' => $entity,
                'procedure_stage' => $harassment ? ($c->procedure_stage ?? 'received') : null, 'ledger_chain_key' => $harassment ? CaseLedger::chain((string) $c->id) : null]);
            $this->event($c, 'admitted', $userId, $today, ['category' => $category]);
            if ($harassment) {
                $from = (string) $c->received_on;
                foreach (['care', 'protection_measures', 'referral', 'authority_complaint'] as $code) {
                    $this->deadlines->open((string) $c->id, (string) $entity, $code, $from, $userId);
                }
                $this->ledger->append((string) $c->id, 'admitted', $today, ['category' => $category]);
                $this->authorityCommunication($c, (string) $entity, 'harassment_complaint_received', 'authority_complaint');
            }
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * ME-37 · dismiss · RN-DEN-10: el descarte exige su fundamento, que el denunciante ve con su código.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function dismiss(string $id, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->asReceiver($id, $userId, $p);
        $this->assertTransition($c, ComplaintStateMachine::DISMISS);
        $reason = Errors::text($input['reason'] ?? null, 5000);
        if ($reason === null) {
            throw Errors::invalid('reason', 'grievances.errors.reason_required', 'required');
        }
        $today = $this->today($c);
        DB::transaction(function () use ($c, $userId, $reason, $today): void {
            $this->move($c, ComplaintStateMachine::DISMISS, ['dismissal_reason_enc' => FieldCipher::encrypt($reason), 'closed_on' => $today]);
            $this->event($c, 'closed', $userId, $today, ['action' => 'dismiss']);
            $this->deadlines->cancelOpen((string) $c->id);
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * DEN-5 · RN-DEN-04 · Asigna investigadores (o revoca). Nadie mencionado en la denuncia puede ser asignado.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function assign(string $id, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->asReceiver($id, $userId, $p);
        $this->assertTransition($c, ComplaintStateMachine::ASSIGN);
        $users = $this->uuidList($input['user_ids'] ?? null);
        $revoke = $this->uuidList($input['revoke_user_ids'] ?? null);
        $role = $input['role'] ?? 'investigator';
        if (! in_array($role, ['lead_investigator', 'investigator', 'committee_member', 'observer'], true)) {
            throw Errors::invalid('role', 'grievances.errors.role', 'in');
        }
        if ($users === [] && $revoke === []) {
            throw Errors::invalid('user_ids', 'grievances.errors.assignees_required', 'required');
        }
        $investigators = PermissionHolders::of('grievances.cases.view');
        foreach ($users as $u) {
            if (! in_array($u, $investigators, true)) {
                throw Errors::invalid('user_ids', 'grievances.errors.not_investigator', 'investigator');
            }
            if ($this->access->isInvolved((string) $c->id, $u)) {
                throw Errors::invalid('user_ids', 'grievances.errors.involved', 'involved');
            }
        }
        $today = $this->today($c);
        DB::transaction(function () use ($c, $userId, $users, $revoke, $role, $today): void {
            foreach ($users as $u) {
                $exists = DB::table('complaint_assignments')->where('complaint_id', $c->id)->where('user_id', $u)->first();
                if ($exists === null) {
                    DB::table('complaint_assignments')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $c->tenant_id, 'complaint_id' => $c->id, 'user_id' => $u, 'role' => $role]);
                } else {
                    DB::table('complaint_assignments')->where('id', $exists->id)->update(['role' => $role, 'revoked_at' => null, 'updated_at' => now()]);
                }
            }
            if ($revoke !== []) {
                DB::table('complaint_assignments')->where('complaint_id', $c->id)->whereIn('user_id', $revoke)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
            }
            $this->move($c, ComplaintStateMachine::ASSIGN, []);
            $this->event($c, 'assigned', $userId, $today, ['assigned' => count($users), 'revoked' => count($revoke)]);
            if ($users !== []) {
                $this->notifier->notify('grievances.assigned', $users, ['case' => $this->number((string) $c->id)], self::SUBJECT, (string) $c->id);
            }
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * DEN-5 · RN-DEN-04 · Registra a una persona mencionada; si estaba asignada, su asignación se revoca.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addInvolved(string $id, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->visible($id, $userId, $p);
        if (! $this->access->isAssigned($id, $userId) && ! $this->access->isReceiverOf($id, $userId, $p->has('grievances.cases.admit'))) {
            throw Errors::forbidden('grievances.errors.assigned_only');
        }
        $this->assertOpen($c);
        $employment = Errors::uuid($input['employment_id'] ?? null);
        if ($employment === null || ! DB::table('employments')->where('id', $employment)->exists()) {
            throw Errors::invalid('employment_id', 'grievances.errors.employment', 'exists');
        }
        $role = $input['role'] ?? null;
        if (! in_array($role, ['accused', 'witness', 'affected', 'other'], true)) {
            throw Errors::invalid('role', 'grievances.errors.involved_role', 'in');
        }
        if (DB::table('complaint_involved_people')->where('complaint_id', $id)->where('employment_id', $employment)->exists()) {
            throw new AyniException('conflict', 409, (string) trans('grievances.errors.already_involved'));
        }
        $note = Errors::text($input['note'] ?? null, 2000);
        $today = $this->today($c);
        DB::transaction(function () use ($c, $employment, $role, $note, $userId, $today): void {
            DB::table('complaint_involved_people')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $c->tenant_id, 'complaint_id' => $c->id,
                'employment_id' => $employment, 'role' => $role, 'note_enc' => $note === null ? null : FieldCipher::encrypt($note)]);
            $person = DB::table('employments')->where('id', $employment)->value('person_id');
            $users = DB::table('users')->where('person_id', $person)->pluck('id')->values()->all();
            if ($users !== []) {
                DB::table('complaint_assignments')->where('complaint_id', $c->id)->whereIn('user_id', $users)->whereNull('revoked_at')
                    ->update(['revoked_at' => now(), 'has_conflict_of_interest' => true, 'updated_at' => now()]);
            }
            $this->event($c, 'status_changed', $userId, $today, ['involved_added' => $role]);
        });

        return $this->fresh($id, $userId, $p);
    }

    // ------------------------------------------------------------------ Investigación

    /**
     * DEN-4 · Actuación de la bitácora (entrevista, evidencia o nota) con evidencia opcional limpia de metadatos.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addProceeding(string $id, string $userId, EffectivePermissions $p, array $input, ?UploadedFile $file): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        $this->assertOpen($c);
        $kind = $input['kind'] ?? null;
        if (! in_array($kind, ['hearing', 'evidence', 'note'], true)) {
            throw Errors::invalid('kind', 'grievances.errors.proceeding_kind', 'in');
        }
        $detail = Errors::text($input['detail'] ?? null, 10000);
        if ($detail === null) {
            throw Errors::invalid('detail', 'grievances.errors.detail_required', 'required');
        }
        $on = Errors::date($input['occurred_on'] ?? null) ?? $this->today($c);
        if ($on > $this->today($c)) {
            throw Errors::invalid('occurred_on', 'grievances.errors.future_date', 'before_or_equal');
        }
        if ($file !== null && ! in_array((string) $file->getMimeType(), MetadataStripper::MIMES, true)) {
            throw Errors::invalid('file', 'grievances.errors.file_type', 'mimes');
        }
        DB::transaction(function () use ($c, $userId, $kind, $detail, $on, $file): void {
            $this->event($c, 'hearing', $userId, $on, ['kind' => $kind, 'detail' => $detail]);
            if ($file !== null) {
                $this->channel->storeAttachments((string) $c->tenant_id, (string) $c->id, null, [$file], $userId);
            }
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * DEN-3 · Mensaje del investigador al denunciante (lo lee con su código).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function sendMessage(string $id, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        $this->assertOpen($c);
        $body = Errors::text($input['body'] ?? null, 5000);
        if ($body === null) {
            throw Errors::invalid('body', 'grievances.errors.message_required', 'required');
        }
        $today = $this->today($c);
        $messageId = (string) Str::uuid();
        DB::table('complaint_messages')->insert(['id' => $messageId, 'tenant_id' => $c->tenant_id, 'complaint_id' => $c->id, 'seq' => CaseSequence::next('complaint_messages', (string) $c->id), 'author_kind' => 'investigator',
            'investigator_user_id' => $userId, 'body_enc' => FieldCipher::encrypt($body), 'sent_on' => $today]);

        return ['id' => $messageId, 'sent_on' => $today];
    }

    /**
     * DEN-6 · RN-DEN-06 · Medida de protección dictada (fecha de otorgamiento).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addProtectionMeasure(string $id, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        if (! in_array($c->status, ['admitted', 'under_investigation', 'report_issued'], true)) {
            throw Errors::transition((string) $c->status, $this->allowed($c, $userId, $p), 'grievances.errors.case_not_open');
        }
        $measure = $input['measure'] ?? null;
        if (! in_array($measure, ['rotation', 'suspension_of_accused', 'restraining', 'remote_work', 'psychological_support', 'other'], true)) {
            throw Errors::invalid('measure', 'grievances.errors.measure', 'in');
        }
        $beneficiary = Errors::uuid($input['beneficiary_employment_id'] ?? null);
        if ($beneficiary !== null && ! DB::table('employments')->where('id', $beneficiary)->exists()) {
            throw Errors::invalid('beneficiary_employment_id', 'grievances.errors.employment', 'exists');
        }
        $today = $this->today($c);
        $issued = Errors::date($input['issued_on'] ?? null) ?? $today;
        if ($issued > $today || $issued < (string) $c->received_on) {
            throw Errors::invalid('issued_on', 'grievances.errors.measure_date', 'between');
        }
        $detail = Errors::text($input['detail'] ?? null, 5000);
        DB::transaction(function () use ($c, $userId, $measure, $beneficiary, $issued, $detail): void {
            $mid = (string) Str::uuid();
            DB::table('complaint_protection_measures')->insert(['id' => $mid, 'tenant_id' => $c->tenant_id, 'complaint_id' => $c->id, 'measure' => $measure,
                'beneficiary_employment_id' => $beneficiary, 'issued_on' => $issued, 'detail_enc' => $detail === null ? null : FieldCipher::encrypt($detail), 'status' => 'ordered']);
            $this->event($c, 'measure_issued', $userId, $issued, ['measure' => $measure]);
            if ($this->isHarassment($c)) {
                $this->ledger->append((string) $c->id, 'protection_measure_ordered', $issued, ['measure' => $measure, 'measure_id' => $mid]);
            }
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * DEN-6 · RN-DEN-06 · Ejecución de la medida (fecha de ejecución). La primera ejecutada cumple el plazo de medidas.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function implementMeasure(string $id, string $measureId, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        $m = DB::table('complaint_protection_measures')->where('complaint_id', $id)->where('id', Errors::uuid($measureId) ?? '')->first();
        if ($m === null) {
            throw Errors::notFound();
        }
        if ($m->status !== 'ordered') {
            throw Errors::transition((string) $m->status, [], 'grievances.errors.measure_not_ordered');
        }
        $today = $this->today($c);
        $on = Errors::date($input['implemented_on'] ?? null) ?? $today;
        if ($on > $today || $on < (string) $m->issued_on) {
            throw Errors::invalid('implemented_on', 'grievances.errors.measure_date', 'between');
        }
        DB::transaction(function () use ($c, $m, $on, $userId): void {
            DB::table('complaint_protection_measures')->where('id', $m->id)->update(['status' => 'implemented', 'implemented_on' => $on, 'updated_at' => now()]);
            $this->event($c, 'measure_issued', $userId, $on, ['implemented' => $m->measure]);
            if ($this->isHarassment($c)) {
                $met = $this->deadlines->meet((string) $c->id, 'protection_measures', $on);
                $this->ledger->append((string) $c->id, 'protection_measure_implemented', $on, ['measure_id' => (string) $m->id] + ($met === null ? [] : ['deadline' => $met['status'], 'days_late' => $met['days_late']]));
            }
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * DEN-6 · RN-DEN-06 · Ofrecimiento de atención médica y psicológica (1 día hábil desde la recepción).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function offerCare(string $id, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        if (! $this->isHarassment($c) || in_array($c->status, ['received', 'closed', 'dismissed'], true)) {
            throw Errors::transition((string) $c->status, $this->allowed($c, $userId, $p), 'grievances.errors.harassment_only');
        }
        $today = $this->today($c);
        $on = Errors::date($input['offered_on'] ?? null) ?? $today;
        if ($on > $today || $on < (string) $c->received_on) {
            throw Errors::invalid('offered_on', 'grievances.errors.measure_date', 'between');
        }
        if (DB::table('compliance_deadlines')->where('subject_id', $id)->where('deadline_code', 'care')->whereIn('status', ['met', 'met_late'])->exists()) {
            throw Errors::transition((string) $c->status, $this->allowed($c, $userId, $p), 'grievances.errors.care_already');
        }
        DB::transaction(function () use ($c, $on, $userId): void {
            $met = $this->deadlines->meet((string) $c->id, 'care', $on);
            $this->event($c, 'measure_issued', $userId, $on, ['care_offered' => true]);
            $this->ledger->append((string) $c->id, 'care_offered', $on, $met === null ? [] : ['deadline' => $met['status'], 'days_late' => $met['days_late']]);
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * DEN-6 · RN-DEN-15 · Traslado al comité (o delegado) vigente; los miembros mencionados se reemplazan por suplentes.
     *
     * @return array<string, mixed>
     */
    public function referToCommittee(string $id, string $userId, EffectivePermissions $p): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        $this->assertStage($c, HarassmentProcedureStateMachine::REFER, $userId, $p);
        if (! in_array($c->status, ['admitted', 'under_investigation'], true)) {
            throw Errors::transition((string) $c->status, $this->allowed($c, $userId, $p), 'grievances.errors.admit_first');
        }
        $today = $this->today($c);
        $committee = DB::table('harassment_committees')->where('legal_entity_id', $c->legal_entity_id)->where('status', 'active')->whereNull('deleted_at')
            ->where('term_start', '<=', $today)->where(fn ($q) => $q->whereNull('term_end')->orWhere('term_end', '>=', $today))->orderByDesc('term_start')->first();
        if ($committee === null) {
            throw Errors::invalid('harassment_committee_id', 'grievances.errors.no_committee', 'required');
        }
        $members = $this->committeeFor($committee, $id, $today);

        DB::transaction(function () use ($c, $committee, $userId, $today, $members): void {
            DB::table('complaints')->where('id', $c->id)->update(['harassment_committee_id' => $committee->id]);
            $this->stage($c, HarassmentProcedureStateMachine::REFER);
            $met = $this->deadlines->meet((string) $c->id, 'referral', $today);
            $this->deadlines->open((string) $c->id, (string) $c->legal_entity_id, 'committee_report', (string) $c->received_on, $userId);
            $this->event($c, 'status_changed', $userId, $today, ['stage' => 'referred_to_committee']);
            $this->ledger->append((string) $c->id, 'referred_to_committee', $today, ['committee_id' => (string) $committee->id, 'kind' => (string) $committee->kind,
                'substitutions' => $members['substitutions']] + ($met === null ? [] : ['deadline' => $met['status'], 'days_late' => $met['days_late']]));
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * @return array<string, mixed>
     */
    public function startInvestigation(string $id, string $userId, EffectivePermissions $p): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        $this->assertStage($c, HarassmentProcedureStateMachine::START, $userId, $p);
        if ($c->status !== 'under_investigation') {
            throw Errors::transition((string) $c->status, $this->allowed($c, $userId, $p), 'grievances.errors.assign_first');
        }
        $today = $this->today($c);
        DB::transaction(function () use ($c, $userId, $today): void {
            $this->stage($c, HarassmentProcedureStateMachine::START);
            $this->event($c, 'status_changed', $userId, $today, ['stage' => 'investigating']);
            $this->ledger->append((string) $c->id, 'investigation_started', $today, []);
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * ME-37 · issue_report. En hostigamiento cumple el plazo del informe y abre el de la decisión.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function issueReport(string $id, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        $this->assertTransition($c, ComplaintStateMachine::ISSUE_REPORT, $userId, $p);
        if ($this->isHarassment($c)) {
            $this->assertStage($c, HarassmentProcedureStateMachine::REPORT, $userId, $p);
        }
        $report = Errors::text($input['report'] ?? null, 50000);
        if ($report === null) {
            throw Errors::invalid('report', 'grievances.errors.report_required', 'required');
        }
        $today = $this->today($c);
        DB::transaction(function () use ($c, $userId, $report, $today): void {
            $this->move($c, ComplaintStateMachine::ISSUE_REPORT, ['report_enc' => FieldCipher::encrypt($report), 'report_on' => $today]);
            $this->event($c, 'report_issued', $userId, $today, []);
            if ($this->isHarassment($c)) {
                $this->stage($c, HarassmentProcedureStateMachine::REPORT);
                $met = $this->deadlines->meet((string) $c->id, 'committee_report', $today);
                $this->deadlines->open((string) $c->id, (string) $c->legal_entity_id, 'decision', $today, $userId);
                $this->ledger->append((string) $c->id, 'report_issued', $today, ['report_hash' => hash('sha256', $report)] + ($met === null ? [] : ['deadline' => $met['status'], 'days_late' => $met['days_late']]));
            }
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * ME-48 · decide. Una persona decide con fundamento; si concluye responsabilidad puede derivar a disciplina, que
     * recibe solo la conclusión necesaria y nunca la identidad del denunciante (RN-DIS-09).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function decide(string $id, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        $this->assertStage($c, HarassmentProcedureStateMachine::DECIDE, $userId, $p);
        $decision = Errors::text($input['decision'] ?? null, 20000);
        if ($decision === null) {
            throw Errors::invalid('decision', 'grievances.errors.decision_required', 'required');
        }
        $outcome = $input['outcome'] ?? null;
        if (! in_array($outcome, ['substantiated', 'partially_substantiated', 'unsubstantiated', 'redirected'], true)) {
            throw Errors::invalid('outcome', 'grievances.errors.outcome', 'in');
        }
        $refer = $this->uuidList($input['discipline_employment_ids'] ?? null);
        $conclusion = Errors::text($input['discipline_conclusion'] ?? null, 5000);
        if ($refer !== []) {
            $accused = DB::table('complaint_involved_people')->where('complaint_id', $id)->where('role', 'accused')->pluck('employment_id')->map(fn ($e) => (string) $e)->values()->all();
            if (array_diff($refer, $accused) !== [] || $conclusion === null || $outcome === 'unsubstantiated') {
                throw Errors::invalid('discipline_employment_ids', 'grievances.errors.discipline_referral', 'accused');
            }
        }
        $today = $this->today($c);
        DB::transaction(function () use ($c, $userId, $decision, $outcome, $today, $refer, $conclusion): void {
            DB::table('complaints')->where('id', $c->id)->update(['decided_on' => $today, 'decision_enc' => FieldCipher::encrypt($decision), 'outcome' => $outcome]);
            $this->stage($c, HarassmentProcedureStateMachine::DECIDE);
            $met = $this->deadlines->meet((string) $c->id, 'decision', $today);
            $this->deadlines->open((string) $c->id, (string) $c->legal_entity_id, 'authority_decision', $today, $userId);
            $this->authorityCommunication($c, (string) $c->legal_entity_id, 'harassment_decision', 'authority_decision');
            $this->event($c, 'resolution', $userId, $today, ['outcome' => $outcome]);
            $this->ledger->append((string) $c->id, 'decided', $today, ['outcome' => $outcome, 'decision_hash' => hash('sha256', $decision), 'referred_to_discipline' => count($refer)]
                + ($met === null ? [] : ['deadline' => $met['status'], 'days_late' => $met['days_late']]));
            foreach ($refer as $employment) {
                app(DisciplinaryCases::class)->openFromGrievance($employment, (string) $conclusion, $userId, $today);
            }
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * ME-37 · resolve · RN-DEN-10: resultado, fundamento para el denunciante y medidas.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function resolve(string $id, string $userId, EffectivePermissions $p, array $input): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        $this->assertTransition($c, ComplaintStateMachine::RESOLVE, $userId, $p);
        if ($this->isHarassment($c) && $c->procedure_stage !== 'decided') {
            throw Errors::transition((string) $c->status, $this->allowed($c, $userId, $p), 'grievances.errors.decide_first');
        }
        $resolution = Errors::text($input['resolution'] ?? null, 10000);
        if ($resolution === null) {
            throw Errors::invalid('resolution', 'grievances.errors.resolution_required', 'required');
        }
        $outcome = $input['outcome'] ?? $c->outcome;
        if (! in_array($outcome, ['substantiated', 'partially_substantiated', 'unsubstantiated', 'redirected'], true)) {
            throw Errors::invalid('outcome', 'grievances.errors.outcome', 'in');
        }
        $measures = Errors::text($input['measures'] ?? null, 5000);
        $today = $this->today($c);
        DB::transaction(function () use ($c, $userId, $resolution, $outcome, $measures, $today): void {
            $this->move($c, ComplaintStateMachine::RESOLVE, ['resolution_enc' => FieldCipher::encrypt($resolution), 'resolved_on' => $today, 'outcome' => $outcome]);
            $this->event($c, 'resolution', $userId, $today, ['outcome' => $outcome, 'measures' => $measures]);
            // RN-DEN-10 · Comunicación a las partes: el denunciante la lee con su código.
            DB::table('complaint_messages')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $c->tenant_id, 'complaint_id' => $c->id, 'seq' => CaseSequence::next('complaint_messages', (string) $c->id), 'author_kind' => 'system',
                'body_enc' => FieldCipher::encrypt($resolution), 'sent_on' => $today]);
            $this->event($c, 'notified', $userId, $today, ['to' => 'reporter']);
        });

        return $this->fresh($id, $userId, $p);
    }

    /**
     * ME-37 · close. En hostigamiento, las comunicaciones a la autoridad deben estar presentadas con su cargo.
     *
     * @return array<string, mixed>
     */
    public function close(string $id, string $userId, EffectivePermissions $p): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        $this->assertTransition($c, ComplaintStateMachine::CLOSE, $userId, $p);
        if ($c->resolution_enc === null || $c->outcome === null) {
            throw Errors::invalid('resolution', 'grievances.errors.resolution_required', 'required');
        }
        if ($this->isHarassment($c) && DB::table('authority_communications')->where('subject_type', self::SUBJECT)->where('subject_id', $id)->whereNotIn('status', ['sent', 'acknowledged', 'not_required'])->exists()) {
            throw Errors::invalid('authority_communications', 'grievances.errors.communications_pending', 'pending');
        }
        $today = $this->today($c);
        DB::transaction(function () use ($c, $userId, $today): void {
            $this->move($c, ComplaintStateMachine::CLOSE, ['closed_on' => $today]);
            if ($this->isHarassment($c)) {
                $this->stage($c, HarassmentProcedureStateMachine::CLOSE);
                $this->ledger->append((string) $c->id, 'closed', $today, ['outcome' => (string) $c->outcome]);
            }
            $this->deadlines->cancelOpen((string) $c->id);
            $this->event($c, 'closed', $userId, $today, []);
        });

        return $this->fresh($id, $userId, $p);
    }

    // ------------------------------------------------------------------ DEN-8 · Autoridad de trabajo

    /**
     * PDF de la comunicación a la autoridad: sin identidad del denunciante ni de las personas mencionadas.
     *
     * @return array{name: string, mime: string, contents: string}
     */
    public function communicationDocument(string $id, string $communicationId, string $userId, EffectivePermissions $p): array
    {
        $c = $this->visible($id, $userId, $p);
        $a = $this->communication($id, $communicationId);
        $entity = DB::table('legal_entities')->where('id', $a->legal_entity_id)->first(['legal_name', 'tax_id']);
        $lines = [
            (string) trans('grievances.authority.employer', ['name' => $entity->legal_name ?? '', 'ruc' => $entity->tax_id ?? '']),
            (string) trans('grievances.authority.case', ['case' => $this->number($id)]),
            (string) trans('grievances.authority.received_on', ['date' => (string) $c->received_on]),
        ];
        if ($a->kind === 'harassment_complaint_received') {
            $measures = DB::table('complaint_protection_measures')->where('complaint_id', $id)->orderBy('issued_on')->get();
            $lines[] = (string) trans('grievances.authority.measures_title');
            foreach ($measures as $m) {
                $lines[] = '- '.trans('grievances.measures.'.$m->measure).' · '.trans('grievances.authority.issued', ['date' => (string) $m->issued_on])
                    .($m->implemented_on === null ? '' : ' · '.trans('grievances.authority.implemented', ['date' => (string) $m->implemented_on]));
            }
            if ($measures->isEmpty()) {
                $lines[] = (string) trans('grievances.authority.no_measures');
            }
        } else {
            $lines[] = (string) trans('grievances.authority.decided_on', ['date' => (string) $c->decided_on]);
            $lines[] = (string) trans('grievances.authority.outcome', ['outcome' => trans('grievances.outcomes.'.($c->outcome ?? 'unsubstantiated'))]);
        }
        $this->access->logAccess($id, $userId, 'authority_document', $this->today($c));
        $pdf = SimplePdf::render((string) trans('grievances.authority.title_'.$a->kind), implode("\n", $lines), (string) trans('grievances.authority.footer'));

        return ['name' => 'comunicacion-'.$a->kind.'.pdf', 'mime' => 'application/pdf', 'contents' => $pdf];
    }

    /**
     * DEN-8 · Solo se da por presentada con el cargo adjunto.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function registerCommunication(string $id, string $communicationId, string $userId, EffectivePermissions $p, array $input, ?UploadedFile $file): array
    {
        $c = $this->asAssigned($id, $userId, $p);
        $a = $this->communication($id, $communicationId);
        if (! in_array($a->status, ['pending', 'overdue'], true)) {
            throw Errors::transition((string) $a->status, [], 'grievances.errors.communication_sent');
        }
        if ($file === null) {
            throw Errors::invalid('file', 'grievances.errors.receipt_required', 'required');
        }
        if (! in_array((string) $file->getMimeType(), ['application/pdf', 'image/png', 'image/jpeg'], true)) {
            throw Errors::invalid('file', 'grievances.errors.file_type', 'mimes');
        }
        $today = $this->today($c);
        $sent = Errors::date($input['sent_on'] ?? null);
        if ($sent === null || $sent > $today || $sent < (string) $c->received_on) {
            throw Errors::invalid('sent_on', 'grievances.errors.sent_on', 'date');
        }
        $code = $a->kind === 'harassment_complaint_received' ? 'authority_complaint' : 'authority_decision';
        DB::transaction(function () use ($c, $a, $file, $sent, $input, $userId, $code): void {
            $stored = $this->files->upload((string) $file->getContent(), 'cargo-'.$a->kind.'.'.($file->getClientOriginalExtension() ?: 'pdf'), (string) $file->getMimeType(), (string) $c->tenant_id, $userId, StoredFile::CLASSIFICATION_RESTRICTED);
            DB::table('authority_communications')->where('id', $a->id)->update(['status' => 'sent', 'sent_at' => $sent.' 00:00:00+00', 'receipt_file_id' => $stored->getKey(),
                'channel' => Errors::text($input['channel'] ?? null, 100) ?? $a->channel, 'receipt_reference' => Errors::text($input['receipt_reference'] ?? null, 200) ?? $a->receipt_reference, 'updated_at' => now()]);
            $met = $this->deadlines->meet((string) $c->id, $code, $sent);
            $this->event($c, 'notified', $userId, $sent, ['authority' => (string) $a->kind]);
            $this->ledger->append((string) $c->id, 'authority_communication_filed', $sent, ['kind' => (string) $a->kind, 'receipt_sha256' => hash('sha256', (string) $file->getContent())]
                + ($met === null ? [] : ['deadline' => $met['status'], 'days_late' => $met['days_late']]));
            $this->outbox->record(DomainEventTypes::GRIEVANCE_AUTHORITY_COMMUNICATION_FILED, 'authority_communication', (string) $a->id,
                ['communication_id' => (string) $a->id, 'kind' => (string) $a->kind, 'sent_on' => $sent]);
        });

        return $this->fresh($id, $userId, $p);
    }

    // ------------------------------------------------------------------ Presentación

    /**
     * @return array<string, mixed>
     */
    public function fresh(string $id, string $userId, EffectivePermissions $p): array
    {
        $c = DB::table('complaints')->where('id', $id)->first();
        if ($c === null) {
            throw Errors::notFound();
        }

        return $this->detail($c, $userId, $p);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(stdClass $c, string $userId, EffectivePermissions $p): array
    {
        $channel = DB::table('complaint_channels')->where('id', $c->complaint_channel_id)->value('name');
        $today = $this->today($c);

        return [
            'id' => (string) $c->id, 'number' => $this->number((string) $c->id), 'channel_id' => (string) $c->complaint_channel_id, 'channel_name' => (string) $channel,
            'legal_entity_id' => $c->legal_entity_id, 'category' => (string) $c->category, 'anonymous' => (bool) $c->is_anonymous,
            'received_by_third_party' => (bool) $c->received_by_third_party, 'status' => (string) $c->status, 'severity' => $c->severity,
            'procedure_stage' => $c->procedure_stage, 'harassment_committee_id' => $c->harassment_committee_id,
            'received_on' => (string) $c->received_on, 'admitted_on' => $c->admitted_on, 'report_on' => $c->report_on, 'decided_on' => $c->decided_on,
            'resolved_on' => $c->resolved_on, 'closed_on' => $c->closed_on, 'outcome' => $c->outcome,
            'investigators' => array_values(DB::table('complaint_assignments')->where('complaint_id', $c->id)->whereNull('revoked_at')->get(['user_id', 'role'])
                ->map(fn (stdClass $a): array => ['user_id' => (string) $a->user_id, 'role' => (string) $a->role, 'active' => true])->all()),
            'deadlines' => $this->deadlines->forComplaint((string) $c->id, $today),
            'authority_communications' => $this->communications((string) $c->id),
            'unread_messages' => DB::table('complaint_messages')->where('complaint_id', $c->id)->where('author_kind', 'reporter')->where('read_by_counterpart', false)->count(),
            'allowed_actions' => $this->allowed($c, $userId, $p),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(stdClass $c, string $userId, EffectivePermissions $p): array
    {
        $id = (string) $c->id;
        $out = $this->summary($c, $userId, $p);
        $identity = DB::table('complaint_identities')->where('complaint_id', $id)->first();
        $out['investigators'] = DB::table('complaint_assignments as a')->join('users as u', 'u.id', '=', 'a.user_id')->where('a.complaint_id', $id)->orderBy('a.assigned_at')
            ->get(['a.user_id', 'a.role', 'a.revoked_at', 'a.has_conflict_of_interest', 'u.display_name'])
            ->map(fn (stdClass $a): array => ['user_id' => (string) $a->user_id, 'name' => (string) ($a->display_name ?? ''), 'role' => (string) $a->role,
                'active' => $a->revoked_at === null, 'conflict_of_interest' => (bool) $a->has_conflict_of_interest])->values()->all();
        $out += [
            'description' => FieldCipher::decrypt((string) $c->description_enc),
            'incident_period' => $c->incident_period_text,
            'location' => $c->location_text_enc === null ? null : FieldCipher::decrypt((string) $c->location_text_enc),
            'involved_people' => [
                'reported_text' => $c->involved_people_enc === null ? null : FieldCipher::decrypt((string) $c->involved_people_enc),
                'registered' => DB::table('complaint_involved_people as ip')->join('employments as e', 'e.id', '=', 'ip.employment_id')->join('people as pe', 'pe.id', '=', 'e.person_id')
                    ->where('ip.complaint_id', $id)->get(['ip.id', 'ip.employment_id', 'ip.role', 'ip.note_enc', 'pe.first_names', 'pe.paternal_surname', 'pe.maternal_surname'])
                    ->map(fn (stdClass $r): array => ['id' => (string) $r->id, 'employment_id' => (string) $r->employment_id, 'role' => (string) $r->role,
                        'name' => trim($r->first_names.' '.$r->paternal_surname.' '.($r->maternal_surname ?? '')), 'note' => $r->note_enc === null ? null : FieldCipher::decrypt((string) $r->note_enc)])->values()->all(),
            ],
            // Identidad del denunciante identificado: solo con grievances.cases.identity.view (lo aplica SensitiveFields).
            'reporter' => $identity === null ? null : ['name' => FieldCipher::decrypt((string) $identity->reporter_name_enc),
                'contact' => $identity->reporter_contact_enc === null ? null : FieldCipher::decrypt((string) $identity->reporter_contact_enc),
                'consent_to_disclose' => (bool) $identity->consent_to_disclose],
            'report' => $c->report_enc === null ? null : FieldCipher::decrypt((string) $c->report_enc),
            'decision' => $c->decision_enc === null ? null : FieldCipher::decrypt((string) $c->decision_enc),
            'resolution' => $c->resolution_enc === null ? null : FieldCipher::decrypt((string) $c->resolution_enc),
            'dismissal_reason' => $c->dismissal_reason_enc === null ? null : FieldCipher::decrypt((string) $c->dismissal_reason_enc),
            'protection_measures' => DB::table('complaint_protection_measures')->where('complaint_id', $id)->orderBy('issued_on')->get()
                ->map(fn (stdClass $m): array => ['id' => (string) $m->id, 'measure' => (string) $m->measure, 'beneficiary_employment_id' => $m->beneficiary_employment_id,
                    'issued_on' => (string) $m->issued_on, 'implemented_on' => $m->implemented_on, 'status' => (string) $m->status,
                    'detail' => $m->detail_enc === null ? null : FieldCipher::decrypt((string) $m->detail_enc)])->values()->all(),
            'events' => DB::table('complaint_events as ev')->leftJoin('users as u', 'u.id', '=', 'ev.actor_user_id')->where('ev.complaint_id', $id)->where('ev.event', '!=', 'accessed')
                ->orderBy('ev.seq')->get(['ev.event', 'ev.occurred_on', 'ev.detail_enc', 'u.display_name'])
                ->map(fn (stdClass $e): array => ['event' => (string) $e->event, 'on' => (string) $e->occurred_on, 'by' => $e->display_name,
                    'detail' => $e->detail_enc === null ? null : json_decode(FieldCipher::decrypt((string) $e->detail_enc), true)])->values()->all(),
            'attachments' => $this->attachments($id, null),
            'accesses' => DB::table('complaint_events')->where('complaint_id', $id)->where('event', 'accessed')->count(),
        ];

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function attachments(string $complaintId, ?string $messageId): array
    {
        $q = DB::table('complaint_attachments as a')->join('stored_files as f', 'f.id', '=', 'a.stored_file_id')->where('a.complaint_id', $complaintId);
        if ($messageId !== null) {
            $q->where('a.complaint_message_id', $messageId);
        }

        return array_values($q->orderBy('f.original_name')->get(['a.id', 'f.original_name', 'f.mime_type', 'f.size_bytes', 'a.complaint_message_id'])
            ->map(fn (stdClass $a): array => ['id' => (string) $a->id, 'name' => (string) $a->original_name, 'mime' => (string) $a->mime_type, 'size_bytes' => (int) $a->size_bytes,
                'from_reporter' => $a->complaint_message_id !== null && DB::table('complaint_messages')->where('id', $a->complaint_message_id)->value('author_kind') === 'reporter'])->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function communications(string $complaintId): array
    {
        return array_values(DB::table('authority_communications')->where('subject_type', self::SUBJECT)->where('subject_id', $complaintId)->orderBy('created_at')->get()
            ->map(fn (stdClass $a): array => ['id' => (string) $a->id, 'kind' => (string) $a->kind, 'authority' => (string) $a->authority,
                'due_on' => $a->due_at === null ? null : substr((string) $a->due_at, 0, 10), 'sent_on' => $a->sent_at === null ? null : substr((string) $a->sent_at, 0, 10),
                'status' => (string) $a->status, 'channel' => $a->channel, 'receipt_reference' => $a->receipt_reference, 'has_receipt' => $a->receipt_file_id !== null])->all());
    }

    /**
     * Acciones que el usuario puede ejecutar ahora (estado del caso, etapa del procedimiento y su permiso).
     *
     * @return list<string>
     */
    private function allowed(stdClass $c, string $userId, EffectivePermissions $p): array
    {
        $id = (string) $c->id;
        $receiver = $this->access->isReceiverOf($id, $userId, $p->has('grievances.cases.admit'));
        $assigned = $this->access->isAssigned($id, $userId);
        $out = [];
        foreach ($this->machine->allowedActions((string) $c->status) as $a) {
            $byReceiver = in_array($a, [ComplaintStateMachine::ADMIT, ComplaintStateMachine::DISMISS, ComplaintStateMachine::ASSIGN], true);
            if (($byReceiver ? $receiver : $assigned) && ! ($this->isHarassment($c) && $a === ComplaintStateMachine::ISSUE_REPORT && $c->procedure_stage !== 'investigating')
                && ! ($this->isHarassment($c) && $a === ComplaintStateMachine::RESOLVE && $c->procedure_stage !== 'decided')) {
                $out[] = $a;
            }
        }
        if ($assigned && in_array($c->status, ['admitted', 'under_investigation', 'report_issued'], true)) {
            $out[] = 'add_protection_measure';
        }
        if ($assigned && $this->isHarassment($c) && ! in_array($c->status, ['received', 'closed', 'dismissed'], true)) {
            foreach ($this->procedure->allowedActions((string) ($c->procedure_stage ?? 'received')) as $a) {
                if (in_array($a, [HarassmentProcedureStateMachine::REFER, HarassmentProcedureStateMachine::START, HarassmentProcedureStateMachine::DECIDE], true)) {
                    $out[] = $a;
                }
            }
            if (! DB::table('compliance_deadlines')->where('subject_id', $id)->where('deadline_code', 'care')->whereIn('status', ['met', 'met_late'])->exists()) {
                $out[] = 'offer_care';
            }
        }
        $out = array_values(array_unique(array_filter($out, fn (string $a): bool => $p->has('grievances.cases.'.$a))));

        return array_map(fn (string $a): string => str_replace('_', '-', $a), $out);
    }

    // ------------------------------------------------------------------ Apoyo

    private function visible(string $id, string $userId, EffectivePermissions $p): stdClass
    {
        $id = Errors::uuid($id) ?? '';
        if ($id === '' || ! $this->access->canSee($id, $userId, $p->has('grievances.cases.admit'))) {
            throw Errors::notFound();
        }
        /** @var stdClass $c */
        $c = DB::table('complaints')->where('id', $id)->lockForUpdate()->first();

        return $c;
    }

    private function asReceiver(string $id, string $userId, EffectivePermissions $p): stdClass
    {
        $c = $this->visible($id, $userId, $p);
        if (! $this->access->isReceiverOf((string) $c->id, $userId, $p->has('grievances.cases.admit'))) {
            throw Errors::forbidden('grievances.errors.receiver_only');
        }

        return $c;
    }

    private function asAssigned(string $id, string $userId, EffectivePermissions $p): stdClass
    {
        $c = $this->visible($id, $userId, $p);
        if (! $this->access->isAssigned((string) $c->id, $userId)) {
            throw Errors::forbidden('grievances.errors.assigned_only');
        }

        return $c;
    }

    private function assertTransition(stdClass $c, string $action, ?string $userId = null, ?EffectivePermissions $p = null): void
    {
        if (! $this->machine->can((string) $c->status, $action)) {
            throw Errors::transition((string) $c->status, $userId === null || $p === null ? array_values($this->machine->allowedActions((string) $c->status)) : $this->allowed($c, $userId, $p), 'grievances.errors.transition');
        }
    }

    private function assertStage(stdClass $c, string $action, string $userId, EffectivePermissions $p): void
    {
        if (! $this->isHarassment($c) || ! $this->procedure->can((string) ($c->procedure_stage ?? 'received'), $action) || in_array($c->status, ['received', 'closed', 'dismissed'], true)) {
            throw Errors::transition((string) $c->status, $this->allowed($c, $userId, $p), 'grievances.errors.stage');
        }
    }

    private function assertOpen(stdClass $c): void
    {
        if (in_array($c->status, ['closed', 'dismissed'], true)) {
            throw Errors::transition((string) $c->status, [], 'grievances.errors.case_not_open');
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function move(stdClass $c, string $action, array $extra): void
    {
        try {
            $to = $this->machine->getNextState((string) $c->status, $action);
        } catch (InvalidTransitionException) {
            throw Errors::transition((string) $c->status, array_values($this->machine->allowedActions((string) $c->status)), 'grievances.errors.transition');
        }
        DB::table('complaints')->where('id', $c->id)->update(['status' => $to, 'lock_version' => DB::raw('lock_version + 1')] + $extra);
        $c->status = $to;
    }

    private function stage(stdClass $c, string $action): void
    {
        $to = $this->procedure->getNextState((string) ($c->procedure_stage ?? 'received'), $action);
        DB::table('complaints')->where('id', $c->id)->update(['procedure_stage' => $to]);
        $c->procedure_stage = $to;
    }

    /**
     * Bitácora del caso: responsable y fecha de cada acto (sin hora).
     *
     * @param  array<string, mixed>  $detail
     */
    private function event(stdClass $c, string $event, ?string $userId, string $on, array $detail): void
    {
        DB::table('complaint_events')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $c->tenant_id, 'complaint_id' => $c->id, 'seq' => CaseSequence::next('complaint_events', (string) $c->id), 'event' => $event,
            'actor_user_id' => $userId, 'detail_enc' => $detail === [] ? null : FieldCipher::encrypt((string) json_encode($detail, JSON_THROW_ON_ERROR)), 'occurred_on' => $on]);
    }

    /**
     * DEN-8 · Comunicación pendiente a la autoridad de trabajo con el vencimiento del plazo legal; sale por el outbox
     * hacia el puerto de la autoridad (el adaptador de fábrica no tiene canal electrónico: se presenta a mano).
     */
    private function authorityCommunication(stdClass $c, string $entity, string $kind, string $deadline): void
    {
        $due = DB::table('compliance_deadlines')->where('subject_id', $c->id)->where('deadline_code', $deadline)->value('due_at');
        $exists = DB::table('authority_communications')->where('subject_type', self::SUBJECT)->where('subject_id', $c->id)->where('kind', $kind)->exists();
        if ($exists) {
            return;
        }
        $id = (string) Str::uuid();
        DB::table('authority_communications')->insert(['id' => $id, 'tenant_id' => $c->tenant_id, 'legal_entity_id' => $entity, 'authority' => 'mtpe',
            'subject_type' => self::SUBJECT, 'subject_id' => $c->id, 'kind' => $kind, 'due_at' => $due, 'contains_identity' => false, 'status' => 'pending']);
        $this->outbox->record(DomainEventTypes::GRIEVANCE_AUTHORITY_COMMUNICATION_PREPARED, 'authority_communication', $id,
            ['communication_id' => $id, 'kind' => $kind, 'legal_entity_id' => $entity, 'due_on' => $due === null ? null : substr((string) $due, 0, 10)]);
    }

    private function communication(string $complaintId, string $communicationId): stdClass
    {
        $a = DB::table('authority_communications')->where('subject_type', self::SUBJECT)->where('subject_id', $complaintId)->where('id', Errors::uuid($communicationId) ?? '')->first();
        if ($a === null) {
            throw Errors::notFound();
        }

        return $a;
    }

    /**
     * RN-DEN-15 · Integrantes que intervienen: los titulares mencionados se reemplazan por un suplente de su misma
     * representación; sin suplente disponible no se traslada (422).
     *
     * @return array{members: list<string>, substitutions: int}
     */
    private function committeeFor(stdClass $committee, string $complaintId, string $today): array
    {
        $rows = DB::table('harassment_committee_members')->where('harassment_committee_id', $committee->id)
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $today))->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->get();
        $involved = DB::table('complaint_involved_people')->where('complaint_id', $complaintId)->pluck('employment_id')->map(fn ($e) => (string) $e)->values()->all();
        $members = [];
        $subs = 0;
        $usedAlternates = [];
        foreach ($rows->where('is_alternate', false) as $m) {
            if (! in_array((string) $m->employment_id, $involved, true)) {
                $members[] = (string) $m->employment_id;

                continue;
            }
            $alt = $rows->first(fn (stdClass $a): bool => (bool) $a->is_alternate && $a->represents === $m->represents
                && ! in_array((string) $a->employment_id, $involved, true) && ! in_array((string) $a->id, $usedAlternates, true));
            if ($alt === null) {
                throw Errors::invalid('harassment_committee_id', 'grievances.errors.no_alternate', 'alternate');
            }
            $usedAlternates[] = (string) $alt->id;
            $members[] = (string) $alt->employment_id;
            $subs++;
        }
        if ($members === []) {
            throw Errors::invalid('harassment_committee_id', 'grievances.errors.no_committee', 'required');
        }

        return ['members' => $members, 'substitutions' => $subs];
    }

    private function isHarassment(stdClass $c): bool
    {
        return $c->category === 'sexual_harassment' && $c->procedure_stage !== null;
    }

    private function today(stdClass $c): string
    {
        return Today::for($c->legal_entity_id === null ? null : (string) $c->legal_entity_id);
    }

    public function number(string $id): string
    {
        return 'DN-'.strtoupper(substr(str_replace('-', '', $id), 0, 8));
    }

    /**
     * @return list<string>
     */
    private function uuidList(mixed $v): array
    {
        if (! is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $x) {
            $u = Errors::uuid($x);
            if ($u === null) {
                throw Errors::invalid('user_ids', 'grievances.errors.uuid', 'uuid');
            }
            $out[] = $u;
        }

        return array_values(array_unique($out));
    }
}
