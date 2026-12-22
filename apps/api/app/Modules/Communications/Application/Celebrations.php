<?php

namespace App\Modules\Communications\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CIN-4 · Cumpleaños y aniversarios.
 *
 *  - RN-CIN-04: un cumpleaños solo se muestra si la persona lo permite (people.show_birthday; si no eligió, rige
 *    celebraciones.cumpleanos_visible_por_defecto) y si la organización no los ocultó (celebraciones.mostrar_cumpleanos).
 *    Solo viaja el día y el mes, nunca el año ni la edad.
 *  - Los aniversarios de ingreso usan la antigüedad reconocida o la fecha de ingreso; no son datos sensibles.
 *  - Publicación automática diaria con plantillas editables (comunicaciones.publicar_celebraciones), dirigida a la
 *    empresa de la persona; idempotente por persona, tipo y fecha.
 */
final class Celebrations
{
    public const VARIABLES = ['{nombre}', '{anios}', '{empresa}'];

    public function __construct(
        private readonly ParameterResolver $parameters,
        private readonly Audience $audience,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($to->lt($from) || $from->diffInDays($to) > 62) {
            throw Posts::invalid('to', (string) trans('communications.celebrations.range_invalid'));
        }
        $items = [];
        foreach ($this->people() as $p) {
            if ($p->birth_date !== null && $this->showsBirthday($p->show_birthday)) {
                $date = $this->nextIn(CarbonImmutable::parse((string) $p->birth_date), $from, $to);
                if ($date !== null) {
                    $items[] = ['kind' => 'birthday', 'date' => $date->toDateString(), 'day' => $date->format('m-d'), 'employment_id' => (string) $p->employment_id,
                        'name' => $this->name($p), 'years' => null, 'legal_entity_name' => $p->legal_entity_name];
                }
            }
            $since = $p->seniority_date ?? $p->hire_date;
            if ($since !== null) {
                $start = CarbonImmutable::parse((string) $since);
                $date = $this->nextIn($start, $from, $to);
                if ($date !== null && $date->year > $start->year) {
                    $items[] = ['kind' => 'anniversary', 'date' => $date->toDateString(), 'day' => $date->format('m-d'), 'employment_id' => (string) $p->employment_id,
                        'name' => $this->name($p), 'years' => $date->year - $start->year, 'legal_entity_name' => $p->legal_entity_name];
                }
            }
        }
        usort($items, fn (array $a, array $b): int => [$a['date'], $a['kind'], $a['name']] <=> [$b['date'], $b['kind'], $b['name']]);

        return $items;
    }

    /**
     * @return array{show_birthday: bool, chosen: bool, organization_default: bool, organization_hides_birthdays: bool}
     */
    public function preferences(string $userId): array
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        $value = $person === null ? null : DB::table('people')->where('id', $person)->value('show_birthday');
        $default = (bool) ($this->parameters->value('celebraciones.cumpleanos_visible_por_defecto') ?? true);

