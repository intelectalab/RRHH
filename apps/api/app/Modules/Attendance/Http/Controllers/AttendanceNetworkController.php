<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Domain\Cidr;
use App\Modules\Attendance\Infrastructure\Models\AttendanceAllowedNetwork;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ASI-2 · Redes permitidas para la marcación web (esquema AttendanceNetwork), por empresa o sede.
 * Desactivar una red es editar is_active (no es una máquina de estados).
 */
final class AttendanceNetworkController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $term = trim((string) $request->query('q', ''));
        $rows = AttendanceAllowedNetwork::query()
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'ilike', '%'.$term.'%')->orWhere('cidr', 'ilike', '%'.$term.'%')))
            ->orderBy('name')->get();

        return response()->json(['data' => $rows->map(fn (AttendanceAllowedNetwork $n): array => $this->view($n))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->validated($request, true);
        $network = new AttendanceAllowedNetwork;
        $network->fill($input + ['is_active' => true])->save();
        $this->audit->record('attendance.network.created', 'attendance_allowed_network', (string) $network->id, null, $this->view($network));

        return response()->json(['data' => $this->view($network->refresh())], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->view($this->find($id))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $network = $this->find($id);
        $input = $this->validated($request, false);
        $before = $this->view($network);
        $network->fill($input)->save();
        $this->audit->record('attendance.network.updated', 'attendance_allowed_network', (string) $network->id, $before, $this->view($network));

        return response()->json(['data' => $this->view($network->refresh())]);
    }

    private function find(string $id): AttendanceAllowedNetwork
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $network = AttendanceAllowedNetwork::query()->whereKey($id)->first();
        abort_unless($network instanceof AttendanceAllowedNetwork, 404);

        return $network;
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $input = $request->validate([
            'name' => [$req, 'string', 'max:120'],
            'cidr' => [$req, 'string', 'max:64'],
            'legal_entity_id' => ['sometimes', 'nullable', 'uuid'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($input['cidr']) && ! Cidr::valid((string) $input['cidr'])) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.networks.invalid_cidr'));
        }
        if (isset($input['legal_entity_id']) && ! DB::table('legal_entities')->where('id', $input['legal_entity_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.networks.scope_unknown'));
        }
        if (isset($input['site_id']) && ! DB::table('sites')->where('id', $input['site_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.networks.scope_unknown'));
        }

        return $input;
    }

    /**
     * @return array<string, mixed>
     */
    private function view(AttendanceAllowedNetwork $n): array
    {
        return [
            'id' => (string) $n->id,
            'name' => $n->name,
            'cidr' => $n->cidr,
            'legal_entity_id' => $n->legal_entity_id,
            'site_id' => $n->site_id,
            'is_active' => (bool) $n->is_active,
            'created_at' => $n->created_at === null ? null : CarbonImmutable::parse($n->created_at)->toIso8601String(),
            'updated_at' => $n->updated_at === null ? null : CarbonImmutable::parse($n->updated_at)->toIso8601String(),
        ];
    }
}
