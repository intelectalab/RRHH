<?php

namespace App\Modules\Grievances\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * DEN-1 · Canales de denuncia (enlace público, categorías, anónimas y receptores) · DIS-1 · Tipos de falta del
 * reglamento interno · DEN-4 · RN-DEN-11 · Estadísticas agregadas sin datos identificables.
 */
final class GrievanceSettings
{
    public function __construct(private readonly AuditLogger $audit, private readonly ParameterResolver $parameters) {}

    // ------------------------------------------------------------------ Canales

    /**
     * @return list<array<string, mixed>>
     */
    public function channels(): array
    {
        return array_values(DB::table('complaint_channels')->whereNull('deleted_at')->orderBy('name')->get()->map(fn (stdClass $c): array => $this->channel($c))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createChannel(array $input): array
    {
        $values = $this->channelValues($input, null);
        $id = (string) DB::transaction(function () use ($values): string {
            $id = (string) DB::table('complaint_channels')->insertGetId($values + ['tenant_id' => TenancyScope::requireTenant()]);
            $this->audit->record('complaint_channel.created', 'complaint_channel', $id, null, array_diff_key($values, ['intro_text' => 1]));

            return $id;
        });

        return $this->channel($this->findChannel($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateChannel(string $id, array $input): array
    {
        $c = $this->findChannel($id);
        $values = $this->channelValues($input, $c);
        DB::transaction(function () use ($c, $values): void {
            DB::table('complaint_channels')->where('id', $c->id)->update($values + ['lock_version' => DB::raw('lock_version + 1'), 'updated_at' => now()]);
            $this->audit->record('complaint_channel.updated', 'complaint_channel', (string) $c->id, null, array_diff_key($values, ['intro_text' => 1]));
        });

        return $this->channel($this->findChannel($id));
    }

    // ------------------------------------------------------------------ Tipos de falta

    /**
     * @return list<array<string, mixed>>
     */
    public function faultTypes(bool $onlyActive): array
    {
        return array_values(DB::table('disciplinary_fault_types')->whereNull('deleted_at')->when($onlyActive, fn ($q) => $q->where('is_active', true))->orderBy('code')->get()
            ->map(fn (stdClass $t): array => $this->faultType($t))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createFaultType(array $input): array
    {
        $values = $this->faultValues($input, null);
        $id = (string) DB::transaction(function () use ($values): string {
            $id = (string) DB::table('disciplinary_fault_types')->insertGetId($values + ['tenant_id' => TenancyScope::requireTenant()]);
            $this->audit->record('disciplinary_fault_type.created', 'disciplinary_fault_type', $id, null, $values);

            return $id;
        });

        return $this->faultType($this->findFault($id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateFaultType(string $id, array $input): array
    {
        $t = $this->findFault($id);
        $values = $this->faultValues($input, $t);
        DB::transaction(function () use ($t, $values): void {
            DB::table('disciplinary_fault_types')->where('id', $t->id)->update($values + ['updated_at' => now()]);
            $this->audit->record('disciplinary_fault_type.updated', 'disciplinary_fault_type', (string) $t->id, (array) $t, $values);
        });

        return $this->faultType($this->findFault($id));
    }

    // ------------------------------------------------------------------ Estadísticas

    /**
     * RN-DEN-11 · Conteos por año, categoría, estado y resultado; las categorías con menos casos que el mínimo se
     * agrupan en «otras agrupadas». No se exponen fechas exactas ni personas.
     *
     * @return array<string, mixed>
     */
    public function statistics(?string $year): array
    {
        $min = $this->parameters->value('denuncias.estadistica_minimo_casos');
        $min = is_numeric($min) ? (int) $min : 3;
        $q = DB::table('complaints');
        if ($year !== null && preg_match('/^\d{4}$/', $year) === 1) {
            $q->whereBetween('received_on', ["{$year}-01-01", "{$year}-12-31"]);
        }
        $rows = $q->get(['category', 'status', 'outcome', 'received_on', 'received_by_third_party', 'is_anonymous']);
        $byCategory = $rows->groupBy('category')->map->count()->values()->all();
        $grouped = 0;
        $categories = [];
        foreach ($byCategory as $cat => $n) {
            if ($n < $min) {
                $grouped += $n;
            } else {
                $categories[] = ['category' => (string) $cat, 'cases' => $n];
            }
        }
        if ($grouped > 0) {
            $categories[] = ['category' => 'grouped', 'cases' => $grouped];
        }
        $count = fn (string $field): array => $rows->groupBy($field)->map->count()->filter(fn (int $n): bool => $n >= $min)->values()->all();

        return [
            'minimum_per_group' => $min,
            'total' => $rows->count(),
            'by_category' => $categories,
            'by_status' => $count('status'),
            'by_outcome' => $rows->whereNotNull('outcome')->groupBy('outcome')->map->count()->filter(fn (int $n): bool => $n >= $min)->values()->all(),
            'by_year' => $rows->groupBy(fn (stdClass $r): string => substr((string) $r->received_on, 0, 4))->map->count()->values()->all(),
            'anonymous_share' => $rows->count() < $min ? null : round($rows->where('is_anonymous', true)->count() * 100 / max(1, $rows->count()), 1),
        ];
    }

    // ------------------------------------------------------------------ Apoyo

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function channelValues(array $input, ?stdClass $current): array
    {
        $out = [];
        if ($current === null || array_key_exists('name', $input)) {
            $name = Errors::text($input['name'] ?? null, 150);
            if ($name === null) {
                throw Errors::invalid('name', 'grievances.channels.name', 'required');
            }
            $out['name'] = $name;
        }
        if ($current === null || array_key_exists('public_slug', $input)) {
            $slug = $input['public_slug'] ?? null;
            if (! is_string($slug) || preg_match('/^[a-z0-9][a-z0-9-]{2,59}$/', $slug) !== 1) {
                throw Errors::invalid('public_slug', 'grievances.channels.slug', 'format');
            }
            if (DB::table('complaint_channels')->where('public_slug', $slug)->whereNull('deleted_at')->when($current !== null, fn ($q) => $q->where('id', '!=', $current?->id))->exists()) {
                throw new AyniException('conflict', 409, (string) trans('grievances.channels.slug_taken'));
            }
            $out['public_slug'] = $slug;
        }
        if (array_key_exists('legal_entity_id', $input)) {
            $e = $input['legal_entity_id'] === null ? null : Errors::uuid($input['legal_entity_id']);
            if ($input['legal_entity_id'] !== null && ($e === null || ! DB::table('legal_entities')->where('id', $e)->exists())) {
                throw Errors::invalid('legal_entity_id', 'grievances.errors.legal_entity', 'exists');
            }
            $out['legal_entity_id'] = $e;
        }
        foreach (['allow_anonymous', 'is_active'] as $b) {
            if (array_key_exists($b, $input)) {
                $out[$b] = filter_var($input[$b], FILTER_VALIDATE_BOOLEAN);
            }
        }
        if (array_key_exists('intro_text', $input)) {
            $out['intro_text'] = Errors::text($input['intro_text'], 4000);
        }
        if (array_key_exists('categories', $input)) {
            $cats = $input['categories'];
            if ($cats !== null && (! is_array($cats) || array_diff($cats, PublicChannel::CATEGORIES) !== [])) {
                throw Errors::invalid('categories', 'grievances.errors.category', 'in');
            }
            $out['categories'] = $cats === null ? null : json_encode(array_values($cats), JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('receiver_user_ids', $input)) {
            $ids = $input['receiver_user_ids'];
            if ($ids !== null) {
                $holders = PermissionHolders::of('grievances.cases.admit');
                if (! is_array($ids) || array_filter($ids, fn ($u): bool => ! is_string($u) || ! in_array(strtolower($u), $holders, true)) !== []) {
                    throw Errors::invalid('receiver_user_ids', 'grievances.channels.receivers', 'receiver');
                }
                $ids = array_values(array_unique(array_map('strtolower', $ids)));
            }
            $out['receiver_user_ids'] = $ids === null ? null : json_encode($ids, JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function channel(stdClass $c): array
    {
        $receivers = is_string($c->receiver_user_ids) ? json_decode($c->receiver_user_ids, true) : null;

        return ['id' => (string) $c->id, 'name' => (string) $c->name, 'public_slug' => (string) $c->public_slug, 'public_path' => '/denuncias/'.$c->public_slug,
            'legal_entity_id' => $c->legal_entity_id, 'allow_anonymous' => (bool) $c->allow_anonymous, 'is_active' => (bool) $c->is_active,
            'categories' => is_string($c->categories) ? json_decode($c->categories, true) : null, 'intro_text' => $c->intro_text,
            'receivers' => is_array($receivers) ? DB::table('users')->whereIn('id', $receivers)->get(['id', 'display_name'])->map(fn (stdClass $u): array => ['user_id' => (string) $u->id, 'name' => (string) $u->display_name])->values()->all() : [],
            'receiver_candidates' => DB::table('users')->whereIn('id', PermissionHolders::of('grievances.cases.admit'))->orderBy('display_name')->get(['id', 'display_name'])
                ->map(fn (stdClass $u): array => ['user_id' => (string) $u->id, 'name' => (string) $u->display_name])->values()->all()];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function faultValues(array $input, ?stdClass $current): array
    {
        $out = [];
        if ($current === null || array_key_exists('code', $input)) {
            $code = Errors::text($input['code'] ?? null, 40);
            if ($code === null) {
                throw Errors::invalid('code', 'grievances.faults.code', 'required');
            }
            if (DB::table('disciplinary_fault_types')->where('code', $code)->whereNull('deleted_at')->when($current !== null, fn ($q) => $q->where('id', '!=', $current?->id))->exists()) {
                throw new AyniException('conflict', 409, (string) trans('grievances.faults.code_taken'));
            }
            $out['code'] = $code;
        }
        foreach (['name' => 150, 'internal_rule_reference' => 500] as $f => $max) {
            if ($current === null || array_key_exists($f, $input)) {
                $v = Errors::text($input[$f] ?? null, $max);
                if ($v === null) {
                    throw Errors::invalid($f, 'grievances.faults.'.$f, 'required');
                }
                $out[$f] = $v;
            }
        }
        if ($current === null || array_key_exists('severity', $input)) {
            if (! in_array($input['severity'] ?? null, ['minor', 'serious', 'very_serious'], true)) {
                throw Errors::invalid('severity', 'grievances.discipline.severity', 'in');
            }
            $out['severity'] = $input['severity'];
        }
        if (array_key_exists('description', $input)) {
            $out['description'] = Errors::text($input['description'], 4000);
        }
        if (array_key_exists('defense_days', $input)) {
            $d = $input['defense_days'] === null ? null : filter_var($input['defense_days'], FILTER_VALIDATE_INT);
            if ($input['defense_days'] !== null && (! is_int($d) || $d < 1 || $d > 60)) {
                throw Errors::invalid('defense_days', 'grievances.faults.defense_days', 'between');
            }
            $out['defense_days'] = $d;
        }
        if (array_key_exists('is_active', $input)) {
            $out['is_active'] = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function faultType(stdClass $t): array
    {
        return ['id' => (string) $t->id, 'code' => (string) $t->code, 'name' => (string) $t->name, 'severity' => (string) $t->severity,
            'internal_rule_reference' => (string) $t->internal_rule_reference, 'description' => $t->description,
            'defense_days' => $t->defense_days === null ? null : (int) $t->defense_days, 'is_active' => (bool) $t->is_active];
    }

    private function findChannel(string $id): stdClass
    {
        $c = DB::table('complaint_channels')->where('id', Errors::uuid($id) ?? '')->whereNull('deleted_at')->first();
        if ($c === null) {
            throw Errors::notFound();
        }

        return $c;
    }

    private function findFault(string $id): stdClass
    {
        $t = DB::table('disciplinary_fault_types')->where('id', Errors::uuid($id) ?? '')->whereNull('deleted_at')->first();
        if ($t === null) {
            throw Errors::notFound();
        }

        return $t;
    }
}
