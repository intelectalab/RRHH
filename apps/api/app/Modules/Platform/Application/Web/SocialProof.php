<?php

namespace App\Modules\Platform\Application\Web;

use App\Modules\Platform\Application\Console\ConsoleAudit;
use App\Modules\Platform\Domain\Web\WebTestimonialStateMachine;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use App\Shared\Exceptions\AyniException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WEB-13 · Prueba social del sitio: testimonios, logos de clientes y cifras. RN-WEB-12: nada se publica sin el
 * permiso del cliente confirmado en la consola (quién lo confirmó, cuándo y cómo lo autorizó el cliente); si se
 * cambia lo que se publica, el permiso se vuelve a pedir y el elemento deja de mostrarse.
 */
final class SocialProof
{
    /** Campos cuyo cambio exige volver a confirmar el permiso del cliente. */
    private const PUBLISHED_FIELDS = ['kind', 'client_name', 'quote', 'author_name', 'author_role', 'logo_url', 'figure_value', 'figure_label'];

    public function __construct(
        private readonly WebTestimonialStateMachine $machine,
        private readonly WebSiteSettings $settings,
        private readonly ConsoleAudit $audit,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?string $status): array
    {
        $rows = DB::table('web_testimonials')->when($status !== null && $status !== '', fn ($q) => $q->where('status', $status))
            ->orderBy('sort_order')->orderByDesc('created_at')->get();

        return array_values($rows->map(fn ($r): array => $this->present($r))->all());
    }

    /**
     * Lo publicado para el sitio (vacío si la consola apagó la prueba social).
     *
     * @return list<array<string, mixed>>
     */
    public function published(?string $locale): array
    {
        if (! (bool) ($this->settings->section('social_proof')['enabled'] ?? false)) {
            return [];
        }
        $rows = DB::table('web_testimonials')->where('status', 'published')->where('permission_confirmed', true)
            ->when($locale !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('locale')->orWhere('locale', $locale)))
            ->orderBy('sort_order')->limit(50)->get();

        return array_values($rows->map(fn ($r): array => [
            'id' => (string) $r->id, 'kind' => (string) $r->kind, 'client_name' => (string) $r->client_name, 'quote' => $r->quote,
            'author_name' => $r->author_name, 'author_role' => $r->author_role, 'logo_url' => $r->logo_url,
            'figure_value' => $r->figure_value, 'figure_label' => $r->figure_label,
        ])->all());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(array $data, PlatformUser $actor): array
    {
        $id = (string) Str::uuid();
        $values = $this->columns($data);
        DB::transaction(function () use ($id, $values, $actor): void {
            DB::table('web_testimonials')->insert(['id' => $id] + $values);
            $this->audit->record('web_testimonial.created', $actor, 'web_testimonial', $id, null, $values);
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
        $changes = $this->columns($data);
        $touchesPublished = false;
        foreach (self::PUBLISHED_FIELDS as $field) {
            if (array_key_exists($field, $changes) && $changes[$field] !== $row->{$field}) {
                $touchesPublished = true;
            }
        }
        if ($touchesPublished && (bool) $row->permission_confirmed) {
            $changes += ['permission_confirmed' => false, 'permission_confirmed_at' => null, 'permission_confirmed_by_platform_user_id' => null];
            if ($row->status === 'published') {
                $changes['status'] = 'draft';
            }
        }
        DB::transaction(function () use ($row, $changes, $actor): void {
            DB::table('web_testimonials')->where('id', $row->id)->update($changes);
            $this->audit->record('web_testimonial.updated', $actor, 'web_testimonial', (string) $row->id, array_intersect_key((array) $row, $changes), $changes);
        });

        return $this->show((string) $row->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function confirmPermission(string $id, string $note, PlatformUser $actor): array
    {
        $row = $this->find($id);
        if ($row->status === 'archived') {
            throw new AyniException('testimonial_archived', 409, (string) trans('platform.web.testimonial_archived'));
        }
        DB::transaction(function () use ($row, $note, $actor): void {
            DB::table('web_testimonials')->where('id', $row->id)->update([
                'permission_confirmed' => true, 'permission_note' => $note, 'permission_confirmed_at' => now(),
                'permission_confirmed_by_platform_user_id' => $actor->id,
            ]);
            $this->audit->record('web_testimonial.permission_confirmed', $actor, 'web_testimonial', (string) $row->id,
                ['permission_confirmed' => (bool) $row->permission_confirmed], ['permission_confirmed' => true, 'permission_note' => $note]);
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
        if ($action === WebTestimonialStateMachine::PUBLISH && ! (bool) $row->permission_confirmed) {
            throw new AyniException('permission_required', 409, (string) trans('platform.web.testimonial_permission_required'));
        }
        DB::transaction(function () use ($row, $next, $action, $actor): void {
            DB::table('web_testimonials')->where('id', $row->id)->update(['status' => $next]);
            $this->audit->record('web_testimonial.'.$action, $actor, 'web_testimonial', (string) $row->id, ['status' => $row->status], ['status' => $next]);
        });

        return $this->show((string) $row->id);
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
    private function columns(array $data): array
    {
        $out = [];
        foreach ([...self::PUBLISHED_FIELDS, 'locale', 'sort_order'] as $field) {
            if (array_key_exists($field, $data)) {
                $out[$field] = $data[$field];
            }
        }

        return $out;
    }

    private function find(string $id): \stdClass
    {
        $row = Str::isUuid($id) ? DB::table('web_testimonials')->where('id', $id)->first() : null;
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
        $actions = $this->machine->allowedActions((string) $r->status);
        if (! (bool) $r->permission_confirmed) {
            $actions = array_values(array_diff($actions, [WebTestimonialStateMachine::PUBLISH]));
        }

        return [
            'id' => (string) $r->id, 'kind' => (string) $r->kind, 'client_name' => (string) $r->client_name, 'quote' => $r->quote,
            'author_name' => $r->author_name, 'author_role' => $r->author_role, 'logo_url' => $r->logo_url,
            'figure_value' => $r->figure_value, 'figure_label' => $r->figure_label, 'locale' => $r->locale,
            'permission_confirmed' => (bool) $r->permission_confirmed, 'permission_note' => $r->permission_note,
            'permission_confirmed_at' => $r->permission_confirmed_at,
            'status' => (string) $r->status, 'sort_order' => (int) $r->sort_order, 'allowed_actions' => $actions,
            'created_at' => (string) $r->created_at, 'updated_at' => (string) $r->updated_at,
        ];
    }
}
