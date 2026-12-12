<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Setup\CountryPackData;
use App\Shared\Tenancy\TenancyScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ATS-2 · ATS-3 · Ofertas publicadas de una vacante, por canal: portal propio de empleos, interno (colaboradores) y
 * bolsas externas (por adaptador, vía outbox). Cada oferta del portal tiene dirección propia (slug), fechas de
 * apertura y cierre, y metadatos para buscadores. El portal público solo muestra ofertas publicadas de vacantes
 * abiertas de la organización del host, dentro de sus fechas: pausar, cubrir o cancelar la vacante la retira al
 * instante (la consulta lo exige, no depende de una tarea).
 */
final class JobPostings
{
    public const CHANNELS = ['career_site', 'internal', 'job_board'];

    public function __construct(
        private readonly ParameterResolver $parameters,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * Publica la vacante en los canales pedidos (por defecto el portal propio; una vacante solo interna, en el canal
     * interno). Reabrir una vacante pausada reactiva sus ofertas.
     *
     * @param  array<string, mixed>  $input
     */
    public function open(\stdClass $r, array $input): void
    {
        $channels = $input['channels'] ?? null;
        if ($channels === null) {
            $existing = DB::table('job_postings')->where('job_requisition_id', $r->id)->whereNull('deleted_at')->where('status', 'paused')->pluck('channel')->unique()->values()->all();
            $channels = $existing !== [] ? $existing : ['career_site'];
        }
        $boards = $input['job_boards'] ?? [];
        $errors = [];
        if (! is_array($channels) || $channels === [] || array_diff($channels, self::CHANNELS) !== []) {
            $errors['channels'] = [(string) trans('validation.in', ['attribute' => 'channels'])];
        }
        if (! is_array($boards) || array_filter($boards, fn ($b) => ! is_string($b) || $b === '') !== []) {
            $errors['job_boards'] = [(string) trans('validation.array', ['attribute' => 'job_boards'])];
        }
        $opensAt = $this->date($input['opens_at'] ?? null, 'opens_at', $errors);
        $closesOn = $this->date($input['closes_on'] ?? null, 'closes_on', $errors);
        $expiresAt = $closesOn?->endOfDay();
        if ($expiresAt !== null && $expiresAt->isPast()) {
            $errors['closes_on'] = [(string) trans('recruiting.postings.closes_in_past')];
        }
        if ($expiresAt !== null && $opensAt !== null && $opensAt->greaterThan($expiresAt)) {
            $errors['closes_on'] = [(string) trans('recruiting.postings.closes_before_opens')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        /** @var list<string> $channels */
        if ((bool) $r->is_internal_only) {
            $channels = ['internal'];
        }
        if (in_array('job_board', $channels, true) && $boards === [] && ! DB::table('job_postings')->where('job_requisition_id', $r->id)->where('channel', 'job_board')->exists()) {
            throw ValidationException::withMessages(['job_boards' => [(string) trans('recruiting.postings.boards_required')]]);
        }
        // RN-ATS-12 · El rango salarial se publica solo si la empresa lo permite y la vacante lo tiene.
        $showSalary = ($input['show_salary'] ?? false) === true && $this->parameters->value('reclutamiento.mostrar_rango_salarial', (string) $r->legal_entity_id) === true
            && ($r->salary_min !== null || $r->salary_max !== null);
        $site = DB::table('career_sites')->whereNull('deleted_at')->where(fn ($w) => $w->where('legal_entity_id', $r->legal_entity_id)->orWhereNull('legal_entity_id'))
            ->orderByRaw('legal_entity_id IS NULL')->value('id');
        $common = ['title' => (string) $r->title, 'body' => $r->description, 'show_salary' => $showSalary, 'status' => 'published', 'published_at' => now(),
            'opens_at' => $opensAt, 'expires_at' => $expiresAt, 'seo_title' => (string) $r->title, 'seo_description' => Str::limit(strip_tags((string) $r->description), 155, '…')];
        $targets = [];
        foreach ($channels as $channel) {
            if ($channel === 'job_board') {
                $codes = $boards !== [] ? $boards : DB::table('job_postings')->where('job_requisition_id', $r->id)->where('channel', 'job_board')->pluck('job_board_code')->all();
                foreach ($codes as $code) {
                    $targets[] = ['channel' => 'job_board', 'job_board_code' => (string) $code];
                }
            } else {
                $targets[] = ['channel' => $channel, 'job_board_code' => null];
            }
        }
        foreach ($targets as $t) {
            $q = DB::table('job_postings')->where('job_requisition_id', $r->id)->whereNull('deleted_at')->where('channel', $t['channel'])
                ->when($t['job_board_code'] !== null, fn (Builder $w) => $w->where('job_board_code', $t['job_board_code']));
            $existing = $q->first(['id', 'slug']);
            if ($existing !== null) {
                $postingId = (string) $existing->id;
                DB::table('job_postings')->where('id', $postingId)->update($common);
            } else {
                $slug = $t['channel'] === 'career_site' ? Str::slug((string) $r->title).'-'.strtolower((string) $r->code) : null;
                $postingId = (string) DB::table('job_postings')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'job_requisition_id' => $r->id,
                    'career_site_id' => $site, 'channel' => $t['channel'], 'job_board_code' => $t['job_board_code'], 'slug' => $slug] + $common);
            }
            if ($t['channel'] === 'job_board') {
                $this->outbox->record(DomainEventTypes::JOB_POSTING_SYNC_REQUESTED, 'job_posting', $postingId, ['job_posting_id' => $postingId, 'operation' => 'publish']);
            }
        }
    }

    /** Pausar: las ofertas dejan de verse de inmediato y se retiran de las bolsas. */
    public function pause(string $requisitionId): void
    {
        $this->withdraw($requisitionId, 'paused', ['published']);
    }

    /** Cubrir o cancelar: las ofertas se cierran. */
    public function close(string $requisitionId): void
    {
        $this->withdraw($requisitionId, 'closed', ['draft', 'published', 'paused']);
    }

    /**
     * @param  list<string>  $from
     */
    private function withdraw(string $requisitionId, string $to, array $from): void
    {
        $rows = DB::table('job_postings')->where('job_requisition_id', $requisitionId)->whereNull('deleted_at')->whereIn('status', $from)->get(['id', 'channel', 'external_reference']);
        foreach ($rows as $p) {
            DB::table('job_postings')->where('id', $p->id)->update(['status' => $to]);
            if ($p->channel === 'job_board' && $p->external_reference !== null) {
                $this->outbox->record(DomainEventTypes::JOB_POSTING_SYNC_REQUESTED, 'job_posting', (string) $p->id, ['job_posting_id' => (string) $p->id, 'operation' => 'withdraw']);
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forRequisition(string $requisitionId): array
    {
        return array_values(DB::table('job_postings')->where('job_requisition_id', $requisitionId)->whereNull('deleted_at')->orderBy('channel')->get()
            ->map(fn ($p) => ['id' => (string) $p->id, 'channel' => (string) $p->channel, 'job_board_code' => $p->job_board_code, 'slug' => $p->slug,
                'url_path' => $p->slug === null ? null : '/empleos/'.$p->slug, 'status' => (string) $p->status, 'show_salary' => (bool) $p->show_salary,
                'opens_at' => self::iso($p->opens_at), 'expires_at' => self::iso($p->expires_at), 'published_at' => self::iso($p->published_at),
                'external_reference' => $p->external_reference])->values()->all());
    }

    // ---------- ATS-3 · Portal público ----------

    /**
     * Ofertas visibles en el portal: publicadas, de vacantes abiertas, dentro de sus fechas.
     */
    private function visible(): Builder
    {
        $now = now();

        return DB::table('job_postings AS p')->join('job_requisitions AS r', 'r.id', '=', 'p.job_requisition_id')
            ->leftJoin('sites AS s', 's.id', '=', 'r.site_id')
            ->whereNull('p.deleted_at')->whereNull('r.deleted_at')->where('p.channel', 'career_site')->where('p.status', 'published')
            ->where('r.status', 'open')->where(fn ($w) => $w->whereNull('p.opens_at')->orWhere('p.opens_at', '<=', $now))
            ->where(fn ($w) => $w->whereNull('p.expires_at')->orWhere('p.expires_at', '>', $now));
    }

    /** ATS-4 · Vacante de una oferta visible en el portal (para postular). */
    public function requisitionForSlug(string $slug): ?\stdClass
    {
        $p = $this->visible()->where('p.slug', $slug)->first(['r.id']);

        return $p === null ? null : DB::table('job_requisitions')->where('id', $p->id)->first();
    }

    /**
     * @param  array{q?: string|null, modality?: string|null, site_id?: string|null}  $filters
     * @return array<string, mixed>
     */
    public function portal(array $filters): array
    {
        $q = $this->visible();
        if (($filters['q'] ?? '') !== '') {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $filters['q']).'%';
            $q->where(fn ($w) => $w->where('p.title', 'ilike', $term)->orWhere('r.description', 'ilike', $term)->orWhere('r.requirements', 'ilike', $term));
        }
        if (($filters['modality'] ?? '') !== '') {
            $q->where('r.work_modality', $filters['modality']);
        }
        if (($filters['site_id'] ?? '') !== '') {
            $q->where('r.site_id', $filters['site_id']);
        }
        $jobs = $q->orderByDesc('p.published_at')->limit(200)->get(['p.*', 'r.work_modality', 'r.employment_kind', 'r.salary_min', 'r.salary_max', 'r.currency', 'r.site_id',
            's.name AS site_name', 's.address AS site_address', 'r.requirements', 'r.benefits_text', 'r.description'])
            ->map(fn ($p) => $this->publicJob($p, false))->values()->all();
        $sites = $this->visible()->whereNotNull('r.site_id')->distinct()->get(['r.site_id', 's.name'])
            ->map(fn ($s) => ['id' => (string) $s->site_id, 'name' => (string) $s->name])->values()->all();

        return ['site' => $this->siteProfile(), 'jobs' => $jobs, 'filters' => ['sites' => $sites, 'modalities' => ['onsite', 'remote', 'hybrid']]];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function publicJob(\stdClass|string $posting, bool $full = true): ?array
    {
        if (is_string($posting)) {
            $posting = $this->visible()->where('p.slug', $posting)->first(['p.*', 'r.work_modality', 'r.employment_kind', 'r.salary_min', 'r.salary_max', 'r.currency',
                'r.site_id', 's.name AS site_name', 's.address AS site_address', 'r.requirements', 'r.benefits_text', 'r.description']);
            if ($posting === null) {
                return null;
            }
        }
        $salary = null;
        if ((bool) $posting->show_salary && ($posting->salary_min !== null || $posting->salary_max !== null)) {
            $cur = (string) ($posting->currency ?? 'PEN');
            $salary = ['min' => $posting->salary_min === null ? null : ['amount' => (string) BigDecimal::of((string) $posting->salary_min)->toScale(2), 'currency' => $cur],
                'max' => $posting->salary_max === null ? null : ['amount' => (string) BigDecimal::of((string) $posting->salary_max)->toScale(2), 'currency' => $cur]];
        }
        $job = ['slug' => (string) $posting->slug, 'url_path' => '/empleos/'.$posting->slug, 'title' => (string) $posting->title,
            'location' => $posting->site_name, 'modality' => $posting->work_modality, 'employment_kind' => $posting->employment_kind,
            'summary' => $posting->seo_description, 'published_at' => self::iso($posting->published_at), 'closes_at' => self::iso($posting->expires_at),
            'salary_range' => $salary];
        if (! $full) {
            return $job;
        }

        return $job + ['description' => $posting->description, 'requirements' => $posting->requirements, 'benefits' => $posting->benefits_text,
            'seo' => ['title' => $posting->seo_title ?? $posting->title, 'description' => $posting->seo_description],
            'structured_data' => $this->jobPostingLd($posting, $salary)];
    }

    /**
     * Datos estructurados schema.org/JobPosting para buscadores.
     *
     * @param  array{min: array{amount: string, currency: string}|null, max: array{amount: string, currency: string}|null}|null  $salary
     * @return array<string, mixed>
     */
    private function jobPostingLd(\stdClass $p, ?array $salary): array
    {
        $org = $this->siteProfile();
        $ld = ['@context' => 'https://schema.org/', '@type' => 'JobPosting', 'title' => (string) $p->title,
            'description' => nl2br(e(trim((string) $p->description."\n\n".(string) $p->requirements."\n\n".(string) $p->benefits_text)), false),
            'datePosted' => CarbonImmutable::parse((string) $p->published_at)->toDateString(),
            'hiringOrganization' => ['@type' => 'Organization', 'name' => $org['name']],
            'identifier' => ['@type' => 'PropertyValue', 'name' => $org['name'], 'value' => (string) $p->slug],
            'directApply' => true];
        if ($p->expires_at !== null) {
            $ld['validThrough'] = CarbonImmutable::parse((string) $p->expires_at)->toIso8601String();
        }
        if ($p->work_modality === 'remote') {
            $ld['jobLocationType'] = 'TELECOMMUTE';
            $ld['applicantLocationRequirements'] = ['@type' => 'Country', 'name' => CountryPackData::tenantCountry()];
        }
        if ($p->site_name !== null) {
            $ld['jobLocation'] = ['@type' => 'Place', 'name' => (string) $p->site_name,
                'address' => array_filter(['@type' => 'PostalAddress', 'streetAddress' => $p->site_address, 'addressCountry' => CountryPackData::tenantCountry()])];
        }
        if ($salary !== null) {
            $ld['baseSalary'] = ['@type' => 'MonetaryAmount', 'currency' => ($salary['min'] ?? $salary['max'])['currency'] ?? 'PEN',
                'value' => array_filter(['@type' => 'QuantitativeValue', 'minValue' => $salary['min']['amount'] ?? null, 'maxValue' => $salary['max']['amount'] ?? null, 'unitText' => 'MONTH'])];
        }

        return $ld;
    }

    /**
     * Marca y textos del portal (career_sites); sin configuración, el nombre de la organización.
     *
     * @return array{name: string, title: string, intro: string|null, branding: array<string, mixed>}
     */
    public function siteProfile(): array
    {
        $name = (string) (DB::table('current_tenant')->value('name') ?? '');
        $s = DB::table('career_sites')->whereNull('deleted_at')->orderByRaw('legal_entity_id IS NOT NULL')->first();

        return ['name' => $name, 'title' => $s->title ?? $name, 'intro' => $s?->intro,
            'branding' => $s?->branding === null ? [] : (array) json_decode((string) $s->branding, true)];
    }

    /**
     * ATS-3 · Configuración del portal de la organización (marca, textos, metadatos, publicado).
     *
     * @return array<string, mixed>
     */
    public function careerSite(): array
    {
        $s = DB::table('career_sites')->whereNull('deleted_at')->whereNull('legal_entity_id')->first();
        $name = (string) (DB::table('current_tenant')->value('name') ?? '');

        return ['id' => $s === null ? null : (string) $s->id, 'slug' => $s->slug ?? null, 'title' => $s->title ?? $name, 'intro' => $s->intro ?? null,
            'branding' => $s?->branding === null ? [] : (array) json_decode((string) $s->branding, true),
            'seo' => $s?->seo === null ? [] : (array) json_decode((string) $s->seo, true), 'is_published' => (bool) ($s->is_published ?? true),
            'url_path' => '/empleos'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateCareerSite(array $input, ?string $userId, AuditLogger $audit): array
    {
        $errors = [];
        foreach (['title' => 160, 'intro' => 4000] as $k => $max) {
            if (array_key_exists($k, $input) && $input[$k] !== null && (! is_string($input[$k]) || mb_strlen($input[$k]) > $max)) {
                $errors[$k] = [(string) trans('validation.string', ['attribute' => $k])];
            }
        }
        $branding = $input['branding'] ?? null;
        if ($branding !== null && (! is_array($branding) || array_diff(array_keys($branding), ['primary_color', 'logo_url', 'cover_url']) !== []
            || (isset($branding['primary_color']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string) $branding['primary_color']) !== 1))) {
            $errors['branding'] = [(string) trans('recruiting.career_site.invalid_branding')];
        }
        $seo = $input['seo'] ?? null;
        if ($seo !== null && (! is_array($seo) || array_diff(array_keys($seo), ['title', 'description']) !== [])) {
            $errors['seo'] = [(string) trans('recruiting.career_site.invalid_seo')];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $data = array_filter(['title' => $input['title'] ?? null, 'intro' => $input['intro'] ?? null,
            'branding' => $branding === null ? null : json_encode($branding), 'seo' => $seo === null ? null : json_encode($seo)], fn ($v) => $v !== null);
        if (array_key_exists('is_published', $input)) {
            $data['is_published'] = (bool) $input['is_published'];
        }

        return DB::transaction(function () use ($data, $audit): array {
            $s = DB::table('career_sites')->whereNull('deleted_at')->whereNull('legal_entity_id')->lockForUpdate()->first();
            if ($s === null) {
                $slug = Str::slug((string) (DB::table('current_tenant')->value('slug') ?? 'empleos')) ?: 'empleos';
                $id = (string) DB::table('career_sites')->insertGetId(['tenant_id' => TenancyScope::requireTenant(), 'slug' => $slug, 'is_published' => true] + $data);
                $audit->record('career_site.created', 'career_site', $id, null, $data);
            } else {
                DB::table('career_sites')->where('id', $s->id)->update($data);
                $audit->record('career_site.updated', 'career_site', (string) $s->id, array_intersect_key((array) $s, $data), $data);
            }

            return $this->careerSite();
        });
    }

    /** ¿El portal está publicado? Sin configuración, sí (las ofertas publicadas se ven). */
    public function portalPublished(): bool
    {
        $s = DB::table('career_sites')->whereNull('deleted_at')->whereNull('legal_entity_id')->first(['is_published']);

        return $s === null || (bool) $s->is_published;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function date(mixed $value, string $field, array &$errors): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value);
        } catch (\Throwable) {
            $errors[$field] = [(string) trans('validation.date', ['attribute' => $field])];

            return null;
        }
    }

    private static function iso(mixed $v): ?string
    {
        return $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();
    }
}
