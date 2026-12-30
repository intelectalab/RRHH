<?php

namespace App\Modules\Recruiting\Http\Controllers;

use App\Modules\Recruiting\Application\InterviewScope;
use App\Modules\Recruiting\Application\JobOffers;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\SensitiveFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ENT-4 · ENT-5 · ENT-6 · Ofertas laborales (ME-07) y contratación del candidato. El monto de la oferta y el texto de
 * la carta (que lo contiene) son campos sensibles: sin recruiting.offers.amount.view no viajan; fijarlos exige
 * recruiting.offers.amount.edit.
 */
final class JobOfferController extends InterviewBaseController
{
    public function __construct(
        DataScope $scope,
        InterviewScope $assigned,
        private readonly JobOffers $offers,
        private readonly SensitiveFields $sensitive,
    ) {
        parent::__construct($scope, $assigned);
    }

    /**
     * ENT-4 · Plantillas de oferta activas, para elegirlas al crear la oferta: quien recluta no siempre administra las
     * plantillas de documentos, por eso solo viaja el nombre.
     */
    public function templates(): JsonResponse
    {
        $rows = DB::table('document_templates')->where('kind', 'offer')->where('status', 'active')->whereNull('deleted_at')
            ->orderBy('name')->orderBy('id')->get(['id', 'name']);

        return response()->json(['data' => $rows->map(fn ($r): array => ['id' => (string) $r->id, 'name' => (string) $r->name])->values()->all()]);
    }

    public function index(Request $request): JsonResponse
    {
        $q = DB::table('job_offers as o')->whereNull('o.deleted_at')->select('o.*');
        $this->scope->applyLegalEntity($q, $request, 'recruiting.offers.view', 'o.legal_entity_id');
        foreach (['application_id', 'status'] as $f) {
            if (is_string($v = $request->query($f)) && $v !== '') {
                $q->where('o.'.$f, $v);
            }
        }
        if (is_string($v = $request->query('requisition_id')) && $v !== '') {
            $q->where('o.job_requisition_id', $v);
        }
        if (is_string($term = $request->query('q')) && $term !== '') {
            $q->whereExists(fn ($e) => $e->from('applications as a')->join('candidates as c', 'c.id', '=', 'a.candidate_id')->whereColumn('a.id', 'o.application_id')
                ->where(fn ($w) => $w->where('c.first_names', 'ilike', '%'.$term.'%')->orWhere('c.surnames', 'ilike', '%'.$term.'%')));
        }
        $rows = $q->orderByDesc('o.created_at')->limit(500)->get()->map(fn ($o) => $this->offers->present($o))->values()->all();

        return $this->page($this->sensitive->presentMany('Offer', $rows, $this->permissions($request), 'api'));
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertApplicationInScope($request, $request->input('application_id'), 'recruiting.offers.create');
        $this->assertAmountEditable($request);

        return $this->one($request, $this->offers->create($request->except(['status', 'replaces_offer_id']), $this->userId($request)), 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->inScope($request, $id, 'recruiting.offers.view');

        return $this->one($request, $this->offers->show($id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->inScope($request, $id, 'recruiting.offers.update');
        $this->assertAmountEditable($request);

        return $this->one($request, $this->offers->update($id, $request->except(['status', 'application_id', 'replaces_offer_id'])));
    }

    /** Vista previa del documento final (lleva el sueldo: exige ver el monto). */
    public function preview(Request $request, string $id): JsonResponse
    {
        $this->inScope($request, $id, 'recruiting.offers.view');
        if (! $this->permissions($request)->has('recruiting.offers.amount.view')) {
            throw new AyniException('field_forbidden', 403, (string) trans('interviews.amount_forbidden'));
        }

        return response()->json(['data' => $this->offers->preview($id)]);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'review', 'recruiting.offers.create');
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'submit', 'recruiting.offers.submit');
    }

    public function return(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'return', 'recruiting.offers.approve');
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'approve', 'recruiting.offers.approve');
    }

    public function send(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'send', 'recruiting.offers.send');
    }

    public function withdraw(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, 'withdraw', 'recruiting.offers.withdraw');
    }

    public function revise(Request $request, string $id): JsonResponse
    {
        $this->inScope($request, $id, 'recruiting.offers.create');

        return $this->one($request, $this->offers->revise($id, $this->userId($request)), 201);
    }

    public function hire(Request $request, string $id): JsonResponse
    {
        $this->inScope($request, $id, 'recruiting.applications.hire');

        return $this->one($request, $this->offers->hire($id, $request->only(['document_type', 'document_number', 'contract_type_id']), $this->userId($request), $this->origin($request)));
    }

    private function act(Request $request, string $id, string $action, string $permission): JsonResponse
    {
        $this->inScope($request, $id, $permission);

        return $this->one($request, $this->offers->transition($id, $action, $this->userId($request), $request->only(['reason']), $this->origin($request)));
    }

    private function assertAmountEditable(Request $request): void
    {
        if (($request->has('salary') || $request->has('base_salary')) && ! $this->permissions($request)->has('recruiting.offers.amount.edit')) {
            throw new AyniException('field_forbidden', 403, (string) trans('interviews.amount_forbidden'));
        }
    }

    private function inScope(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('job_offers')->where('job_offers.id', $id)->whereNull('job_offers.deleted_at');
        $this->scope->applyLegalEntity($q, $request, $permission, 'job_offers.legal_entity_id');
        abort_unless($q->exists(), 404);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function one(Request $request, array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->sensitive->present('Offer', $data, $this->permissions($request), 'api')], $status);
    }
}
