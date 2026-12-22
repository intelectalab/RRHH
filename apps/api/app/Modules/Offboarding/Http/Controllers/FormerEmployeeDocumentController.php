<?php

namespace App\Modules\Offboarding\Http\Controllers;

use App\Shared\Exceptions\AyniException;
use App\Shared\Files\FileService;
use App\Shared\Identity\FormerEmployeeAccess;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * OFF-4 · Portal del ex colaborador: sus boletas publicadas y sus documentos de cese (certificado de trabajo, carta
 * de liberación de CTS, constancia de cese, liquidación), solo de sus propias relaciones y mientras dure el plazo
 * (offboarding.acceso_ex_colaborador_dias). Un colaborador activo también ve los suyos aquí.
 */
final class FormerEmployeeDocumentController
{
    public function __construct(private readonly FormerEmployeeAccess $access, private readonly FileService $files) {}

    public function index(Request $request): JsonResponse
    {
        [$userId, $person] = $this->viewer($request);
        $docs = $this->documents($person);

        return response()->json(['data' => array_map(fn (array $d): array => array_diff_key($d, ['file_id' => true]), $docs),
            'meta' => ['access_until' => $this->access->accessUntil($userId)]]);
    }

    public function file(Request $request, string $id): Response
    {
        [$userId, $person] = $this->viewer($request);
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $doc = collect($this->documents($person))->firstWhere('id', $id);
        abort_unless(is_array($doc) && $doc['file_id'] !== null, 404);
        $file = $this->files->contentsForDownload((string) $doc['file_id'], TenancyScope::requireTenant(), $userId);

        return response($file['contents'], 200, ['Content-Type' => $file['mime'], 'Content-Disposition' => 'attachment; filename="'.addslashes($file['name']).'"']);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function viewer(Request $request): array
    {
        $user = $request->user();
        if ($user === null) {
            throw new AyniException('unauthenticated', 401);
        }
        $userId = (string) $user->getAuthIdentifier();
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        abort_unless($person !== null, 404);
        $until = $this->access->accessUntil($userId);
        if ($until !== null && $until < LocalDate::string()) {
            throw new AyniException('former_employee', 403, (string) trans('identity.former_employee_only'));
        }

        return [$userId, (string) $person];
    }

    /**
     * @return list<array{id: string, kind: string, title: string, issued_at: string|null, employment_id: string, file_id: string|null}>
     */
    private function documents(string $personId): array
    {
        $employments = DB::table('employments')->where('person_id', $personId)->whereNull('deleted_at')->pluck('id')->all();
        $out = [];
        $payslips = DB::table('payslips as s')->join('payroll_periods as p', 'p.id', '=', 's.payroll_period_id')->whereIn('s.employment_id', $employments)
            ->whereNotNull('s.published_at')->whereIn('s.status', ['published', 'viewed', 'acknowledged'])->orderByDesc('s.published_at')
            ->get(['s.id', 's.kind', 's.number', 's.published_at', 's.employment_id', 's.file_id', 's.document_id', 'p.period_year', 'p.period_number']);
        foreach ($payslips as $s) {
            $out[] = ['id' => (string) $s->id, 'kind' => 'payslip', 'title' => (string) trans('offboarding.former.payslip', ['number' => $s->number, 'period' => sprintf('%04d-%02d', $s->period_year, $s->period_number)]),
                'issued_at' => $s->published_at === null ? null : CarbonImmutable::parse((string) $s->published_at)->toIso8601String(),
                'employment_id' => (string) $s->employment_id, 'file_id' => $s->file_id !== null ? (string) $s->file_id : $this->documentFile($s->document_id)];
        }
        $termination = DB::table('termination_documents')->whereIn('employment_id', $employments)
            ->where(fn ($q) => $q->where('status', 'signed')->orWhereNotNull('delivered_at')->orWhere('status', 'generated'))->orderBy('created_at')
            ->get(['id', 'kind', 'title', 'created_at', 'employment_id', 'document_id']);
        foreach ($termination as $d) {
            $out[] = ['id' => (string) $d->id, 'kind' => (string) $d->kind, 'title' => (string) $d->title,
                'issued_at' => $d->created_at === null ? null : CarbonImmutable::parse((string) $d->created_at)->toIso8601String(),
                'employment_id' => (string) $d->employment_id, 'file_id' => $this->documentFile($d->document_id)];
        }

        return $out;
    }

    private function documentFile(mixed $documentId): ?string
    {
        if ($documentId === null) {
            return null;
        }
        $file = DB::table('documents as d')->join('document_versions as v', 'v.id', '=', 'd.current_version_id')->where('d.id', $documentId)->whereNull('d.deleted_at')->value('v.stored_file_id');

        return $file === null ? null : (string) $file;
    }
}
