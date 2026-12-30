'use client'

import { useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn } from '@/ui/components/DataTable'
import { Modal } from '@/ui/components/Modal'
import { EmptyState } from '@/ui/components/States'
import { ReasonModal } from './ReasonModal'
import { ASSIGNEE_KINDS, MILESTONES, TASK_KINDS, templateTasksBody, type OnboardingTemplate, type TemplateTask } from './onboarding'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type Option = { id: string; name: string }
type Preview = { title: string; due_on: string; assignee_kind: string; assignee_name?: string | null }

/**
 * Pestaña Plantillas (ONB-3): plantillas por empresa, sede, unidad y puesto con tareas por hito del ingreso,
 * responsable y tipo. Solo un borrador se edita; una activa se cambia con una versión nueva. «Probar» muestra las
 * fechas y responsables que tendría un ingreso de ejemplo (lo calcula la API).
 */
export function TemplatesTab({ toast }: { toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const [reloadKey, setReloadKey] = useState(0)
  const [editing, setEditing] = useState<OnboardingTemplate | 'new' | null>(null)
  const [preview, setPreview] = useState<OnboardingTemplate | null>(null)

  async function act(row: OnboardingTemplate, action: string) {
    try {
      const r = await api.post<{ data: OnboardingTemplate }>(`/onboarding-templates/${row.id}/${action}`)
      setReloadKey((k) => k + 1)
      toast(t(`onb.tpl_done_${action}`))
      if (action === 'new-version') setEditing(r.data)
    } catch (err) {
      toast(formErrors(err, t).general ?? t('common.error_generic'), 'error')
    }
  }

  const columns: Array<TableColumn<OnboardingTemplate>> = [
    { key: 'name', label: t('onb.tpl_name'), hideable: false, render: (r) => <b>{r.name}</b> },
    { key: 'version', label: t('onb.tpl_version'), render: (r) => `v${r.version}` },
    { key: 'default', label: t('onb.tpl_default'), render: (r) => (r.is_default ? t('onb.yes') : '') },
    { key: 'tasks', label: t('onb.tpl_tasks'), render: (r) => r.tasks_count },
    { key: 'status', label: t('onb.status'), render: (r) => <span className={`st ${r.status === 'active' ? 'ok' : 'ne'}`}>{t(`onb.tpl_status_${r.status}`)}</span> },
  ]

  return (
    <>
      <DataTable<OnboardingTemplate>
        resource="onboarding-templates"
        endpoint="/onboarding-templates"
        defaultSort="name"
        searchLabel={t('onb.tpl_search')}
        reloadKey={reloadKey}
        rowKey={(r) => r.id}
        columns={columns}
        toolbar={can('onboarding.templates.create') ? () => <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>{t('onb.tpl_new')}</button> : undefined}
        empty={<EmptyState title={t('onb.tpl_empty_title')} text={t('onb.tpl_empty_text')} />}
        rowActions={(r) => (
          <span className="d-inline-flex gap-1">
            {r.status === 'draft' && can('onboarding.templates.update') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void api.get<{ data: OnboardingTemplate }>(`/onboarding-templates/${r.id}`).then((x) => setEditing(x.data))}>{t('onb.tpl_edit')}</button>}
            <button type="button" className="btn btn-ter btn-sm" onClick={() => setPreview(r)}>{t('onb.tpl_try')}</button>
            {r.allowed_actions.includes('publish') && can('onboarding.templates.publish') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(r, 'publish')}>{t('onb.tpl_publish')}</button>}
            {r.allowed_actions.includes('new_version') && can('onboarding.templates.create') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(r, 'new-version')}>{t('onb.tpl_new_version')}</button>}
            {r.allowed_actions.includes('retire') && can('onboarding.templates.retire') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(r, 'retire')}>{t('onb.tpl_retire')}</button>}
          </span>
        )}
      />
      {editing && <TemplateEditor template={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); setReloadKey((k) => k + 1); toast(t('onb.tpl_saved')) }} toast={toast} />}
      {preview && <PreviewModal template={preview} onClose={() => setPreview(null)} />}
    </>
  )
}

