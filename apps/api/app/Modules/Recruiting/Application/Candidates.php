<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Files\Models\StoredFile;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Privacy\LegalHolds;
use App\Shared\Security\BlindIndex;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ATS-6 · ATS-7 · Ficha del candidato y base de talento.
 *
 * - RN-ATS-05: una sola ficha por persona. Se busca primero por documento (índice ciego) y luego por correo; una
 *   postulación nueva se suma a la ficha existente. Crear a mano un candidato que ya existe responde 409 con la ficha.
 * - La ficha reúne datos, CV, experiencia, educación, pretensión (campo sensible), fuente, postulaciones con su etapa,
 *   notas del equipo, documentos, entrevistas, evaluaciones y actividad. Las notas son internas: el portal público
 *   del candidato nunca las devuelve; una nota privada solo la ve su autor.
 * - RN-ATS-11: los ajustes razonables que el candidato pide son opcionales, van cifrados y no los ve el equipo
 *   evaluador (solo quien puede anonimizar candidatos, campo sensible del contrato).
 * - RN-ATS-04: la base de talento solo muestra a quien aceptó quedarse y no venció su plazo de conservación; al vencer
 *   sin postulaciones abiertas los datos se anonimizan (tarea diaria recruiting:anonymize-expired).
 */
final class Candidates
{
    public const SUBJECT = 'candidate';

    public const TAG_NAMESPACE = 'talent';

    public const SOURCES = ['career_site', 'referral', 'job_board', 'social_network', 'agency', 'internal', 'import', 'manual'];

    public function __construct(
        private readonly ParameterResolver $parameters,
        private readonly FileService $files,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly LegalHolds $holds,
    ) {}

    /**
     * Ficha existente por documento o correo (RN-ATS-05).
     */
    public function findExisting(?string $documentNumber, ?string $email, ?string $personId = null): ?\stdClass
    {
        $q = DB::table('candidates')->whereNull('deleted_at')->whereNull('anonymized_at');
        if ($personId !== null) {
            $c = (clone $q)->where('person_id', $personId)->first();
            if ($c !== null) {
                return $c;
            }
        }
        if ($documentNumber !== null && trim($documentNumber) !== '') {
            $c = (clone $q)->where('document_number_hash', BlindIndex::for('national_id', $documentNumber))->first();
            if ($c !== null) {
                return $c;
            }
        }
        if ($email !== null && trim($email) !== '') {
            return (clone $q)->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->orderBy('created_at')->first();
        }

        return null;
    }

