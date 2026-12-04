<?php

namespace App\Modules\Platform\Application\Web;

use App\Modules\Platform\Application\Console\ConsoleAudit;
use App\Modules\Platform\Domain\Web\WebPopupStateMachine;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use App\Shared\Exceptions\AyniException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WEB-11 · Popups del sitio: disparador (intención de salida, porcentaje de desplazamiento o segundos en la página),
 * páginas donde se muestran y donde no, dispositivo y cada cuántos días puede volver a ver el mismo visitante. El
 * registro y el pago nunca muestran popups, aunque la regla los incluya. Como mucho uno por visita: lo decide el
 * sitio con lo que le entrega forSite().
 */
final class SitePopups
{
    /** Páginas donde nunca aparece un popup (el sitio las compara sin el prefijo de idioma). */
    public const NEVER_ON = ['/registro', '/registro/*', '/pago', '/pago/*'];

    public function __construct(
        private readonly WebPopupStateMachine $machine,
        private readonly ConsoleAudit $audit,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?string $status): array
    {
        $rows = DB::table('web_popups')->when($status !== null && $status !== '', fn ($q) => $q->where('status', $status))
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'paused' THEN 1 ELSE 2 END")->orderByDesc('created_at')->get();

        return array_values($rows->map(fn ($r): array => $this->present($r))->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        return $this->present($this->find($id));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(array $data, PlatformUser $actor): array
    {
        $id = (string) Str::uuid();
        DB::transaction(function () use ($id, $data, $actor): void {
            DB::table('web_popups')->insert(['id' => $id] + $this->columns($data));
            $this->audit->record('web_popup.created', $actor, 'web_popup', $id, null, $this->columns($data));
        });

        return $this->show($id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function update(string $id, array $data, PlatformUser $actor): array
    {
        $row = $this->find($id);
        if ($row->status === 'archived') {
            throw new AyniException('popup_archived', 409, (string) trans('platform.web.popup_archived'));
        }
        $changes = $this->columns($data, true);
        DB::transaction(function () use ($row, $changes, $actor): void {
            DB::table('web_popups')->where('id', $row->id)->update($changes);
            $before = array_intersect_key((array) $row, $changes);
            $this->audit->record('web_popup.updated', $actor, 'web_popup', (string) $row->id, $before, $changes);
        });

        return $this->show((string) $row->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function transition(string $id, string $action, PlatformUser $actor): array
    {
        $row = $this->find($id);
        $next = $this->machine->getNextState((string) $row->status, $action);
        DB::transaction(function () use ($row, $next, $action, $actor): void {
            DB::table('web_popups')->where('id', $row->id)->update(['status' => $next]);
            $this->audit->record('web_popup.'.$action, $actor, 'web_popup', (string) $row->id, ['status' => $row->status], ['status' => $next]);
        });

        return $this->show((string) $row->id);
    }

    /**
     * Popups activos tal como los necesita el sitio (sin nombre interno ni estado).
     *
     * @return list<array<string, mixed>>
     */
    public function forSite(): array
    {
        $rows = DB::table('web_popups')->where('status', 'active')->orderByDesc('created_at')->limit(20)->get();

        return array_values($rows->map(fn ($r): array => [
            'id' => (string) $r->id,
            'trigger' => (string) $r->trigger,
            'trigger_value' => (int) $r->trigger_value,
            'pages' => $this->pgArray($r->pages),
            'excluded_pages' => array_values(array_unique([...$this->pgArray($r->excluded_pages), ...self::NEVER_ON])),
            'device' => (string) $r->device,
            'frequency_days' => (int) $r->frequency_days,
            'locale' => $r->locale,
            'title' => (string) $r->title,
            'body' => (string) $r->body,
            'cta_label' => $r->cta_label,
            'cta_href' => $r->cta_href,
        ])->all());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function columns(array $data, bool $partial = false): array
    {
        $out = [];
        foreach (['name', 'trigger', 'trigger_value', 'device', 'frequency_days', 'locale', 'title', 'body', 'cta_label', 'cta_href'] as $field) {
            if (array_key_exists($field, $data)) {
                $out[$field] = $data[$field];
            }
        }
        foreach (['pages', 'excluded_pages'] as $field) {
            if (array_key_exists($field, $data)) {
                $out[$field] = $this->toPgArray(is_array($data[$field]) ? $data[$field] : []);
            }
        }
        if (! $partial) {
            $out += ['trigger_value' => 0, 'device' => 'all', 'frequency_days' => 7];
        }

        return $out;
    }

    /**
     * @param  array<int, mixed>  $items
     */
    private function toPgArray(array $items): ?string
    {
        $items = array_values(array_filter(array_map(fn ($i): string => trim((string) $i), $items), fn (string $i): bool => $i !== ''));
        if ($items === []) {
            return null;
        }

        return '{'.implode(',', array_map(fn (string $i): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $i).'"', $items)).'}';
    }

    /**
     * @return list<string>
     */
    private function pgArray(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === '{}') {
            return [];
        }
        $inner = substr((string) $raw, 1, -1);
        $out = str_getcsv($inner, ',', '"', '\\');

        return array_map(fn ($v): string => (string) $v, $out);
    }

    private function find(string $id): \stdClass
    {
        $row = Str::isUuid($id) ? DB::table('web_popups')->where('id', $id)->first() : null;
        if (! $row instanceof \stdClass) {
            throw new AyniException('not_found', 404);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r): array
    {
        return [
            'id' => (string) $r->id,
            'name' => (string) $r->name,
            'trigger' => (string) $r->trigger,
            'trigger_value' => (int) $r->trigger_value,
            'pages' => $this->pgArray($r->pages),
            'excluded_pages' => $this->pgArray($r->excluded_pages),
            'device' => (string) $r->device,
            'frequency_days' => (int) $r->frequency_days,
            'locale' => $r->locale,
            'title' => (string) $r->title,
            'body' => (string) $r->body,
            'cta_label' => $r->cta_label,
            'cta_href' => $r->cta_href,
            'status' => (string) $r->status,
            'allowed_actions' => $this->machine->allowedActions((string) $r->status),
            'created_at' => (string) $r->created_at,
            'updated_at' => (string) $r->updated_at,
        ];
    }
}