        return ['show_birthday' => $value === null ? $default : (bool) $value, 'chosen' => $value !== null, 'organization_default' => $default,
            'organization_hides_birthdays' => ! (bool) ($this->parameters->value('celebraciones.mostrar_cumpleanos') ?? true)];
    }

    /**
     * @return array{show_birthday: bool, chosen: bool, organization_default: bool, organization_hides_birthdays: bool}
     */
    public function setPreference(string $userId, mixed $show): array
    {
        if (! is_bool($show) && ! in_array($show, [0, 1, '0', '1', 'true', 'false'], true)) {
            throw Posts::invalid('show_birthday', (string) trans('communications.celebrations.preference_invalid'));
        }
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        if ($person === null) {
            throw Posts::invalid('show_birthday', (string) trans('communications.celebrations.no_person'));
        }
        $value = filter_var($show, FILTER_VALIDATE_BOOL);
        DB::transaction(function () use ($person, $value): void {
            $before = DB::table('people')->where('id', $person)->value('show_birthday');
            DB::table('people')->where('id', $person)->update(['show_birthday' => $value, 'updated_at' => now()]);
            $this->audit->record('person.birthday_visibility_changed', 'person', (string) $person, ['show_birthday' => $before], ['show_birthday' => $value]);
        });

        return $this->preferences($userId);
    }

    /**
     * Plantillas de la organización (se crean con el texto por defecto la primera vez).
     *
     * @return array<int, array<string, mixed>>
     */
    public function templates(): array
    {
        foreach (['birthday', 'anniversary'] as $kind) {
            if (! DB::table('celebration_templates')->where('kind', $kind)->whereNull('deleted_at')->exists()) {
                DB::table('celebration_templates')->insertOrIgnore(['tenant_id' => TenancyScope::requireTenant(), 'kind' => $kind,
                    'title_template' => (string) trans("communications.celebrations.default.{$kind}.title"),
                    'body_template' => (string) trans("communications.celebrations.default.{$kind}.body")]);
            }
        }

        return DB::table('celebration_templates')->whereNull('deleted_at')->orderBy('kind')->get()->map(fn (\stdClass $t): array => $this->presentTemplate($t))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function template(string $id): array
    {
        return $this->presentTemplate($this->findTemplate($id));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function updateTemplate(string $id, array $in): array
    {
        $t = $this->findTemplate($id);
        $title = trim((string) ($in['title_template'] ?? $t->title_template));
        $body = trim((string) ($in['body_template'] ?? $t->body_template));
        if ($title === '' || $body === '' || mb_strlen($title) > 200) {
            throw Posts::invalid('title_template', (string) trans('communications.celebrations.template_required'));
        }
        preg_match_all('/\{[a-z_]+\}/u', $title.' '.$body, $m);
        foreach ($m[0] as $var) {
            if (! in_array($var, self::VARIABLES, true)) {
                throw Posts::invalid('body_template', (string) trans('communications.celebrations.variable_invalid', ['variable' => $var]));
            }
        }
        $row = ['title_template' => $title, 'body_template' => $body, 'is_active' => filter_var($in['is_active'] ?? $t->is_active, FILTER_VALIDATE_BOOL)];
        DB::transaction(function () use ($t, $row): void {
            DB::table('celebration_templates')->where('id', $t->id)->update($row + ['updated_at' => now()]);
            $this->audit->record('celebration_template.updated', 'celebration_template', (string) $t->id, (array) $t, $row);
        });

        return $this->template($id);
    }

    /**
     * Publicación automática del día: cumpleaños visibles y aniversarios, por empresa. Idempotente.
     */
    public function publishToday(): int
    {
        $today = LocalDate::today();
        $created = 0;
        $this->templates();
        $tpl = DB::table('celebration_templates')->whereNull('deleted_at')->where('is_active', true)->get()->keyBy('kind');
        foreach ($this->celebrantsOn($today) as $c) {
            if (! (bool) ($this->parameters->value('comunicaciones.publicar_celebraciones', $c['legal_entity_id']) ?? true) || ! $tpl->has($c['kind'])) {
                continue;
            }
            $key = $c['kind'].':'.$c['employment_id'].':'.$today->toDateString();
            if (DB::table('posts')->where('celebration_key', $key)->exists()) {
                continue;
            }
            $vars = ['{nombre}' => $c['name'], '{anios}' => (string) ($c['years'] ?? ''), '{empresa}' => (string) $c['legal_entity_name']];
            $t = $tpl->get($c['kind']);
            if (! $t instanceof \stdClass) {
                continue;
            }
            DB::transaction(function () use ($c, $vars, $t, $key, &$created, $today): void {
                $id = (string) DB::table('posts')->insertGetId([
                    'tenant_id' => TenancyScope::requireTenant(), 'kind' => $c['kind'], 'title' => strtr((string) $t->title_template, $vars),
                    'body' => strtr((string) $t->body_template, $vars), 'status' => 'published', 'published_at' => now(), 'is_automatic' => true,
                    'celebration_key' => $key, 'expires_at' => $today->addDay()->startOfDay()->toIso8601String(), 'allow_comments' => true,
                ]);
                DB::table('post_audiences')->insert(['tenant_id' => TenancyScope::requireTenant(), 'post_id' => $id, 'include_all' => false, 'legal_entity_id' => $c['legal_entity_id']]);
                $size = $this->audience->forPost((object) ['id' => $id])->distinct()->count('e.person_id');
                DB::table('posts')->where('id', $id)->update(['audience_size' => $size]);
                $this->outbox->record(DomainEventTypes::ANNOUNCEMENT_PUBLISHED, 'post', $id, ['post_id' => $id, 'kind' => $c['kind'], 'version' => 1,
                    'requires_read_confirmation' => false, 'audience_size' => $size]);
                $created++;
            });
        }

        return $created;
    }

    /**
     * @return list<array{kind: string, employment_id: string, legal_entity_id: string, legal_entity_name: string, name: string, years: int|null}>
     */
    private function celebrantsOn(CarbonImmutable $day): array
    {
        $out = [];
        foreach ($this->between($day, $day) as $i) {
            $le = DB::table('employments as e')->join('legal_entities as l', 'l.id', '=', 'e.legal_entity_id')->where('e.id', $i['employment_id'])->first(['l.id', 'l.legal_name']);
            if ($le === null) {
                continue;
            }
            $out[] = ['kind' => (string) $i['kind'], 'employment_id' => (string) $i['employment_id'], 'legal_entity_id' => (string) $le->id,
                'legal_entity_name' => (string) $le->legal_name, 'name' => (string) $i['name'], 'years' => $i['years']];
        }

        return $out;
    }

    private function showsBirthday(mixed $personChoice): bool
    {
        if (! (bool) ($this->parameters->value('celebraciones.mostrar_cumpleanos') ?? true)) {
            return false;
        }
        if ($personChoice !== null) {
            return (bool) $personChoice;
        }

        return (bool) ($this->parameters->value('celebraciones.cumpleanos_visible_por_defecto') ?? true);
    }

    /** Siguiente ocurrencia (mismo día y mes) dentro del rango; el 29 de febrero se celebra el 28 en años no bisiestos. */
    private function nextIn(CarbonImmutable $origin, CarbonImmutable $from, CarbonImmutable $to): ?CarbonImmutable
    {
        foreach (array_unique([$from->year, $to->year]) as $year) {
            $day = $origin->month === 2 && $origin->day === 29 && ! checkdate(2, 29, $year) ? 28 : $origin->day;
            $d = CarbonImmutable::parse(sprintf('%04d-%02d-%02d', $year, $origin->month, $day))->startOfDay();
            if ($d->betweenIncluded($from->startOfDay(), $to->endOfDay())) {
                return $d;
            }
        }

        return null;
    }

    /**
     * Personas con relación laboral vigente (una por persona, la más antigua).
     *
     * @return list<\stdClass>
     */
    private function people(): array
    {
        $rows = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->leftJoin('legal_entities as l', 'l.id', '=', 'e.legal_entity_id')
            ->whereIn('e.status', ['active', 'suspended'])->whereNull('e.deleted_at')->whereNull('p.deleted_at')->whereNull('p.anonymized_at')
            ->orderBy('e.hire_date')
            ->get(['e.id as employment_id', 'e.hire_date', 'e.seniority_date', 'p.id as person_id', 'p.first_names', 'p.preferred_name', 'p.paternal_surname',
                'p.birth_date', 'p.show_birthday', 'l.legal_name as legal_entity_name']);
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->person_id] ??= $r;
        }

        return array_values($out);
    }

    private function name(\stdClass $p): string
    {
        return trim(((string) ($p->preferred_name ?: $p->first_names)).' '.$p->paternal_surname);
    }

    private function findTemplate(string $id): \stdClass
    {
        $t = Str::isUuid($id) ? DB::table('celebration_templates')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($t === null) {
            throw Posts::notFound();
        }

        return $t;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentTemplate(\stdClass $t): array
    {
        return ['id' => (string) $t->id, 'kind' => (string) $t->kind, 'title_template' => (string) $t->title_template, 'body_template' => (string) $t->body_template,
            'is_active' => (bool) $t->is_active, 'variables' => self::VARIABLES,
            'created_at' => CarbonImmutable::parse((string) $t->created_at)->toIso8601String(), 'updated_at' => CarbonImmutable::parse((string) $t->updated_at)->toIso8601String()];
    }
}
