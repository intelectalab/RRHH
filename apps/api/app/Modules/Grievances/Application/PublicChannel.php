<?php

namespace App\Modules\Grievances\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * DEN-1 · DEN-2 · DEN-3 · Canal público de denuncias, sin sesión.
 *
 * Anonimato sin rastro técnico (regla 14 · RN-DEN-01): nada de lo que se escribe aquí guarda usuario, relación
 * laboral, IP, dispositivo ni hora. No se llama a la auditoría ni a la actividad de usuario (ambas guardan la IP); los
 * identificadores son aleatorios (UUID v4, el v7 llevaría la hora); las fechas del caso, de los mensajes y de la
 * bitácora son date; los adjuntos se limpian de metadatos y se guardan con un nombre genérico. El código de
 * seguimiento se muestra una sola vez y solo se guarda su huella; la clave que elige el denunciante, con password_hash
 * (RN-DEN-02).
 */
final class PublicChannel
{
    public const CATEGORIES = ['sexual_harassment', 'workplace_harassment', 'discrimination', 'fraud', 'corruption', 'safety', 'ethics', 'retaliation', 'other'];

    private const MAX_FILES = 5;

    public function __construct(private readonly FileService $files) {}

    /**
     * @return array<string, mixed>
     */
    public function form(string $slug): array
    {
        $channel = $this->channel($slug);

        return ['name' => (string) $channel->name, 'intro_text' => $channel->intro_text, 'allow_anonymous' => (bool) $channel->allow_anonymous,
            'categories' => $this->categories($channel), 'password_min_length' => 8];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<UploadedFile>  $uploads
     * @return array{tracking_code: string, received_on: string, status: string}
     */
    public function submit(string $slug, array $input, array $uploads): array
    {
        $channel = $this->channel($slug);

        return $this->register($channel, $input, $uploads, false);
    }

    /**
     * RN-DEN-12 · La denuncia que llega por otro canal la registra el receptor a nombre del denunciante, con su
     * consentimiento; queda marcada «recibida por tercero».
     *
     * @param  array<string, mixed>  $input
     * @param  list<UploadedFile>  $uploads
     * @return array{tracking_code: string, received_on: string, status: string}
     */
    public function registerByThirdParty(string $channelId, array $input, array $uploads): array
    {
        $channel = DB::table('complaint_channels')->where('id', $channelId)->whereNull('deleted_at')->first();
        if ($channel === null) {
            throw Errors::notFound();
        }
        if (($input['consent'] ?? null) !== true && ($input['consent'] ?? null) !== 'true' && ($input['consent'] ?? null) !== '1') {
            throw Errors::invalid('consent', 'grievances.errors.consent_required', 'required');
        }

        return $this->register($channel, $input, $uploads, true);
    }

    /**
     * DEN-3 · Estado, mensajes y resultado con código y clave. Un código inexistente y una clave errada responden lo
     * mismo (422), para que no se pueda saber si un código existe.
     *
     * @return array<string, mixed>
     */
    public function track(string $slug, mixed $code, mixed $password): array
    {
        $channel = $this->channel($slug);
        $c = $this->authenticate($channel, $code, $password);
        $messages = DB::table('complaint_messages')->where('complaint_id', $c->id)->orderBy('seq')->get();
        DB::table('complaint_messages')->where('complaint_id', $c->id)->where('author_kind', '!=', 'reporter')->where('read_by_counterpart', false)->update(['read_by_counterpart' => true]);
        $finished = in_array($c->status, ['resolved', 'closed', 'dismissed'], true);

        return [
            'status' => (string) $c->status, 'category' => (string) $c->category, 'received_on' => (string) $c->received_on,
            'admitted_on' => $c->admitted_on, 'resolved_on' => $c->resolved_on, 'closed_on' => $c->closed_on,
            // RN-DEN-10 · El denunciante ve el resultado y su fundamento con su código.
            'outcome' => $finished ? $c->outcome : null,
            'resolution' => $finished && $c->resolution_enc !== null ? FieldCipher::decrypt((string) $c->resolution_enc) : null,
            'dismissal_reason' => $c->status === 'dismissed' && $c->dismissal_reason_enc !== null ? FieldCipher::decrypt((string) $c->dismissal_reason_enc) : null,
            'messages' => $messages->map(fn ($m): array => ['author' => $m->author_kind === 'reporter' ? 'reporter' : 'investigator',
                'body' => FieldCipher::decrypt((string) $m->body_enc), 'sent_on' => (string) $m->sent_on])->values()->all(),
            'can_reply' => ! in_array($c->status, ['closed', 'dismissed'], true),
        ];
    }

    /**
     * DEN-3 · Respuesta o evidencia nueva del denunciante.
     *
     * @param  list<UploadedFile>  $uploads
     * @return array<string, mixed>
     */
    public function reply(string $slug, mixed $code, mixed $password, mixed $body, array $uploads): array
    {
        $channel = $this->channel($slug);
        $c = $this->authenticate($channel, $code, $password);
        if (in_array($c->status, ['closed', 'dismissed'], true)) {
            throw Errors::invalid('code', 'grievances.errors.case_finished', 'closed');
        }
        $text = Errors::text($body, 5000);
        if ($text === null && $uploads === []) {
            throw Errors::invalid('body', 'grievances.errors.message_required', 'required');
        }
        $this->assertUploads($uploads);
        $today = Today::for($c->legal_entity_id === null ? null : (string) $c->legal_entity_id);

        DB::transaction(function () use ($c, $text, $uploads, $today): void {
            $messageId = (string) Str::uuid();
            DB::table('complaint_messages')->insert(['id' => $messageId, 'tenant_id' => $c->tenant_id, 'complaint_id' => $c->id, 'seq' => CaseSequence::next('complaint_messages', (string) $c->id), 'author_kind' => 'reporter',
                'body_enc' => FieldCipher::encrypt($text ?? ''), 'sent_on' => $today]);
            $this->storeAttachments((string) $c->tenant_id, (string) $c->id, $messageId, $uploads);
        });

        return ['sent_on' => $today];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<UploadedFile>  $uploads
     * @return array{tracking_code: string, received_on: string, status: string}
     */
    private function register(stdClass $channel, array $input, array $uploads, bool $byThirdParty): array
    {
        $category = $input['category'] ?? null;
        if (! is_string($category) || ! in_array($category, $this->categories($channel), true)) {
            throw Errors::invalid('category', 'grievances.errors.category', 'in');
        }
        $description = Errors::text($input['description'] ?? null, 20000);
        if ($description === null) {
            throw Errors::invalid('description', 'grievances.errors.description_required', 'required');
        }
        $password = $input['password'] ?? null;
        if (! is_string($password) || mb_strlen($password) < 8 || mb_strlen($password) > 200) {
            throw Errors::invalid('password', 'grievances.errors.password', 'min');
        }
        $anonymous = filter_var($input['anonymous'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $reporterName = Errors::text($input['reporter_name'] ?? null, 200);
        if ($anonymous && ! (bool) $channel->allow_anonymous) {
            throw Errors::invalid('anonymous', 'grievances.errors.anonymous_not_allowed', 'not_allowed');
        }
        if (! $anonymous && $reporterName === null) {
            throw Errors::invalid('reporter_name', 'grievances.errors.reporter_name_required', 'required');
        }
        $this->assertUploads($uploads);

        $legalEntity = $channel->legal_entity_id === null ? null : (string) $channel->legal_entity_id;
        $today = Today::for($legalEntity);
        $code = TrackingCodes::generate();
        $tenant = (string) $channel->tenant_id;
        $id = (string) Str::uuid();

        DB::transaction(function () use ($id, $tenant, $channel, $legalEntity, $code, $password, $anonymous, $category, $description, $input, $today, $reporterName, $uploads, $byThirdParty): void {
            DB::table('complaints')->insert([
                'id' => $id, 'tenant_id' => $tenant, 'complaint_channel_id' => $channel->id, 'legal_entity_id' => $legalEntity,
                'tracking_code_hash' => TrackingCodes::hash($code), 'access_secret_hash' => password_hash($password, PASSWORD_DEFAULT),
                'is_anonymous' => $anonymous, 'category' => $category, 'description_enc' => FieldCipher::encrypt($description),
                'involved_people_enc' => ($v = Errors::text($input['involved_people'] ?? null, 5000)) === null ? null : FieldCipher::encrypt($v),
                'incident_period_text' => Errors::text($input['incident_period'] ?? null, 200),
                'location_text_enc' => ($l = Errors::text($input['location'] ?? null, 500)) === null ? null : FieldCipher::encrypt($l),
                'status' => 'received', 'received_on' => $today, 'received_by_third_party' => $byThirdParty,
                'procedure_stage' => $category === 'sexual_harassment' ? 'received' : null,
                'ledger_chain_key' => $category === 'sexual_harassment' ? CaseLedger::chain($id) : null,
            ]);
            if (! $anonymous) {
                DB::table('complaint_identities')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'complaint_id' => $id,
                    'reporter_name_enc' => FieldCipher::encrypt((string) $reporterName),
                    'reporter_contact_enc' => ($ct = Errors::text($input['reporter_contact'] ?? null, 300)) === null ? null : FieldCipher::encrypt($ct),
                    'consent_to_disclose' => filter_var($input['consent_to_disclose'] ?? false, FILTER_VALIDATE_BOOLEAN)]);
            }
            DB::table('complaint_events')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'complaint_id' => $id, 'seq' => 1, 'event' => 'received', 'occurred_on' => $today]);
            $this->storeAttachments($tenant, $id, null, $uploads);
            if ($category === 'sexual_harassment') {
                app(CaseLedger::class)->append($id, 'received', $today, ['channel' => $byThirdParty ? 'third_party' : 'public_channel', 'anonymous' => $anonymous], $byThirdParty ? 'committee' : 'anonymous_reporter');
            }
            // RN-DEN-05 · El administrador ve que hubo actividad en el canal: sin contenido, sin identidad, sin IP y sin hora.
            DB::table('audit_events')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'actor_kind' => 'system', 'action' => 'grievance_channel.activity',
                'entity_type' => 'grievance_channel', 'entity_id' => $channel->id, 'occurred_at' => $today.' 00:00:00+00', 'created_at' => $today.' 00:00:00+00']);
        });

        return ['tracking_code' => $code, 'received_on' => $today, 'status' => 'received'];
    }

    /**
     * @param  list<UploadedFile>  $uploads
     */
    private function assertUploads(array $uploads): void
    {
        if (count($uploads) > self::MAX_FILES) {
            throw Errors::invalid('files', 'grievances.errors.too_many_files', 'max');
        }
        foreach ($uploads as $u) {
            if (! in_array((string) $u->getMimeType(), MetadataStripper::MIMES, true)) {
                throw Errors::invalid('files', 'grievances.errors.file_type', 'mimes');
            }
        }
    }

    /**
     * RN-DEN-09 · Se guarda solo la copia limpia de metadatos, con un nombre genérico. Si no se puede limpiar, se
     * rechaza (assertUploads ya filtró los formatos).
     *
     * @param  list<UploadedFile>  $uploads
     */
    public function storeAttachments(string $tenant, string $complaintId, ?string $messageId, array $uploads, ?string $userId = null): void
    {
        foreach ($uploads as $i => $u) {
            $mime = (string) $u->getMimeType();
            $clean = MetadataStripper::strip((string) $u->getContent(), $mime);
            if ($clean === null) {
                throw Errors::invalid('files', 'grievances.errors.file_type', 'mimes');
            }
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf', 'text/plain' => 'txt'][$mime];
            $file = $this->files->upload($clean, 'evidencia-'.($i + 1).'.'.$ext, $mime, $tenant, $userId, StoredFile::CLASSIFICATION_RESTRICTED);
            DB::table('complaint_attachments')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'complaint_id' => $complaintId,
                'complaint_message_id' => $messageId, 'stored_file_id' => $file->getKey(), 'metadata_stripped' => true]);
        }
    }

    private function authenticate(stdClass $channel, mixed $code, mixed $password): stdClass
    {
        $fail = fn (): AyniException => Errors::invalid('code', 'grievances.errors.tracking', 'invalid');
        if (! is_string($code) || ! is_string($password) || $code === '' || $password === '') {
            throw $fail();
        }
        $c = DB::table('complaints')->where('complaint_channel_id', $channel->id)->where('tracking_code_hash', TrackingCodes::hash($code))->first();
        // Siempre se verifica una huella, exista o no el código: el tiempo de respuesta no delata su existencia.
        $ok = password_verify($password, $c === null ? '$2y$10$abcdefghijklmnopqrstuuJ9gP1g5pJQZ7r8b5n0K0Yb8mI7lQ1d2' : (string) $c->access_secret_hash);
        if ($c === null || ! $ok) {
            throw $fail();
        }

        return $c;
    }

    private function channel(string $slug): stdClass
    {
        $c = DB::table('complaint_channels')->where('public_slug', $slug)->where('is_active', true)->whereNull('deleted_at')->first();
        if ($c === null || TenancyScope::current() === null) {
            throw Errors::notFound();
        }

        return $c;
    }

    /**
     * @return list<string>
     */
    private function categories(stdClass $channel): array
    {
        $own = is_string($channel->categories) ? json_decode($channel->categories, true) : null;
        $list = is_array($own) ? array_values(array_intersect(self::CATEGORIES, $own)) : [];

        return $list === [] ? self::CATEGORIES : $list;
    }
}
