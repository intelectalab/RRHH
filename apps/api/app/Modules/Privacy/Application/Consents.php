<?php

namespace App\Modules\Privacy\Application;

use App\Modules\Privacy\Application\PrivacyAccess as Access;
use App\Modules\Privacy\Application\Support as S;
use App\Modules\Privacy\Domain\ConsentTextStateMachine;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PRI-1 · Finalidades de tratamiento, textos de consentimiento versionados y consentimientos.
 *
 * - Cada consentimiento guarda la versión y la huella del texto aceptado (y el texto publicado al que pertenece).
 * - Un texto publicado no cambia: la corrección es una versión nueva; publicar retira la anterior de la finalidad.
 * - Revocar no borra el consentimiento: lo marca revocado con fecha y motivo, y avisa por el outbox para que el
 *   tratamiento asociado se detenga (la marcación con selfie y la base de talento consultan el estado vigente).
 */
final class Consents
{
    public const LEGAL_BASES = ['consent', 'contract', 'legal_obligation', 'legitimate_interest', 'vital_interest'];

    public const STAFF_CHANNELS = ['paper', 'portal', 'kiosk', 'whatsapp'];

    public function __construct(
        private readonly Access $access,
        private readonly AuditLogger $audit,
        private readonly OutboxWriter $outbox,
        private readonly ConsentTextStateMachine $texts,
    ) {}

    // ---------- Finalidades ----------

