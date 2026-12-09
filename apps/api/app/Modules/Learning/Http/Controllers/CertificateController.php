<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Modules\Learning\Application\Certificates;
use App\Modules\Learning\Application\LearningAccess;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * LMS-4 · Certificados: listado del alcance, registro de externos, revocación, descarga, mis certificados y
 * verificación pública por código (RN-LMS-09; la organización sale del host).
 */
final class CertificateController
{
    public function __construct(
        private readonly Certificates $certificates,
        private readonly LearningAccess $access,
        private readonly ModuleGate $modules,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['filter' => ['sometimes', 'array'], 'filter.status' => ['sometimes', 'in:valid,expiring,expired,revoked'],
            'filter.employment_id' => ['sometimes', 'uuid'], 'q' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $term = trim((string) ($input['q'] ?? ''));
        $q = DB::table('certificates as c')
            ->when(isset($input['filter']['employment_id']), fn ($w) => $w->where('c.employment_id', $input['filter']['employment_id']))
            ->when($term !== '', fn ($w) => $w->where(fn ($x) => $x->where('c.title', 'ilike', '%'.$term.'%')->orWhere('c.verification_code', 'ilike', '%'.$term.'%')));
        $this->access->restrict($q, $this->access->userId($request), 'learning.enrollments.view', 'c.employment_id');
        $rows = $q->orderByDesc('c.issued_on')->limit(500)->pluck('c.id')->map(fn ($id): array => $this->certificates->view((string) $id));
        if (isset($input['filter']['status'])) {
            $rows = $rows->filter(fn (array $c): bool => $c['status'] === $input['filter']['status']);
        }
        $rows = $rows->values()->all();

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows)]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'employment_id' => ['required', 'uuid'], 'title' => ['required', 'string', 'max:200'], 'issued_on' => ['required', 'date_format:Y-m-d'],
            'expires_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'issuer_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'stored_file_id' => ['sometimes', 'nullable', 'uuid'], 'course_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        abort_unless($this->access->reaches($this->access->userId($request), 'learning.certificates.issue', (string) $input['employment_id']), 404);
        $id = $this->certificates->registerExternal($input);

        return response()->json(['data' => $this->certificates->view($id)], 201);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $this->find($request, $id, 'learning.certificates.issue');
        $input = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->certificates->revoke($id, (string) $input['reason']);

        return response()->json(['data' => $this->certificates->view($id)]);
    }

    public function file(Request $request, string $id): Response
    {
        $this->find($request, $id, 'learning.enrollments.view');

        return $this->download($id, $this->access->userId($request));
    }

    public function mine(Request $request): JsonResponse
    {
        $own = $this->access->ownEmployments($this->access->userId($request));
        $rows = DB::table('certificates')->whereIn('employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own)
            ->orderByDesc('issued_on')->pluck('id')->map(fn ($id): array => $this->certificates->view((string) $id))->values()->all();

        return response()->json(['data' => $rows]);
    }

    public function myFile(Request $request, string $id): Response
    {
        $c = $this->certificates->row($id);
        $user = $this->access->userId($request);
        abort_unless(in_array((string) $c->employment_id, $this->access->ownEmployments($user), true), 404);

        return $this->download($id, $user);
    }

    public function verify(string $code): JsonResponse
    {
        abort_if(TenancyScope::current() === null || ! $this->modules->isEnabled('learning'), 404);
        abort_unless(preg_match('/^[A-Za-z0-9-]{4,40}$/', $code) === 1, 404);
        $result = $this->certificates->verify($code);
        abort_unless($result !== null, 404);

        return response()->json(['data' => $result]);
    }

    private function find(Request $request, string $id, string $permission): \stdClass
    {
        $c = $this->certificates->row($id);
        abort_unless($this->access->reaches($this->access->userId($request), $permission, (string) $c->employment_id), 404);

        return $c;
    }

    private function download(string $id, string $user): Response
    {
        try {
            $file = $this->certificates->file($id, $user);
        } catch (AyniException $e) {
            abort(404);
        }

        return response($file['contents'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.$file['name'].'"']);
    }
}
