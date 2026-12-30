<?php

namespace App\Modules\Recruiting\Http\Controllers;

use App\Modules\Recruiting\Application\Interviews;
use App\Modules\Recruiting\Application\InterviewScope;
use App\Modules\Recruiting\Application\Scorecards;
use App\Shared\Permissions\DataScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ENT-1 · ENT-3 · Agenda de entrevistas, evaluaciones de los entrevistadores y su consolidación.
 */
final class InterviewController extends InterviewBaseController
{
    public function __construct(
        DataScope $scope,
        InterviewScope $assigned,
        private readonly Interviews $interviews,
        private readonly Scorecards $scorecards,
    ) {
        parent::__construct($scope, $assigned);
    }

    /**
     * ENT-1 · Quién puede entrevistar: usuarios activos de la organización. Quien agenda no siempre administra usuarios,
     * por eso solo viajan el nombre y el código de colaborador (para distinguir a dos personas con el mismo nombre).
     */
    public function interviewers(Request $request): JsonResponse
    {
        $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $term = trim((string) $request->query('q', ''));
        $rows = DB::table('users as u')->where('u.status', 'active')->where('u.is_service_account', false)->whereNull('u.deleted_at')
            ->when($term !== '', fn ($q) => $q->where('u.display_name', 'ilike', '%'.addcslashes($term, '%_\\').'%'))
            ->select(['u.id', 'u.display_name'])
            ->selectSub(DB::table('employments as e')->whereColumn('e.person_id', 'u.person_id')->whereNull('e.deleted_at')
                ->orderByDesc('e.created_at')->limit(1)->select('e.employee_code'), 'employee_code')
            ->orderBy('u.display_name')->orderBy('u.id')->limit(10)->get();

        return response()->json(['data' => $rows->map(fn ($u): array => ['id' => (string) $u->id, 'name' => (string) $u->display_name, 'employee_code' => $u->employee_code])->values()->all()]);
    }

    public function index(Request $request): JsonResponse
    {
        $q = $this->interviewQuery($request, 'recruiting.interviews.view');
        foreach (['application_id', 'status', 'kind'] as $f) {
            if (is_string($v = $request->query($f)) && $v !== '') {
                $q->where('i.'.$f, $v);
            }
        }
        if (is_string($v = $request->query('requisition_id')) && $v !== '') {
            $q->where('j.id', $v);
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (is_string($v = $request->query($k)) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1) {
                $q->where('i.scheduled_start', $op, $k === 'to' ? CarbonImmutable::parse($v)->endOfDay() : CarbonImmutable::parse($v)->startOfDay());
            }
        }
        if ($request->query('mine') === 'true') {
            $q->whereExists(fn ($e) => $e->from('interview_participants as p')->whereColumn('p.interview_id', 'i.id')->where('p.user_id', $this->userId($request)));
        }
        if (is_string($term = $request->query('q')) && $term !== '') {
            $q->whereExists(fn ($e) => $e->from('candidates as c')->whereColumn('c.id', 'a.candidate_id')
                ->where(fn ($w) => $w->where('c.first_names', 'ilike', '%'.$term.'%')->orWhere('c.surnames', 'ilike', '%'.$term.'%')));
        }

        return $this->page($q->orderBy('i.scheduled_start')->limit(500)->get()->map(fn ($r) => $this->interviews->present($r))->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertApplicationInScope($request, $request->input('application_id'), 'recruiting.interviews.create');

        return response()->json(['data' => $this->interviews->schedule($request->all(), $this->userId($request), $this->origin($request))], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->assertInterviewInScope($request, $id, 'recruiting.interviews.view');

        return response()->json(['data' => $this->interviews->show($id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->assertInterviewInScope($request, $id, 'recruiting.interviews.update');

        return response()->json(['data' => $this->interviews->reschedule($id, $request->except(['status', 'application_id']), $this->userId($request), $this->origin($request))]);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'complete', 'recruiting.interviews.complete');
    }

    public function noShow(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'no_show', 'recruiting.interviews.complete');
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'cancel', 'recruiting.interviews.cancel');
    }

    public function consolidation(Request $request, string $id): JsonResponse
    {
        $this->assertInterviewInScope($request, $id, 'recruiting.interviews.view');

        return response()->json(['data' => $this->scorecards->consolidation($id, $this->userId($request))]);
    }

    /** Evaluaciones de una entrevista (?interview_id=) o del alcance (RN-ENT-01 aplica a cada entrevistador). */
    public function scorecards(Request $request): JsonResponse
    {
        $interviewId = $request->query('interview_id');
        if (is_string($interviewId) && $interviewId !== '') {
            $this->assertInterviewInScope($request, $interviewId, 'recruiting.scorecards.view');
            $r = $this->scorecards->forInterview($interviewId, $this->userId($request));

            return response()->json(['data' => $r['data'], 'meta' => ['total' => count($r['data']), 'page' => 1, 'per_page' => max(1, count($r['data'])),
                'next_cursor' => null, 'hidden_until_submitted' => $r['hidden']]]);
        }
        $ids = $this->interviewQuery($request, 'recruiting.scorecards.view')->pluck('i.id');
        $rows = DB::table('interview_scorecards')->whereIn('interview_id', $ids)->whereNotNull('submitted_at')->orderByDesc('submitted_at')->limit(500)->get()
            ->filter(fn ($s) => ! $this->scorecards->mustWait((string) $s->interview_id, $this->userId($request)) || (string) $s->interviewer_user_id === $this->userId($request))
            ->map(fn ($s) => $this->scorecards->present($s))->values()->all();

        return $this->page($rows);
    }

    public function scorecard(Request $request, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $s = DB::table('interview_scorecards')->where('id', $id)->first();
        abort_if($s === null, 404);
        $this->assertInterviewInScope($request, (string) $s->interview_id, 'recruiting.scorecards.view');
        // RN-ENT-01: un entrevistador que aún no envió la suya no ve la de otro.
        abort_if((string) $s->interviewer_user_id !== $this->userId($request) && $this->scorecards->mustWait((string) $s->interview_id, $this->userId($request)), 404);

        return response()->json(['data' => $this->scorecards->present($s)]);
    }

    public function submitScorecard(Request $request): JsonResponse
    {
        $interviewId = $request->input('interview_id');
        abort_unless(is_string($interviewId) && preg_match('/^[0-9a-f-]{36}$/i', $interviewId) === 1, 422);
        $this->assertInterviewInScope($request, $interviewId, 'recruiting.scorecards.create');

        return response()->json(['data' => $this->scorecards->submit($request->all(), $this->userId($request))], 201);
    }

    private function act(Request $request, string $id, string $action, string $permission): JsonResponse
    {
        $this->assertInterviewInScope($request, $id, $permission);
        $reason = $request->input('reason');

        return response()->json(['data' => $this->interviews->transition($id, $action, $this->userId($request), is_string($reason) ? $reason : null)]);
    }
}