    /** @return list<array<string, mixed>> */
    public function purposes(): array
    {
        return array_values(DB::table('processing_purposes')->whereNull('deleted_at')->orderBy('name')->get()
            ->map(fn (\stdClass $p): array => $this->presentPurpose($p))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createPurpose(array $input): array
    {
        $code = S::text($input, 'code', true, 60);
        if (! preg_match('/^[a-z0-9_]+$/', (string) $code)) {
            throw Access::invalid('code', (string) trans('privacy.errors.code_format'));
        }
        if (DB::table('processing_purposes')->whereNull('deleted_at')->where('code', $code)->exists()) {
            throw Access::invalid('code', (string) trans('privacy.errors.code_taken'));
        }
        $values = $this->purposeValues($input, true) + ['code' => $code];
        $id = DB::transaction(function () use ($values): string {
            $id = (string) DB::table('processing_purposes')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $values);
            $this->audit->record('privacy.purpose_created', 'ProcessingPurpose', $id, null, $values);

            return $id;
        });

        return $this->presentPurpose($this->purpose($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updatePurpose(string $id, array $input): array
    {
        $p = $this->purpose($id);
        $merged = array_merge(['name' => $p->name, 'legal_basis' => $p->legal_basis, 'description' => $p->description,
            'data_categories' => S::fromPg($p->data_categories), 'requires_consent' => (bool) $p->requires_consent, 'data_bank_id' => $p->data_bank_id], $input);
        $values = $this->purposeValues($merged, false);
        DB::transaction(function () use ($id, $p, $values): void {
            DB::table('processing_purposes')->where('id', $id)->update($values);
            $this->audit->record('privacy.purpose_updated', 'ProcessingPurpose', $id, (array) $p, $values);
        });

        return $this->presentPurpose($this->purpose($id));
    }

    // ---------- Textos de consentimiento ----------

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function texts(array $filters): array
    {
        $q = DB::table('consent_texts AS t')->join('processing_purposes AS p', 'p.id', '=', 't.processing_purpose_id')->whereNull('t.deleted_at')
            ->select('t.*', 'p.code AS purpose_code', 'p.name AS purpose_name');
        if (($filters['processing_purpose_id'] ?? '') !== '') {
            $q->where('t.processing_purpose_id', $filters['processing_purpose_id']);
        }
        if (($filters['status'] ?? '') !== '') {
            $q->where('t.status', $filters['status']);
        }

        return array_values($q->orderBy('p.name')->orderByDesc('t.created_at')->get()->map(fn (\stdClass $t): array => $this->presentText($t))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createText(string $userId, array $input): array
    {
        $purpose = S::uuid($input, 'processing_purpose_id', true);
        if (! DB::table('processing_purposes')->where('id', $purpose)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('processing_purpose_id', (string) trans('privacy.errors.purpose'));
        }
        $version = (string) S::text($input, 'version', true, 30);
        $body = (string) S::text($input, 'body', true, 20000);
        if (DB::table('consent_texts')->whereNull('deleted_at')->where('processing_purpose_id', $purpose)->where('version', $version)->exists()) {
            throw Access::invalid('version', (string) trans('privacy.errors.version_taken'));
        }
        $id = DB::transaction(function () use ($purpose, $version, $body): string {
            $id = (string) DB::table('consent_texts')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'processing_purpose_id' => $purpose,
                'version' => $version, 'body' => $body, 'text_hash' => hash('sha256', $body), 'status' => 'draft']);
            $this->audit->record('privacy.consent_text_created', 'ConsentText', $id, null, ['processing_purpose_id' => $purpose, 'version' => $version]);

            return $id;
        });

        return $this->presentText($this->text($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateText(string $id, array $input): array
    {
        $t = $this->text($id);
        $this->texts->getNextState((string) $t->status, ConsentTextStateMachine::UPDATE);
        $values = [];
        if (array_key_exists('body', $input)) {
            $values['body'] = (string) S::text($input, 'body', true, 20000);
            $values['text_hash'] = hash('sha256', $values['body']);
        }
        if (array_key_exists('version', $input)) {
            $values['version'] = (string) S::text($input, 'version', true, 30);
            if (DB::table('consent_texts')->whereNull('deleted_at')->where('processing_purpose_id', $t->processing_purpose_id)
                ->where('version', $values['version'])->where('id', '<>', $id)->exists()) {
                throw Access::invalid('version', (string) trans('privacy.errors.version_taken'));
            }
        }
        if ($values !== []) {
            DB::transaction(function () use ($id, $t, $values): void {
                DB::table('consent_texts')->where('id', $id)->update($values);
                $this->audit->record('privacy.consent_text_updated', 'ConsentText', $id, ['version' => $t->version, 'text_hash' => $t->text_hash], $values);
            });
        }

        return $this->presentText($this->text($id));
    }

    /** @return array<string, mixed> */
    public function publishText(string $userId, string $id): array
    {
        $t = $this->text($id);
        $this->texts->getNextState((string) $t->status, ConsentTextStateMachine::PUBLISH);
        DB::transaction(function () use ($userId, $id, $t): void {
            DB::table('consent_texts')->where('processing_purpose_id', $t->processing_purpose_id)->where('status', 'published')
                ->update(['status' => 'retired']);
            DB::table('consent_texts')->where('id', $id)->update(['status' => 'published', 'published_at' => now(), 'published_by_user_id' => $userId]);
            $this->audit->record('privacy.consent_text_published', 'ConsentText', $id, ['status' => 'draft'], ['status' => 'published', 'version' => $t->version]);
        });

        return $this->presentText($this->text($id));
    }

    // ---------- Consentimientos (gestión) ----------

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = $this->base();
        $people = $this->access->personIds($userId, 'privacy.consents.view');
        if ($people !== null) {
            // Alcance limitado: solo personas del alcance, nunca candidatos.
            $q->whereIn('c.person_id', $people === [] ? ['00000000-0000-0000-0000-000000000000'] : $people);
        }
        foreach (['person_id', 'candidate_id', 'processing_purpose_id', 'status'] as $f) {
            if (($filters[$f] ?? '') !== '') {
                $q->where('c.'.$f, $filters[$f]);
            }
        }

        return array_values($q->orderByDesc('c.granted_at')->limit(500)->get()->map(fn (\stdClass $c): array => $this->present($c))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        $c = $this->base()->where('c.id', $id)->first();
        if ($c === null || ($c->person_id === null ? ! $this->access->orgWide($userId, 'privacy.consents.view')
            : ! $this->access->reachesPerson($userId, 'privacy.consents.view', (string) $c->person_id))) {
            throw Access::notFound();
        }

        return $this->present($c);
    }

    /**
     * Consentimiento dado en papel u otro canal fuera del portal, sobre el texto publicado vigente.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function record(string $userId, array $input): array
    {
        $person = S::uuid($input, 'person_id');
        $candidate = S::uuid($input, 'candidate_id');
        if (($person === null) === ($candidate === null)) {
            throw Access::invalid('person_id', (string) trans('privacy.errors.subject'));
        }
        if ($person !== null && ! DB::table('people')->where('id', $person)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('person_id', (string) trans('privacy.errors.person'));
        }
        if ($candidate !== null && ! DB::table('candidates')->where('id', $candidate)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('candidate_id', (string) trans('privacy.errors.candidate'));
        }
        $purpose = $this->purposeFromInput($input);
        $channel = S::choice($input, 'channel', self::STAFF_CHANNELS) ?? 'paper';
        $document = S::uuid($input, 'document_id');
        $id = $this->grant($purpose, $person, $candidate, $channel, ['recorded_by_user_id' => $userId, 'note' => S::text($input, 'note', false, 500)], $document);

        return $this->show($userId, $id);
    }

    /** @return array<string, mixed> */
    public function revoke(string $userId, string $id, ?string $reason): array
    {
        $this->show($userId, $id);
        $this->doRevoke($id, $userId, $reason);

        return $this->show($userId, $id);
    }

    // ---------- Portal: mis consentimientos ----------

    /** @return array{purposes: list<array<string, mixed>>, consents: list<array<string, mixed>>} */
    public function mine(string $userId): array
    {
        $person = $this->personOf($userId);
        $consents = $this->base()->where('c.person_id', $person)->orderByDesc('c.granted_at')->get()->map(fn (\stdClass $c): array => $this->present($c))->all();
        $purposes = DB::table('processing_purposes AS p')->whereNull('p.deleted_at')->where('p.requires_consent', true)
            ->join('consent_texts AS t', fn ($j) => $j->on('t.processing_purpose_id', '=', 'p.id')->where('t.status', 'published')->whereNull('t.deleted_at'))
            ->orderBy('p.name')->get(['p.id', 'p.code', 'p.name', 'p.description', 't.id AS text_id', 't.version', 't.body'])
            ->map(function (\stdClass $p) use ($consents): array {
                $current = collect($consents)->first(fn (array $c): bool => $c['processing_purpose_id'] === (string) $p->id && $c['status'] === 'granted');

                return ['id' => (string) $p->id, 'code' => $p->code, 'name' => $p->name, 'description' => $p->description,
                    'consent_text_id' => (string) $p->text_id, 'version' => $p->version, 'body' => $p->body,
                    'granted' => $current !== null, 'consent_id' => $current['id'] ?? null,
                    'accepted_version' => $current['version'] ?? null];
            })->all();

        return ['purposes' => array_values($purposes), 'consents' => array_values($consents)];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function grantMine(string $userId, array $input): array
    {
        $person = $this->personOf($userId);
        $purpose = $this->purposeFromInput($input);
        $id = $this->grant($purpose, $person, null, 'portal', ['ip_hash' => request()->ip() === null ? null : hash('sha256', (string) request()->ip())], null);

        return $this->present($this->base()->where('c.id', $id)->firstOrFail());
    }

    /** @return array<string, mixed> */
    public function revokeMine(string $userId, string $id, ?string $reason): array
    {
        // Un consentimiento que no se ve (de otra organización o de otra persona) no existe: 404 antes que cualquier otra regla.
        if (! DB::table('consents')->where('id', $id)->exists()) {
            throw Access::notFound();
        }
        $person = $this->personOf($userId);
        if (! DB::table('consents')->where('id', $id)->where('person_id', $person)->exists()) {
            throw Access::notFound();
        }
        $this->doRevoke($id, $userId, $reason);

        return $this->present($this->base()->where('c.id', $id)->firstOrFail());
    }

    // ---------- Internos ----------

    /** @param  array<string, mixed>  $evidence */
    private function grant(\stdClass $purpose, ?string $person, ?string $candidate, string $channel, array $evidence, ?string $documentId): string
    {
        $text = DB::table('consent_texts')->where('processing_purpose_id', $purpose->id)->where('status', 'published')->whereNull('deleted_at')->first();
        if ($text === null) {
            throw Access::invalid('processing_purpose_id', (string) trans('privacy.errors.no_published_text'));
        }
        $existing = DB::table('consents')->where('processing_purpose_id', $purpose->id)->where('status', 'granted')
            ->where($person !== null ? 'person_id' : 'candidate_id', $person ?? $candidate)->exists();
        if ($existing) {
            throw Access::conflict('already_granted', (string) trans('privacy.errors.already_granted'));
        }

        return DB::transaction(function () use ($purpose, $person, $candidate, $channel, $evidence, $documentId, $text): string {
            $id = (string) DB::table('consents')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'person_id' => $person, 'candidate_id' => $candidate,
                'processing_purpose_id' => $purpose->id, 'consent_text_id' => $text->id, 'version' => $text->version, 'text_hash' => $text->text_hash,
                'status' => 'granted', 'granted_at' => now(), 'channel' => $channel, 'document_id' => $documentId,
                'evidence' => json_encode(array_filter($evidence, fn ($v) => $v !== null), JSON_THROW_ON_ERROR)]);
            $this->audit->record('privacy.consent_granted', 'Consent', $id, null, ['purpose' => $purpose->code, 'version' => $text->version, 'channel' => $channel]);
            $this->outbox->record(DomainEventTypes::PRIVACY_CONSENT_GRANTED, 'consent', $id, ['consent_id' => $id, 'purpose_code' => (string) $purpose->code,
                'person_id' => $person, 'candidate_id' => $candidate]);

            return $id;
        });
    }

    private function doRevoke(string $id, string $userId, ?string $reason): void
    {
        DB::transaction(function () use ($id, $userId, $reason): void {
            $c = DB::table('consents AS c')->join('processing_purposes AS p', 'p.id', '=', 'c.processing_purpose_id')->where('c.id', $id)
                ->lockForUpdate()->first(['c.*', 'p.code AS purpose_code']);
            if ($c === null) {
                throw Access::notFound();
            }
            if ($c->status !== 'granted') {
                throw new InvalidTransitionException((string) $c->status, [], (string) trans('privacy.errors.consent_not_granted'));
            }
            $reason = $reason === null ? null : mb_substr(trim($reason), 0, 500);
            DB::table('consents')->where('id', $id)->update(['status' => 'revoked', 'revoked_at' => now(), 'revoke_reason' => $reason, 'revoked_by_user_id' => $userId]);
            $this->audit->record('privacy.consent_revoked', 'Consent', $id, ['status' => 'granted'], ['status' => 'revoked', 'reason' => $reason], $reason);
            $this->outbox->record(DomainEventTypes::PRIVACY_CONSENT_REVOKED, 'consent', $id, ['consent_id' => $id, 'purpose_code' => (string) $c->purpose_code,
                'person_id' => $c->person_id, 'candidate_id' => $c->candidate_id]);
        });
    }

    /** @param  array<string, mixed>  $input */
    private function purposeFromInput(array $input): \stdClass
    {
        $id = S::uuid($input, 'processing_purpose_id');
        $code = $id === null ? S::text($input, 'purpose_code', true, 60) : null;
        $q = DB::table('processing_purposes')->whereNull('deleted_at');
        $p = $id !== null ? $q->where('id', $id)->first() : $q->where('code', $code)->first();
        if ($p === null) {
            throw Access::invalid('processing_purpose_id', (string) trans('privacy.errors.purpose'));
        }

        return $p;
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
        return DB::table('consents AS c')->join('processing_purposes AS p', 'p.id', '=', 'c.processing_purpose_id')
            ->leftJoin('people AS pe', 'pe.id', '=', 'c.person_id')->leftJoin('candidates AS ca', 'ca.id', '=', 'c.candidate_id')
            ->select('c.*', 'p.code AS purpose_code', 'p.name AS purpose_name', 'pe.first_names', 'pe.paternal_surname', 'pe.maternal_surname',
                'ca.first_names AS cand_first', 'ca.surnames AS cand_surnames');
    }

    private function purpose(string $id): \stdClass
    {
        $p = DB::table('processing_purposes')->where('id', $id)->whereNull('deleted_at')->first();
        if ($p === null) {
            throw Access::notFound();
        }

        return $p;
    }

    private function text(string $id): \stdClass
    {
        $t = DB::table('consent_texts AS t')->join('processing_purposes AS p', 'p.id', '=', 't.processing_purpose_id')->where('t.id', $id)
            ->whereNull('t.deleted_at')->first(['t.*', 'p.code AS purpose_code', 'p.name AS purpose_name']);
        if ($t === null) {
            throw Access::notFound();
        }

        return $t;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function purposeValues(array $input, bool $creating): array
    {
        $bank = S::uuid($input, 'data_bank_id');
        if ($bank !== null && ! DB::table('data_banks')->where('id', $bank)->whereNull('deleted_at')->exists()) {
            throw Access::invalid('data_bank_id', (string) trans('privacy.errors.data_bank'));
        }

        return [
            'name' => (string) S::text($input, 'name', true, 200),
            'legal_basis' => (string) S::choice($input, 'legal_basis', self::LEGAL_BASES, true),
            'description' => S::text($input, 'description', false, 2000),
            'data_categories' => S::pgArray(S::list($input, 'data_categories')),
            'requires_consent' => S::bool($input, 'requires_consent', ($input['legal_basis'] ?? null) === 'consent'),
            'data_bank_id' => $bank,
        ];
    }

    /** @return array<string, mixed> */
    private function presentPurpose(\stdClass $p): array
    {
        $text = DB::table('consent_texts')->where('processing_purpose_id', $p->id)->where('status', 'published')->whereNull('deleted_at')->first(['id', 'version']);

        return ['id' => (string) $p->id, 'code' => $p->code, 'name' => $p->name, 'legal_basis' => $p->legal_basis, 'description' => $p->description,
            'data_categories' => S::fromPg($p->data_categories), 'requires_consent' => (bool) $p->requires_consent,
            'data_bank_id' => $p->data_bank_id === null ? null : (string) $p->data_bank_id,
            'published_text_id' => $text === null ? null : (string) $text->id, 'published_version' => $text?->version,
            'granted_count' => DB::table('consents')->where('processing_purpose_id', $p->id)->where('status', 'granted')->count(),
            'created_at' => S::iso($p->created_at), 'updated_at' => S::iso($p->updated_at)];
    }

    /** @return array<string, mixed> */
    private function presentText(\stdClass $t): array
    {
        return ['id' => (string) $t->id, 'processing_purpose_id' => (string) $t->processing_purpose_id, 'purpose_code' => $t->purpose_code,
            'purpose_name' => $t->purpose_name, 'version' => $t->version, 'body' => $t->body, 'text_hash' => $t->text_hash, 'status' => $t->status,
            'published_at' => S::iso($t->published_at), 'allowed_actions' => array_values(array_diff($this->texts->allowedActions((string) $t->status), ['retire'])),
            'created_at' => S::iso($t->created_at), 'updated_at' => S::iso($t->updated_at)];
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $c): array
    {
        $name = $c->person_id !== null ? S::personName($c) : ($c->candidate_id !== null ? trim($c->cand_first.' '.$c->cand_surnames) : null);

        return ['id' => (string) $c->id, 'person_id' => $c->person_id === null ? null : (string) $c->person_id,
            'candidate_id' => $c->candidate_id === null ? null : (string) $c->candidate_id, 'subject_name' => $name,
            'processing_purpose_id' => (string) $c->processing_purpose_id, 'purpose_code' => $c->purpose_code, 'purpose_name' => $c->purpose_name,
            'consent_text_id' => $c->consent_text_id === null ? null : (string) $c->consent_text_id, 'version' => $c->version, 'text_hash' => $c->text_hash,
            'status' => $c->status, 'granted_at' => S::iso($c->granted_at), 'revoked_at' => S::iso($c->revoked_at), 'revoke_reason' => $c->revoke_reason,
            'channel' => $c->channel, 'allowed_actions' => $c->status === 'granted' ? ['revoke'] : [],
            'created_at' => S::iso($c->created_at), 'updated_at' => S::iso($c->updated_at)];
    }
}