    /**
     * Crea o actualiza la ficha con los datos de una postulación. Devuelve [id, creada].
     *
     * @param  array<string, mixed>  $data  datos ya validados
     * @return array{0: string, 1: bool}
     */
    public function upsertFromApplication(array $data, ?string $userId): array
    {
        $existing = $this->findExisting($data['document_number'] ?? null, $data['email'] ?? null, $data['person_id'] ?? null);
        $row = $this->columns($data);
        if ($existing !== null) {
            // Se completa lo que falte y se renuevan contacto, pretensión y consentimiento de la base de talento.
            $update = array_filter($row, fn ($v, $k) => $v !== null && ! in_array($k, ['source', 'first_names', 'surnames'], true), ARRAY_FILTER_USE_BOTH);
            if (($data['talent_pool_opt_in'] ?? false) === true) {
                $update['talent_pool_opt_in'] = true;
            }
            $update['retention_until'] = $this->retentionUntil();
            DB::table('candidates')->where('id', $existing->id)->update($update);

            return [(string) $existing->id, false];
        }
        $id = (string) DB::table('candidates')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'created_by_user_id' => $userId,
            'retention_until' => $this->retentionUntil()] + $row);
        $this->audit->record('candidate.created', 'candidate', $id, null, $this->auditable($row));

        return [$id, true];
    }

    /**
     * ATS-6 · Alta manual (RRHH o reclutador). Si ya existe, 409 candidate_exists con su identificador.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $userId): array
    {
        $data = $this->validated($input, true);
        $existing = $this->findExisting($data['document_number'] ?? null, $data['email'] ?? null);
        if ($existing !== null) {
            throw new AyniException('candidate_exists', 409, (string) trans('recruiting.candidates.exists'), [], ['candidate_id' => (string) $existing->id]);
        }

        return DB::transaction(function () use ($data, $userId): array {
            [$id] = $this->upsertFromApplication($data, $userId);
            $this->syncDetails($id, $data);

            return $this->show($id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input, ?string $userId): array
    {
        $c = $this->find($id);
        $data = $this->validated($input, false);
        if (($data['document_number'] ?? null) !== null || ($data['email'] ?? null) !== null) {
            $other = $this->findExisting($data['document_number'] ?? null, $data['email'] ?? null);
            if ($other !== null && (string) $other->id !== $id) {
                throw new AyniException('candidate_exists', 409, (string) trans('recruiting.candidates.exists'), [], ['candidate_id' => (string) $other->id]);
            }
        }

        return DB::transaction(function () use ($id, $c, $data): array {
            $row = array_filter($this->columns($data), fn ($v, $k) => array_key_exists($this->inputKey($k), $data), ARRAY_FILTER_USE_BOTH);
            if (array_key_exists('talent_pool_opt_in', $data)) {
                $row['talent_pool_opt_in'] = (bool) $data['talent_pool_opt_in'];
            }
            if ($row !== []) {
                DB::table('candidates')->where('id', $id)->update($row);
                $this->audit->record('candidate.updated', 'candidate', $id, $this->auditable(array_intersect_key((array) $c, $row)), $this->auditable($row));
            }
            $this->syncDetails($id, $data);

            return $this->show($id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id), true);
    }

    /**
     * Ficha o fila del listado. Los campos sensibles (pretensión, ajustes razonables) los filtra el controlador.
     *
     * @return array<string, mixed>
     */
    public function present(\stdClass $c, bool $full = false, ?string $viewerUserId = null): array
    {
        $anonymized = $c->anonymized_at !== null;
        $cur = (string) ($c->currency ?? 'PEN');
        $out = ['id' => (string) $c->id, 'first_name' => (string) $c->first_names, 'last_name' => (string) $c->surnames,
            'full_name' => trim($c->first_names.' '.$c->surnames), 'email' => $c->email, 'phone' => $c->phone, 'location' => $c->location_text,
            'source' => (string) $c->source, 'source_detail' => $c->source_detail, 'summary' => $c->summary,
            'skills' => self::pgArray($c->skills), 'years_experience' => $c->years_experience === null ? null : (int) $c->years_experience,
            'tags' => $this->tags((string) $c->id), 'talent_pool_opt_in' => (bool) $c->talent_pool_opt_in,
            'retention_until' => $c->retention_until === null ? null : substr((string) $c->retention_until, 0, 10),
            'anonymized' => $anonymized, 'is_internal' => (bool) $c->is_internal, 'person_id' => $c->person_id, 'employment_id' => $c->employment_id,
            'resume_file_id' => $c->cv_file_id, 'has_document' => $c->document_number_hash !== null,
            'has_accommodation_request' => $c->accommodation_needs_enc !== null,
            'consent_at' => $c->consent_id === null ? null : self::iso(DB::table('consents')->where('id', $c->consent_id)->value('granted_at')),
            'accommodation_needs' => $c->accommodation_needs_enc === null ? null : Crypt::decryptString((string) $c->accommodation_needs_enc),
            'created_at' => self::iso($c->created_at), 'updated_at' => self::iso($c->updated_at)];
        if ($c->salary_expectation !== null) {
            $out['salary_expectation'] = ['amount' => (string) BigDecimal::of((string) $c->salary_expectation)->toScale(2), 'currency' => $cur];
        }
        if (! $full) {
            return $out;
        }
        $apps = DB::table('applications AS a')->join('job_requisitions AS r', 'r.id', '=', 'a.job_requisition_id')
            ->leftJoin('pipeline_stages AS s', 's.id', '=', 'a.pipeline_stage_id')
            ->where('a.candidate_id', $c->id)->whereNull('a.deleted_at')->orderByDesc('a.applied_at')
            ->get(['a.id', 'a.status', 'a.applied_at', 'a.source', 'a.flagged_for_review', 'a.rejection_reason_code', 'r.id AS requisition_id', 'r.code', 'r.title', 's.name AS stage_name', 's.kind AS stage_kind']);
        $appIds = $apps->pluck('id')->all();
        $notes = DB::table('comments AS n')->leftJoin('users AS u', 'u.id', '=', 'n.author_user_id')
            ->where('n.subject_type', self::SUBJECT)->where('n.subject_id', $c->id)->whereNull('n.deleted_at')
            ->where(fn (Builder $w) => $w->where('n.is_private', false)->orWhere('n.author_user_id', $viewerUserId))
            ->orderByDesc('n.created_at')->get(['n.id', 'n.body', 'n.is_private', 'n.created_at', 'n.author_user_id', 'u.display_name']);

        return $out + [
            'experiences' => DB::table('candidate_experiences')->where('candidate_id', $c->id)->orderByDesc('started_on')->get()
                ->map(fn ($e) => ['employer' => $e->employer, 'job_title' => $e->job_title, 'started_on' => self::date($e->started_on),
                    'finished_on' => self::date($e->finished_on), 'description' => $e->description])->values()->all(),
            'education' => DB::table('candidate_education')->where('candidate_id', $c->id)->orderByDesc('finished_on')->get()
                ->map(fn ($e) => ['institution' => $e->institution, 'degree' => $e->degree, 'level' => $e->level, 'finished_on' => self::date($e->finished_on)])->values()->all(),
            'applications' => $apps->map(fn ($a) => ['id' => (string) $a->id, 'requisition_id' => (string) $a->requisition_id, 'requisition_code' => (string) $a->code,
                'requisition_title' => (string) $a->title, 'status' => (string) $a->status, 'stage' => $a->stage_name, 'stage_kind' => $a->stage_kind,
                'source' => $a->source, 'flagged_for_review' => (bool) $a->flagged_for_review, 'rejection_reason_code' => $a->rejection_reason_code,
                'applied_at' => self::iso($a->applied_at)])->values()->all(),
            'notes' => $notes->map(fn ($n) => ['id' => (string) $n->id, 'body' => (string) $n->body, 'is_private' => (bool) $n->is_private,
                'author_user_id' => $n->author_user_id, 'author_name' => $n->display_name, 'created_at' => self::iso($n->created_at)])->values()->all(),
            'documents' => DB::table('attachments AS t')->join('stored_files AS f', 'f.id', '=', 't.stored_file_id')
                ->where('t.subject_type', self::SUBJECT)->where('t.subject_id', $c->id)->get(['f.id', 'f.original_name', 't.label', 't.created_at'])
                ->map(fn ($d) => ['file_id' => (string) $d->id, 'name' => $d->original_name, 'label' => $d->label, 'created_at' => self::iso($d->created_at)])->values()->all(),
            'interviews' => $appIds === [] ? [] : DB::table('interviews')->whereIn('application_id', $appIds)->whereNull('deleted_at')->orderBy('scheduled_start')
                ->get(['id', 'application_id', 'kind', 'scheduled_start', 'status'])
                ->map(fn ($i) => ['id' => (string) $i->id, 'application_id' => (string) $i->application_id, 'kind' => $i->kind,
                    'scheduled_start' => self::iso($i->scheduled_start), 'status' => $i->status])->values()->all(),
            'evaluations' => $appIds === [] ? [] : DB::table('interview_scorecards AS sc')->join('interviews AS i', 'i.id', '=', 'sc.interview_id')
                ->whereIn('i.application_id', $appIds)->whereNotNull('sc.submitted_at')
                ->get(['sc.id', 'i.application_id', 'sc.overall_recommendation', 'sc.overall_score', 'sc.submitted_at'])
                ->map(fn ($s) => ['id' => (string) $s->id, 'application_id' => (string) $s->application_id, 'recommendation' => $s->overall_recommendation,
                    'score' => $s->overall_score === null ? null : (string) $s->overall_score, 'submitted_at' => self::iso($s->submitted_at)])->values()->all(),
            'activity' => $appIds === [] ? [] : DB::table('application_stage_events AS e')->join('applications AS a', 'a.id', '=', 'e.application_id')
                ->join('job_requisitions AS r', 'r.id', '=', 'a.job_requisition_id')
                ->leftJoin('pipeline_stages AS f', 'f.id', '=', 'e.from_stage_id')->leftJoin('pipeline_stages AS t', 't.id', '=', 'e.to_stage_id')
                ->leftJoin('users AS u', 'u.id', '=', 'e.moved_by_user_id')
                ->whereIn('e.application_id', $appIds)->orderByDesc('e.occurred_at')->limit(200)
                ->get(['e.id', 'e.application_id', 'r.code', 'f.name AS from_stage', 't.name AS to_stage', 'e.note', 'e.occurred_at', 'u.display_name'])
                ->map(fn ($e) => ['id' => (string) $e->id, 'application_id' => (string) $e->application_id, 'requisition_code' => (string) $e->code,
                    'from_stage' => $e->from_stage, 'to_stage' => $e->to_stage, 'note' => $e->note, 'by' => $e->display_name,
                    'occurred_at' => self::iso($e->occurred_at)])->values()->all(),
        ];
    }

    /**
     * Nota del equipo de selección (siempre interna; privada = solo su autor).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addNote(string $id, array $input, string $userId): array
    {
        $this->find($id);
        $body = is_string($input['body'] ?? null) ? trim((string) $input['body']) : '';
        if ($body === '' || mb_strlen($body) > 5000) {
            throw ValidationException::withMessages(['body' => [(string) trans('validation.required', ['attribute' => 'body'])]]);
        }
        $noteId = (string) DB::table('comments')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'subject_type' => self::SUBJECT,
            'subject_id' => $id, 'author_user_id' => $userId, 'body' => $body, 'is_private' => (bool) ($input['is_private'] ?? false)]);
        $this->audit->record('candidate.note_added', 'candidate', $id, null, ['note_id' => $noteId, 'is_private' => (bool) ($input['is_private'] ?? false)]);

        return $this->present($this->find($id), true, $userId);
    }

    /**
     * RN-ATS-04 · Anonimiza la ficha: se borran los datos personales y se conserva lo estadístico (fuente, etapas).
     *
     * @return array<string, mixed>
     */
    public function anonymize(string $id, ?string $userId, string $reason): array
    {
        return DB::transaction(function () use ($id, $reason): array {
            $c = DB::table('candidates')->where('id', $id)->lockForUpdate()->first();
            if ($c === null || $c->deleted_at !== null) {
                throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
            }
            if ($c->anonymized_at !== null) {
                throw new AyniException('already_anonymized', 409, (string) trans('recruiting.candidates.already_anonymized'));
            }
            if ($c->employment_id !== null || DB::table('applications')->where('candidate_id', $id)->whereNull('deleted_at')->where('status', 'hired')->exists()) {
                throw new AyniException('candidate_hired', 409, (string) trans('recruiting.candidates.hired_not_anonymizable'));
            }
            $this->wipe($c);
            $this->audit->record('candidate.anonymized', 'candidate', $id, null, ['reason' => $reason], $reason);
            $this->outbox->record(DomainEventTypes::CANDIDATE_ANONYMIZED, 'candidate', $id, ['candidate_id' => $id]);

            return $this->show($id);
        });
    }

    /**
     * RN-ATS-04 · Anonimiza las fichas vencidas sin postulaciones abiertas ni contratación. Devuelve cuántas.
     */
    public function anonymizeExpired(CarbonImmutable $today): int
    {
        $rows = DB::table('candidates AS c')->whereNull('c.deleted_at')->whereNull('c.anonymized_at')->whereNull('c.employment_id')
            ->whereNotNull('c.retention_until')->where('c.retention_until', '<', $today->toDateString())
            ->whereNotExists(fn (Builder $q) => $q->from('applications AS a')->whereColumn('a.candidate_id', 'c.id')->whereNull('a.deleted_at')
                ->whereIn('a.status', ['new', 'active', 'offer', 'hired']))
            ->limit(500)->get(['c.*']);
        $count = 0;
        foreach ($rows as $c) {
            // PRI-6 · Una retención por litigio vigente suspende la anonimización.
            if ($this->holds->isHeld($c->person_id === null ? null : (string) $c->person_id, self::SUBJECT, (string) $c->id)) {
                continue;
            }
            $count++;
            DB::transaction(function () use ($c): void {
                $this->wipe($c);
                $this->audit->record('candidate.anonymized', 'candidate', (string) $c->id, null, ['reason' => 'retention_expired'], 'retention_expired');
                $this->outbox->record(DomainEventTypes::CANDIDATE_ANONYMIZED, 'candidate', (string) $c->id, ['candidate_id' => (string) $c->id]);
            });
        }

        return $count;
    }

    /**
     * PRI-6 · Anonimización pedida por una política de retención aprobada (el módulo de privacidad ya excluyó las
     * retenciones por litigio). Devuelve false si ya no procede: anonimizada, contratada o con postulación abierta.
     */
    public function anonymizeForRetention(string $id, string $reason): bool
    {
        $c = DB::table('candidates')->where('id', $id)->lockForUpdate()->first();
        if ($c === null || $c->deleted_at !== null || $c->anonymized_at !== null || $c->employment_id !== null
            || DB::table('applications')->where('candidate_id', $id)->whereNull('deleted_at')->whereIn('status', ['new', 'active', 'offer', 'hired'])->exists()) {
            return false;
        }
        $this->wipe($c);
        $this->audit->record('candidate.anonymized', 'candidate', $id, null, ['reason' => $reason], $reason);
        $this->outbox->record(DomainEventTypes::CANDIDATE_ANONYMIZED, 'candidate', $id, ['candidate_id' => $id]);

        return true;
    }

    /**
     * PRI-1 · Revocar el consentimiento de selección saca al candidato de la base de talento y adelanta su plazo de
     * conservación a hoy: el barrido diario lo anonimiza si no tiene postulaciones abiertas.
     */
    public function consentRevoked(string $id): void
    {
        $c = DB::table('candidates')->where('id', $id)->whereNull('anonymized_at')->first();
        if ($c === null) {
            return;
        }
        $today = CarbonImmutable::now()->toDateString();
        DB::table('candidates')->where('id', $id)->update(['talent_pool_opt_in' => false,
            'retention_until' => $c->retention_until !== null && (string) $c->retention_until < $today ? $c->retention_until : $today]);
        DB::table('talent_pool_members')->where('candidate_id', $id)->delete();
        $this->audit->record('candidate.consent_revoked', 'candidate', $id, ['talent_pool_opt_in' => (bool) $c->talent_pool_opt_in], ['talent_pool_opt_in' => false]);
    }

    private function wipe(\stdClass $c): void
    {
        DB::table('candidates')->where('id', $c->id)->update(['first_names' => (string) trans('recruiting.candidates.anonymous'), 'surnames' => '—',
            'email' => null, 'phone' => null, 'document_number_enc' => null, 'document_number_hash' => null, 'location_text' => null,
            'salary_expectation' => null, 'cv_file_id' => null, 'parsed_profile' => null, 'summary' => null, 'cv_text' => null, 'skills' => null,
            'accommodation_needs_enc' => null, 'talent_pool_opt_in' => false, 'source_detail' => null, 'anonymized_at' => now()]);
        DB::table('candidate_experiences')->where('candidate_id', $c->id)->delete();
        DB::table('candidate_education')->where('candidate_id', $c->id)->delete();
        DB::table('comments')->where('subject_type', self::SUBJECT)->where('subject_id', $c->id)->update(['deleted_at' => now()]);
        DB::table('taggings')->where('subject_type', self::SUBJECT)->where('subject_id', $c->id)->delete();
        DB::table('talent_pool_members')->where('candidate_id', $c->id)->delete();
        DB::table('applications')->where('candidate_id', $c->id)->update(['answers' => null, 'review_flags' => null, 'tracking_token_hash' => null]);
        if ($c->cv_file_id !== null) {
            $this->files->delete((string) $c->cv_file_id);
        }
    }

    // ---------- ATS-7 · Base de talento ----------

    /**
     * Búsqueda en la base de talento: texto completo sobre el CV, el resumen y las habilidades, y filtros
     * estructurados. Solo quienes aceptaron quedarse y siguen dentro de su plazo de conservación (RN-ATS-04).
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function searchTalent(array $filters): array
    {
        $q = DB::table('candidates AS c')->whereNull('c.deleted_at')->whereNull('c.anonymized_at')->where('c.talent_pool_opt_in', true)
            ->where(fn (Builder $w) => $w->whereNull('c.retention_until')->orWhere('c.retention_until', '>=', CarbonImmutable::now()->toDateString()));
        $text = is_string($filters['q'] ?? null) ? trim((string) $filters['q']) : '';
        if ($text !== '') {
            $q->whereRaw("to_tsvector('spanish', concat_ws(' ', c.first_names, c.surnames, c.summary, c.cv_text, array_to_string(c.skills, ' '), c.location_text)) @@ plainto_tsquery('spanish', ?)", [$text]);
        }
        foreach (self::listFilter($filters['skills'] ?? null) as $skill) {
            $q->whereRaw('EXISTS (SELECT 1 FROM unnest(c.skills) s WHERE lower(s) = ?)', [mb_strtolower($skill)]);
        }
        foreach (self::listFilter($filters['tags'] ?? null) as $tag) {
            $q->whereExists(fn (Builder $e) => $e->from('taggings AS g')->join('tags AS t', 't.id', '=', 'g.tag_id')->where('g.subject_type', self::SUBJECT)
                ->whereColumn('g.subject_id', 'c.id')->where('t.namespace', self::TAG_NAMESPACE)->whereRaw('lower(t.name) = ?', [mb_strtolower($tag)]));
        }
        if (is_string($filters['location'] ?? null) && $filters['location'] !== '') {
            $q->where('c.location_text', 'ilike', '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $filters['location']).'%');
        }
        if (is_string($filters['source'] ?? null) && in_array($filters['source'], self::SOURCES, true)) {
            $q->where('c.source', $filters['source']);
        }
        if (isset($filters['min_years']) && is_numeric($filters['min_years'])) {
            $q->where('c.years_experience', '>=', (int) $filters['min_years']);
        }
        if (is_string($filters['talent_pool_id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', (string) $filters['talent_pool_id']) === 1) {
            $q->whereExists(fn (Builder $e) => $e->from('talent_pool_members AS m')->whereColumn('m.candidate_id', 'c.id')->where('m.talent_pool_id', $filters['talent_pool_id']));
        }

        return array_values($q->orderByDesc('c.updated_at')->limit(200)->get(['c.*'])->map(fn ($c) => $this->present($c))->all());
    }

    /**
     * ¿El candidato puede reutilizarse en otra vacante? (base de talento y dentro del plazo).
     */
    public function assertReusable(\stdClass $c): void
    {
        if ($c->anonymized_at !== null || ($c->retention_until !== null && substr((string) $c->retention_until, 0, 10) < CarbonImmutable::now()->toDateString())) {
            throw new AyniException('retention_expired', 422, (string) trans('recruiting.candidates.retention_expired'));
        }
    }

    public function find(string $id): \stdClass
    {
        $c = DB::table('candidates')->where('id', $id)->whereNull('deleted_at')->first();
        if ($c === null) {
            throw new AyniException('not_found', 404, (string) trans('errors.not_found'));
        }

        return $c;
    }

    public function retentionUntil(): string
    {
        $months = $this->parameters->value('reclutamiento.retencion_candidatos_meses');
        $months = is_numeric($months) ? (int) $months : 0;

        return CarbonImmutable::now()->addMonthsNoOverflow(max(1, $months))->toDateString();
    }

    /**
     * Guarda el CV (PDF, Word) como archivo restringido. Devuelve el id del archivo.
     *
     * @param  array<string, mixed>|null  $cv
     */
    public function storeCv(?array $cv): ?string
    {
        if ($cv === null) {
            return null;
        }
        $contents = base64_decode((string) ($cv['file_base64'] ?? ''), true);
        $mime = (string) ($cv['mime'] ?? '');
        $allowed = ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
        if ($contents === false || $contents === '' || strlen($contents) > 5 * 1024 * 1024 || ! in_array($mime, $allowed, true)) {
            throw ValidationException::withMessages(['cv' => [(string) trans('recruiting.applications.invalid_cv')]]);
        }
        $name = mb_substr((string) ($cv['file_name'] ?? 'cv'), 0, 150);

        return (string) $this->files->upload($contents, $name, $mime, TenancyScope::requireTenant(), null, StoredFile::CLASSIFICATION_RESTRICTED)->id;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validated(array $input, bool $creating): array
    {
        $map = ['first_name' => 'first_names', 'last_name' => 'surnames', 'location' => 'location_text'];
        foreach ($map as $alias => $k) {
            if (array_key_exists($alias, $input) && ! array_key_exists($k, $input)) {
                $input[$k] = $input[$alias];
            }
        }
        $errors = [];
        $out = [];
        foreach (['first_names' => 120, 'surnames' => 120, 'email' => 160, 'phone' => 40, 'location_text' => 160, 'summary' => 4000,
            'cv_text' => 60000, 'source_detail' => 200, 'document_number' => 20, 'accommodation_needs' => 2000] as $k => $max) {
            if (! array_key_exists($k, $input)) {
                continue;
            }
            $v = $input[$k];
            if ($v !== null && (! is_string($v) || mb_strlen($v) > $max)) {
                $errors[$k] = [(string) trans('validation.string', ['attribute' => $k])];

                continue;
            }
            $out[$k] = $v === null ? null : trim($v);
        }
        if ($creating) {
            foreach (['first_names', 'surnames'] as $k) {
                if (($out[$k] ?? '') === '' || $out[$k] === null) {
                    $errors[$k] = [(string) trans('validation.required', ['attribute' => $k])];
                }
            }
            if (($out['email'] ?? null) === null && ($out['phone'] ?? null) === null) {
                $errors['email'] = [(string) trans('recruiting.candidates.contact_required')];
            }
        }
        if (($out['email'] ?? null) !== null && filter_var($out['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = [(string) trans('validation.email', ['attribute' => 'email'])];
        }
        if (array_key_exists('source', $input)) {
            if (! in_array($input['source'], self::SOURCES, true)) {
                $errors['source'] = [(string) trans('validation.in', ['attribute' => 'source'])];
            } else {
                $out['source'] = $input['source'];
            }
        }
        if (array_key_exists('salary_expectation', $input)) {
            $v = is_array($input['salary_expectation']) ? ($input['salary_expectation']['amount'] ?? null) : $input['salary_expectation'];
            if ($v !== null && (! is_numeric($v) || BigDecimal::of((string) $v)->isNegative())) {
                $errors['salary_expectation'] = [(string) trans('recruiting.requisitions.invalid_amount')];
            } else {
                $out['salary_expectation'] = $v === null ? null : (string) BigDecimal::of((string) $v)->toScale(2);
                if (is_array($input['salary_expectation']) && is_string($input['salary_expectation']['currency'] ?? null)) {
                    $out['currency'] = strtoupper(substr((string) $input['salary_expectation']['currency'], 0, 3));
                }
            }
        }
        if (array_key_exists('years_experience', $input)) {
            $v = $input['years_experience'];
            if ($v !== null && (! is_numeric($v) || (int) $v < 0 || (int) $v > 70)) {
                $errors['years_experience'] = [(string) trans('validation.integer', ['attribute' => 'years_experience'])];
            } else {
                $out['years_experience'] = $v === null ? null : (int) $v;
            }
        }
        if (array_key_exists('skills', $input)) {
            $skills = $input['skills'];
            if (! is_array($skills) || count($skills) > 50 || array_filter($skills, fn ($s) => ! is_string($s) || mb_strlen($s) > 60) !== []) {
                $errors['skills'] = [(string) trans('validation.array', ['attribute' => 'skills'])];
            } else {
                $out['skills'] = array_values(array_unique(array_filter(array_map('trim', $skills), fn ($s) => $s !== '')));
            }
        }
        if (array_key_exists('tags', $input)) {
            $tags = $input['tags'];
            if (! is_array($tags) || count($tags) > 30 || array_filter($tags, fn ($s) => ! is_string($s) || mb_strlen($s) > 40) !== []) {
                $errors['tags'] = [(string) trans('validation.array', ['attribute' => 'tags'])];
            } else {
                $out['tags'] = array_values(array_unique(array_filter(array_map('trim', $tags), fn ($s) => $s !== '')));
            }
        }
        foreach (['experiences', 'education'] as $k) {
            if (! array_key_exists($k, $input)) {
                continue;
            }
            if (! is_array($input[$k]) || ! array_is_list($input[$k]) || count($input[$k]) > 30) {
                $errors[$k] = [(string) trans('validation.array', ['attribute' => $k])];

                continue;
            }
            $out[$k] = $input[$k];
        }
        if (array_key_exists('talent_pool_opt_in', $input)) {
            $out['talent_pool_opt_in'] = (bool) $input['talent_pool_opt_in'];
        }
        foreach (['person_id', 'employment_id'] as $k) {
            if (array_key_exists($k, $input)) {
                $out[$k] = $input[$k];
            }
        }
        if (array_key_exists('is_internal', $input)) {
            $out['is_internal'] = (bool) $input['is_internal'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function columns(array $data): array
    {
        $row = [];
        foreach (['first_names', 'surnames', 'email', 'phone', 'location_text', 'summary', 'cv_text', 'source_detail', 'salary_expectation',
            'currency', 'years_experience', 'person_id', 'employment_id', 'is_internal', 'source', 'cv_file_id', 'consent_id'] as $k) {
            if (array_key_exists($k, $data)) {
                $row[$k] = $data[$k];
            }
        }
        if (array_key_exists('skills', $data)) {
            $row['skills'] = $data['skills'] === null ? null : self::toPgArray($data['skills']);
        }
        if (array_key_exists('document_number', $data)) {
            $doc = $data['document_number'];
            $row['document_number_enc'] = $doc === null || $doc === '' ? null : Crypt::encryptString((string) $doc);
            $row['document_number_hash'] = $doc === null || $doc === '' ? null : BlindIndex::for('national_id', (string) $doc);
        }
        if (array_key_exists('accommodation_needs', $data)) {
            $v = $data['accommodation_needs'];
            $row['accommodation_needs_enc'] = $v === null || $v === '' ? null : Crypt::encryptString((string) $v);
        }
        if (array_key_exists('talent_pool_opt_in', $data)) {
            $row['talent_pool_opt_in'] = (bool) $data['talent_pool_opt_in'];
        }

        return $row;
    }

    private function inputKey(string $column): string
    {
        return match ($column) {
            'document_number_enc', 'document_number_hash' => 'document_number',
            'accommodation_needs_enc' => 'accommodation_needs',
            default => $column,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncDetails(string $id, array $data): void
    {
        if (array_key_exists('tags', $data)) {
            $this->syncTags($id, $data['tags']);
        }
        if (array_key_exists('experiences', $data)) {
            DB::table('candidate_experiences')->where('candidate_id', $id)->delete();
            foreach ($data['experiences'] as $e) {
                if (! is_array($e)) {
                    continue;
                }
                DB::table('candidate_experiences')->insert(['tenant_id' => TenancyScope::requireTenant(), 'candidate_id' => $id,
                    'employer' => self::str($e['employer'] ?? null, 160), 'job_title' => self::str($e['job_title'] ?? null, 160),
                    'started_on' => self::dateOrNull($e['started_on'] ?? null), 'finished_on' => self::dateOrNull($e['finished_on'] ?? null),
                    'description' => self::str($e['description'] ?? null, 2000)]);
            }
        }
        if (array_key_exists('education', $data)) {
            DB::table('candidate_education')->where('candidate_id', $id)->delete();
            foreach ($data['education'] as $e) {
                if (! is_array($e)) {
                    continue;
                }
                DB::table('candidate_education')->insert(['tenant_id' => TenancyScope::requireTenant(), 'candidate_id' => $id,
                    'institution' => self::str($e['institution'] ?? null, 160), 'degree' => self::str($e['degree'] ?? null, 160),
                    'level' => self::str($e['level'] ?? null, 60), 'finished_on' => self::dateOrNull($e['finished_on'] ?? null)]);
            }
        }
    }

    /**
     * @param  list<string>  $names
     */
    public function syncTags(string $id, array $names): void
    {
        $tenant = TenancyScope::requireTenant();
        $tagIds = [];
        foreach ($names as $name) {
            $tagId = DB::table('tags')->where('namespace', self::TAG_NAMESPACE)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->value('id');
            $tagIds[] = (string) ($tagId ?? DB::table('tags')->insertGetId(['tenant_id' => $tenant, 'namespace' => self::TAG_NAMESPACE, 'name' => $name]));
        }
        DB::table('taggings')->where('subject_type', self::SUBJECT)->where('subject_id', $id)
            ->whereIn('tag_id', DB::table('tags')->where('namespace', self::TAG_NAMESPACE)->select('id'))->whereNotIn('tag_id', $tagIds)->delete();
        foreach ($tagIds as $tagId) {
            DB::table('taggings')->insertOrIgnore(['tenant_id' => $tenant, 'tag_id' => $tagId, 'subject_type' => self::SUBJECT, 'subject_id' => $id]);
        }
    }

    /** @return list<string> */
    private function tags(string $id): array
    {
        return array_values(DB::table('taggings AS g')->join('tags AS t', 't.id', '=', 'g.tag_id')->where('g.subject_type', self::SUBJECT)
            ->where('g.subject_id', $id)->where('t.namespace', self::TAG_NAMESPACE)->orderBy('t.name')->pluck('t.name')->map(fn ($n) => (string) $n)->all());
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function auditable(array $row): array
    {
        foreach (['salary_expectation', 'document_number_enc', 'document_number_hash', 'accommodation_needs_enc', 'cv_text'] as $k) {
            if (array_key_exists($k, $row)) {
                $row[$k] = $row[$k] === null ? null : (string) config('audit.mask');
            }
        }

        return $row;
    }

    /** @return list<string> */
    private static function listFilter(mixed $v): array
    {
        if (is_string($v)) {
            $v = explode(',', $v);
        }

        return is_array($v) ? array_values(array_filter(array_map(fn ($s) => is_string($s) ? trim($s) : '', $v), fn ($s) => $s !== '')) : [];
    }

    /** @return list<string> */
    public static function pgArray(mixed $v): array
    {
        if ($v === null || $v === '' || $v === '{}') {
            return [];
        }
        $inner = trim((string) $v, '{}');
        if ($inner === '') {
            return [];
        }
        $out = str_getcsv($inner, ',', '"', '\\');

        return array_map(fn ($s) => (string) $s, $out);
    }

    /**
     * @param  list<string>  $items
     */
    public static function toPgArray(array $items): string
    {
        return '{'.implode(',', array_map(fn ($s) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $s).'"', $items)).'}';
    }

    private static function str(mixed $v, int $max): ?string
    {
        return is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
    }

    private static function dateOrNull(mixed $v): ?string
    {
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}(-\d{2})?$/', $v) !== 1) {
            return null;
        }

        return strlen($v) === 7 ? $v.'-01' : $v;
    }

    private static function date(mixed $v): ?string
    {
        return $v === null ? null : substr((string) $v, 0, 10);
    }

    private static function iso(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
