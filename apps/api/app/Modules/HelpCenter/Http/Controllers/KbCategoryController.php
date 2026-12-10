<?php

namespace App\Modules\HelpCenter\Http\Controllers;

use App\Modules\HelpCenter\Infrastructure\Models\KbCategory;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * HSD-5 · Categorías de la base de conocimiento de la organización. Son las mismas del centro de ayuda (AYU-4): no hay
 * un segundo repositorio. No se borran: se archivan (los artículos conservan su categoría).
 */
final class KbCategoryController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $archived = in_array((string) $request->query('include_archived', 'false'), ['true', '1'], true);
        $rows = KbCategory::query()->when(! $archived, fn ($q) => $q->where('status', 'active'))
            ->when($request->query('q') !== null, fn ($q) => $q->whereRaw('lower(name) LIKE ?', ['%'.mb_strtolower((string) $request->query('q')).'%']))
            ->orderBy('sort_order')->orderBy('name')->get();
        $counts = DB::table('kb_articles')->whereNull('deleted_at')->whereNotNull('kb_category_id')->groupBy('kb_category_id')
            ->selectRaw('kb_category_id, count(*) AS n')->pluck('n', 'kb_category_id');

        return response()->json(['data' => $rows->map(fn (KbCategory $c): array => $this->present($c, (int) ($counts[$c->id] ?? 0)))->values()->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $this->guard($data, null);
        $c = DB::transaction(function () use ($data): KbCategory {
            $c = KbCategory::create($data);
            $this->audit->record('kb_category.created', 'kb_category', $c->id, null, $c->only(array_keys($data)));

            return $c;
        });

        return response()->json(['data' => $this->present($c, 0)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $c = KbCategory::query()->find($id);
        abort_unless($c instanceof KbCategory, 404);
        $data = $request->validate($this->rules(false));
        $this->guard($data, $c);
        DB::transaction(function () use ($c, $data): void {
            $before = $c->only(array_keys($data));
            $c->fill($data)->save();
            $this->audit->record('kb_category.updated', 'kb_category', $c->id, $before, $c->only(array_keys($data)));
        });

        return response()->json(['data' => $this->present($c, DB::table('kb_articles')->where('kb_category_id', $c->id)->whereNull('deleted_at')->count())]);
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $creating): array
    {
        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'parent_id' => ['sometimes', 'nullable', 'uuid'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'status' => ['sometimes', Rule::in(['active', 'archived'])],
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function guard(array $data, ?KbCategory $current): void
    {
        $exclude = $current?->id;
        if (isset($data['name']) && KbCategory::query()->where('name', $data['name'])->when($exclude !== null, fn ($q) => $q->where('id', '!=', $exclude))->exists()) {
            throw new AyniException('duplicate', 409, (string) trans('help.kb_category_taken'));
        }
        if (($data['parent_id'] ?? null) !== null) {
            if ($current !== null && $data['parent_id'] === $current->id) {
                throw ValidationException::withMessages(['parent_id' => [(string) trans('help.category_invalid')]]);
            }
            if (! KbCategory::query()->where('id', $data['parent_id'])->exists()) {
                throw ValidationException::withMessages(['parent_id' => [(string) trans('help.category_invalid')]]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function present(KbCategory $c, int $articles): array
    {
        return [
            'id' => $c->id, 'name' => $c->name, 'description' => $c->description, 'parent_id' => $c->parent_id,
            'sort_order' => $c->sort_order, 'status' => $c->status, 'article_count' => $articles,
        ];
    }
}
