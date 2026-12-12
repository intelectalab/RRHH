<?php

namespace App\Modules\Reports\Application\Sources;

/**
 * RPT-2 · Fuente «Postulaciones»: candidato, vacante, etapa y estado. Sin datos de contacto ni pretensión salarial;
 * se acota por las empresas del alcance del usuario.
 */
final class ApplicationsSource extends ReportSource
{
    public function key(): string
    {
        return 'applications';
    }

    public function module(): string
    {
        return 'recruiting';
    }

    public function permission(): string
    {
        return 'recruiting.applications.view';
    }

    protected function columns(): array
    {
        return [
            'candidate' => ['text', "concat_ws(' ', ca.first_names, ca.surnames)", null],
            'candidate_source' => ['text', 'ca.source', null],
            'requisition_code' => ['text', 'jr.code', null],
            'requisition_title' => ['text', 'jr.title', null],
            'legal_entity' => ['text', 'le.legal_name', null],
            'stage' => ['text', 'ps.name', null],
            'status' => ['text', 'ap.status', null],
            'applied_on' => ['date', 'ap.applied_at::date', null],
            'score' => ['number', 'ap.score', null],
        ];
    }

    protected function from(): string
    {
        return 'applications ap JOIN candidates ca ON ca.id = ap.candidate_id JOIN job_requisitions jr ON jr.id = ap.job_requisition_id
            LEFT JOIN legal_entities le ON le.id = jr.legal_entity_id LEFT JOIN pipeline_stages ps ON ps.id = ap.pipeline_stage_id';
    }

    protected function baseWhere(): string
    {
        return 'ap.deleted_at IS NULL AND jr.deleted_at IS NULL';
    }

    protected function legalEntityColumn(): string
    {
        return 'jr.legal_entity_id';
    }
}