function TemplateEditor({ template, onClose, onSaved, toast }: { template: OnboardingTemplate | null; onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const [entities, setEntities] = useState<Option[]>([])
  const [roles, setRoles] = useState<Option[]>([])
  const [name, setName] = useState(template?.name ?? '')
  const [entity, setEntity] = useState(template?.legal_entity_id ?? '')
  const [isDefault, setIsDefault] = useState(template?.is_default ?? false)
  const [probationForm, setProbationForm] = useState(template?.probation_review_template_id ?? '')
  const [forms, setForms] = useState<Option[]>([])
  const [tasks, setTasks] = useState<TemplateTask[]>(template?.tasks ?? [])
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [needsReason, setNeedsReason] = useState(false)

  useEffect(() => {
    void api.get<{ data: { legal_entities: Option[] } }>('/employment-options').then((r) => setEntities(r.data.legal_entities)).catch(loadFailed(() => setEntities([])))
    void api.get<{ data: Option[] }>('/roles?per_page=100').then((r) => setRoles(r.data)).catch(loadFailed(() => setRoles([])))
    // ONB-6 · Formularios de evaluación publicados (DES-2) para la evaluación del periodo de prueba.
    void api.get<{ data: Array<Option & { status: string }> }>('/review-templates').then((r) => setForms(r.data.filter((x) => x.status === 'published'))).catch(loadFailed(() => setForms([])))
  }, [])

  async function save(reason?: string) {
    setErrors({})
    const body: Record<string, unknown> = { name: name.trim(), legal_entity_id: entity || null, is_default: isDefault, probation_review_template_id: probationForm || null, tasks: templateTasksBody(tasks) }
    if (reason) body.compliance_removal_reason = reason
    try {
      if (template) await api.request(`/onboarding-templates/${template.id}`, 'PATCH', body)
      else await api.post('/onboarding-templates', body)
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      if (fields.compliance_removal_reason) { setNeedsReason(true); return }
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }
  const submit = (e: FormEvent<HTMLFormElement>) => { e.preventDefault(); void save() }
  const update = (i: number, patch: Partial<TemplateTask>) => setTasks((rows) => rows.map((r, j) => (j === i ? { ...r, ...patch } : r)))
  const blank: TemplateTask = { title: '', milestone: 'day_1', assignee_kind: 'hr', task_kind: 'task', is_required: true, weight: 1 }

  return (
    <Modal title={t(template ? 'onb.tpl_edit' : 'onb.tpl_new')} size="l" onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="onb-tpl" className="btn btn-primary">{t('common.save')}</button>
    </>}>
      <form id="onb-tpl" onSubmit={submit} noValidate>
        <div className="row g-2">
          <div className="col-sm-6 mb-3">
            <label className="form-label" htmlFor="tpl-name">{t('onb.tpl_name')} *</label>
            <input id="tpl-name" className={`form-control${errors.name ? ' is-invalid' : ''}`} value={name} onChange={(e) => setName(e.target.value)} />
            {errors.name && <div className="invalid-feedback" role="alert">{errors.name}</div>}
          </div>
          <div className="col-sm-4 mb-3">
            <label className="form-label" htmlFor="tpl-entity">{t('onb.entity')}</label>
            <select id="tpl-entity" className="form-select" value={entity} onChange={(e) => setEntity(e.target.value)}>
              <option value="">{t('onb.all_entities')}</option>
              {entities.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
            </select>
          </div>
          <div className="col-sm-2 mb-3 d-flex align-items-end">
            <div className="form-check">
              <input id="tpl-default" type="checkbox" className="form-check-input" checked={isDefault} onChange={(e) => setIsDefault(e.target.checked)} />
              <label className="form-check-label" htmlFor="tpl-default">{t('onb.tpl_default')}</label>
            </div>
          </div>
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="tpl-probation">{t('onb.tpl_probation_form')}</label>
          <select id="tpl-probation" className="form-select" value={probationForm} onChange={(e) => setProbationForm(e.target.value)} aria-describedby="tpl-probation-help">
            <option value="">{t('onb.tpl_probation_none')}</option>
            {forms.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
          </select>
          <div id="tpl-probation-help" className="form-text">{t('onb.tpl_probation_help')}</div>
        </div>
        <p className="text-muted small">{t('onb.tpl_help')}</p>
        <table className="table table-sm">
          <thead><tr><th>{t('onb.task')}</th><th>{t('onb.tpl_milestone')}</th><th>{t('onb.assignee')}</th><th>{t('onb.tpl_kind')}</th><th>{t('onb.tpl_required')}</th><th /></tr></thead>
          <tbody>
            {tasks.map((task, i) => (
              <tr key={i}>
                <td>
                  <input aria-label={t('onb.task')} className={`form-control form-control-sm${errors[`tasks.${i}.title`] ? ' is-invalid' : ''}`} value={task.title} disabled={task.is_compliance} onChange={(e) => update(i, { title: e.target.value })} />
                  {task.is_compliance && <small className="st in">{t('onb.compliance')}</small>}
                </td>
                <td>
                  <select aria-label={t('onb.tpl_milestone')} className="form-select form-select-sm" value={task.milestone} onChange={(e) => update(i, { milestone: e.target.value as TemplateTask['milestone'] })}>
                    {MILESTONES.map((m) => <option key={m} value={m}>{t(`onb.milestone_${m}`)}</option>)}
                  </select>
                </td>
                <td>
                  <select aria-label={t('onb.assignee')} className="form-select form-select-sm" value={task.assignee_kind} onChange={(e) => update(i, { assignee_kind: e.target.value as TemplateTask['assignee_kind'] })}>
                    {ASSIGNEE_KINDS.filter((k) => k !== 'user').map((k) => <option key={k} value={k}>{t(`onb.assignee_${k}`)}</option>)}
                  </select>
                  {(task.assignee_kind === 'it' || task.assignee_kind === 'role') && (
                    <select aria-label={t('onb.tpl_role')} className={`form-select form-select-sm mt-1${errors[`tasks.${i}.assignee_role_id`] ? ' is-invalid' : ''}`} value={task.assignee_role_id ?? ''} onChange={(e) => update(i, { assignee_role_id: e.target.value })}>
                      <option value="">{t('onb.tpl_role')}</option>
                      {roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                    </select>
                  )}
                </td>
                <td>
                  <select aria-label={t('onb.tpl_kind')} className="form-select form-select-sm" value={task.task_kind} onChange={(e) => update(i, { task_kind: e.target.value as TemplateTask['task_kind'] })}>
                    {TASK_KINDS.map((k) => <option key={k} value={k}>{t(`onb.kind_${k}`)}</option>)}
                  </select>
                </td>
                <td><input type="checkbox" className="form-check-input" aria-label={t('onb.tpl_required')} checked={task.is_required} onChange={(e) => update(i, { is_required: e.target.checked })} /></td>
                <td><button type="button" className="btn btn-ter btn-sm" onClick={() => setTasks((rows) => rows.filter((_, j) => j !== i))}>{t('onb.remove')}</button></td>
              </tr>
            ))}
          </tbody>
        </table>
        <button type="button" className="btn btn-sec btn-sm" onClick={() => setTasks((rows) => [...rows, { ...blank }])}>{t('onb.tpl_add_task')}</button>
      </form>
      {needsReason && <ReasonModal title={t('onb.tpl_compliance_reason')} onClose={() => setNeedsReason(false)} onSubmit={async (reason) => { setNeedsReason(false); await save(reason) }} />}
    </Modal>
  )
}

function PreviewModal({ template, onClose }: { template: OnboardingTemplate; onClose: () => void }) {
  const { t, locale } = useT()
  const [date, setDate] = useState('')
  const [rows, setRows] = useState<Preview[] | null>(null)
  useEffect(() => {
    if (date === '') return
    void api.post<{ data: { tasks: Preview[] } }>(`/onboarding-templates/${template.id}/preview`, { hire_date: date }).then((r) => setRows(r.data.tasks)).catch(() => setRows([]))
  }, [date, template.id])

  return (
    <Modal title={t('onb.tpl_try_title', { name: template.name })} onClose={onClose} footer={<button type="button" className="btn btn-sec" onClick={onClose}>{t('common.close')}</button>}>
      <label className="form-label" htmlFor="tpl-try-date">{t('onb.tpl_try_date')}</label>
      <input id="tpl-try-date" type="date" className="form-control mb-3" value={date} onChange={(e) => setDate(e.target.value)} />
      {rows && (
        <ul className="list-unstyled">
          {rows.map((r, i) => <li key={i}>{formatDate(locale, r.due_on)} · {r.title} · {r.assignee_name ?? t(`onb.assignee_${r.assignee_kind}`)}</li>)}
        </ul>
      )}
    </Modal>
  )
}
