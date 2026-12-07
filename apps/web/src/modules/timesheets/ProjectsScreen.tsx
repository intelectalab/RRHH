'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn, type TableFilter } from '@/ui/components/DataTable'
import { Modal } from '@/ui/components/Modal'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { PROJECT_ACTIONS, PROJECT_STATUSES, PROJECT_TONE, projectBody, type Project, type ProjectForm } from './projects'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type EmploymentOption = { id: string; person_name?: string | null; employee_code: string }
type Option = { id: string; name: string }

/**
 * Tiempo → Proyectos (TSH-1). Proyectos con cliente, centro de costo, responsable, fechas, tareas y miembros que
 * pueden imputar tiempo; facturables o internos. Activar, pausar y cerrar son acciones: uno cerrado no admite
 * imputaciones nuevas. El alcance y las reglas los aplica el servidor.
 */
export function ProjectsScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [reloadKey, setReloadKey] = useState(0)
  const [editing, setEditing] = useState<Project | 'new' | null>(null)
  const [detail, setDetail] = useState<string | null>(null)

  const columns: Array<TableColumn<Project>> = [
    { key: 'code', label: t('prj.code'), hideable: false, render: (r) => <b>{r.code}</b> },
    { key: 'name', label: t('prj.name'), render: (r) => r.name },
    { key: 'client', label: t('prj.client'), render: (r) => r.client_name ?? t('prj.internal') },
    { key: 'manager', label: t('prj.manager'), render: (r) => r.manager_name ?? '' },
    { key: 'billable', label: t('prj.billable'), render: (r) => t(r.billable ? 'prj.billable_yes' : 'prj.billable_no') },
    { key: 'status', label: t('prj.status'), render: (r) => <span className={`st ${PROJECT_TONE[r.status]}`}>{t(`prj.status_${r.status}`)}</span> },
  ]
  const filters: TableFilter[] = [{ key: 'status', label: t('prj.status'), options: PROJECT_STATUSES.map((s) => ({ value: s, label: t(`prj.status_${s}`) })) }]

  return (
    <>
      <PageHeader title={t('prj.title')} sub={t('prj.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <DataTable<Project>
          resource="projects"
          endpoint="/projects"
          defaultSort="code"
          searchLabel={t('prj.search')}
          reloadKey={reloadKey}
          rowKey={(r) => r.id}
          columns={columns}
          filters={filters}
          toolbar={can('time.projects.create') ? () => <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>{t('prj.new')}</button> : undefined}
          empty={<EmptyState title={t('prj.empty_title')} text={t('prj.empty_text')} />}
          rowActions={(r) => <button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(r.id)}>{t('prj.detail')}</button>}
        />
      </main>
      {editing && <ProjectFormModal project={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); setReloadKey((k) => k + 1); toast(t('prj.saved')) }} toast={toast} />}
      {detail && <ProjectPanel id={detail} onClose={() => setDetail(null)} onEdit={(p) => setEditing(p)} onChanged={() => setReloadKey((k) => k + 1)} toast={toast} />}
      {toastNode}
    </>
  )
}

function useEmployments(): EmploymentOption[] {
  const [rows, setRows] = useState<EmploymentOption[]>([])
  useEffect(() => {
    void api.get<{ data: EmploymentOption[] }>('/employments?filter[status]=active&sort=person_name&per_page=100').then((r) => setRows(r.data)).catch(() => setRows([]))
  }, [])
  return rows
}

function ProjectFormModal({ project, onClose, onSaved, toast }: { project: Project | null; onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const employments = useEmployments()
  const [centers, setCenters] = useState<Option[]>([])
  const [form, setForm] = useState<ProjectForm>({
    code: project?.code ?? '', name: project?.name ?? '', client_name: project?.client_name ?? '', cost_center_id: project?.cost_center_id ?? '',
    manager_employment_id: project?.manager_employment_id ?? '', starts_on: project?.starts_on ?? '', ends_on: project?.ends_on ?? '',
    budget_hours: project?.budget_hours ?? '', billable: project?.billable ?? false,
  })
  const [errors, setErrors] = useState<Record<string, string>>({})

  useEffect(() => {
    void api.get<{ data: Option[] }>('/cost-centers?per_page=100').then((r) => setCenters(r.data)).catch(() => setCenters([]))
  }, [])

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setErrors({})
    try {
      if (project) await api.request(`/projects/${project.id}`, 'PATCH', projectBody(form))
      else await api.post('/projects', projectBody(form))
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }

  const text = (key: 'code' | 'name' | 'client_name' | 'budget_hours', label: string, required = false) => (
    <div className="mb-3">
      <label className="form-label" htmlFor={`prj-${key}`}>{label}{required && ' *'}</label>
      <input id={`prj-${key}`} inputMode={key === 'budget_hours' ? 'decimal' : undefined} className={`form-control${errors[key] ? ' is-invalid' : ''}`} value={form[key]} onChange={(e) => setForm((f) => ({ ...f, [key]: e.target.value }))} />
      {errors[key] && <div className="invalid-feedback" role="alert">{errors[key]}</div>}
    </div>
  )
  const date = (key: 'starts_on' | 'ends_on', label: string) => (
    <div className="mb-3">
      <label className="form-label" htmlFor={`prj-${key}`}>{label}</label>
      <input id={`prj-${key}`} type="date" className={`form-control${errors[key] ? ' is-invalid' : ''}`} value={form[key]} onChange={(e) => setForm((f) => ({ ...f, [key]: e.target.value }))} />
      {errors[key] && <div className="invalid-feedback" role="alert">{errors[key]}</div>}
    </div>
  )

  return (
    <Modal title={t(project ? 'prj.edit' : 'prj.new')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="prj-form" className="btn btn-primary">{t('common.save')}</button>
    </>}>
      <form id="prj-form" onSubmit={submit} noValidate>
        <div className="row g-2">
          <div className="col-sm-4">{text('code', t('prj.code'), true)}</div>
          <div className="col-sm-8">{text('name', t('prj.name'), true)}</div>
        </div>
        {text('client_name', t('prj.client'))}
        <div className="mb-3">
          <label className="form-label" htmlFor="prj-cc">{t('prj.cost_center')}</label>
          <select id="prj-cc" className="form-select" value={form.cost_center_id} onChange={(e) => setForm((f) => ({ ...f, cost_center_id: e.target.value }))}>
            <option value="">{t('prj.none')}</option>
            {centers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="prj-mgr">{t('prj.manager')}</label>
          <select id="prj-mgr" className="form-select" value={form.manager_employment_id} onChange={(e) => setForm((f) => ({ ...f, manager_employment_id: e.target.value }))}>
            <option value="">{t('prj.none')}</option>
            {employments.map((m) => <option key={m.id} value={m.id}>{m.person_name ?? m.employee_code}</option>)}
          </select>
        </div>
        <div className="row g-2">
          <div className="col-sm-6">{date('starts_on', t('prj.starts_on'))}</div>
          <div className="col-sm-6">{date('ends_on', t('prj.ends_on'))}</div>
        </div>
        {text('budget_hours', t('prj.budget_hours'))}
        <div className="form-check">
          <input id="prj-billable" type="checkbox" className="form-check-input" checked={form.billable} onChange={(e) => setForm((f) => ({ ...f, billable: e.target.checked }))} />
          <label className="form-check-label" htmlFor="prj-billable">{t('prj.billable_label')}</label>
        </div>
      </form>
    </Modal>
  )
}

function ProjectPanel({ id, onClose, onEdit, onChanged, toast }: { id: string; onClose: () => void; onEdit: (p: Project) => void; onChanged: () => void; toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const employments = useEmployments()
  const [project, setProject] = useState<Project | null>(null)
  const [task, setTask] = useState({ code: '', name: '' })
  const [member, setMember] = useState({ employment_id: '', role: '', starts_on: '' })
  const [errors, setErrors] = useState<Record<string, string>>({})

  const load = useCallback(async () => {
    setProject((await api.get<{ data: Project }>(`/projects/${id}`)).data)
  }, [id])
  useEffect(() => { void load().catch(() => setProject(null)) }, [load])

  async function run(fn: () => Promise<unknown>, done: string): Promise<boolean> {
    setErrors({})
    try {
      await fn()
      toast(t(done))
      await load()
      onChanged()
      return true
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
      return false
    }
  }

  const editable = can('time.projects.update') && project !== null && project.status !== 'closed'
  const period = (from?: string | null, to?: string | null) => from || to ? t('prj.period', { from: from ? formatDate(locale, from) : '…', to: to ? formatDate(locale, to) : '…' }) : t('prj.no_dates')

  return (
    <SidePanel title={project ? t('prj.panel_title', { code: project.code, name: project.name }) : t('prj.detail')} onClose={onClose} closeLabel={t('common.close')} footer={project && (
      <div className="d-flex flex-wrap gap-2">
        {editable && <button type="button" className="btn btn-sec" onClick={() => onEdit(project)}>{t('prj.edit')}</button>}
        {PROJECT_ACTIONS.filter((a) => project.allowed_actions.includes(a) && can(`time.projects.${a}`)).map((a) => (
          <button key={a} type="button" className={a === 'activate' ? 'btn btn-primary' : 'btn btn-ter'} onClick={() => { void run(() => api.post(`/projects/${project.id}/${a}`, {}), `prj.done_${a}`) }}>{t(`prj.action_${a}`)}</button>
        ))}
      </div>
    )}>
      {!project && <span className="esq" style={{ width: 240 }} />}
      {project && (
        <>
          <dl className="ficha mb-3">
            <dt>{t('prj.status')}</dt><dd><span className={`st ${PROJECT_TONE[project.status]}`}>{t(`prj.status_${project.status}`)}</span></dd>
            <dt>{t('prj.client')}</dt><dd>{project.client_name ?? t('prj.internal')}</dd>
            <dt>{t('prj.manager')}</dt><dd>{project.manager_name ?? t('prj.none')}</dd>
            <dt>{t('prj.cost_center')}</dt><dd>{project.cost_center_name ?? t('prj.none')}</dd>
            <dt>{t('prj.dates')}</dt><dd>{period(project.starts_on, project.ends_on)}</dd>
            <dt>{t('prj.billable')}</dt><dd>{t(project.billable ? 'prj.billable_yes' : 'prj.billable_no')}</dd>
            {project.budget_hours && <><dt>{t('prj.budget_hours')}</dt><dd>{project.budget_hours}</dd></>}
          </dl>

          <h3 className="h6">{t('prj.tasks')}</h3>
          {(project.tasks ?? []).length === 0 && <p className="sub2">{t('prj.no_tasks')}</p>}
          <ul className="list-unstyled">
            {(project.tasks ?? []).map((tk) => (
              <li key={tk.id} className="mb-1">
                <b>{tk.code}</b>{' '}{tk.name}{' '}
                <span className="sub2">{t(tk.status === 'active' ? 'prj.task_active' : 'prj.task_inactive')}</span>
                {editable && <button type="button" className="btn btn-link btn-sm" onClick={() => { void run(() => api.request(`/projects/${project.id}/tasks/${tk.id}`, 'PATCH', { status: tk.status === 'active' ? 'inactive' : 'active' }), 'prj.task_saved') }}>{t(tk.status === 'active' ? 'prj.task_deactivate' : 'prj.task_activate')}</button>}
              </li>
            ))}
          </ul>
          {editable && (
            <form className="mb-3" onSubmit={(e) => { e.preventDefault(); void run(() => api.post(`/projects/${project.id}/tasks`, task), 'prj.task_saved').then((ok) => { if (ok) setTask({ code: '', name: '' }) }) }} noValidate>
              <div className="row g-2 align-items-end">
                <div className="col-4">
                  <label className="form-label" htmlFor="prj-task-code">{t('prj.code')}</label>
                  <input id="prj-task-code" className={`form-control${errors.code ? ' is-invalid' : ''}`} value={task.code} onChange={(e) => setTask((f) => ({ ...f, code: e.target.value }))} />
                </div>
                <div className="col-8">
                  <label className="form-label" htmlFor="prj-task-name">{t('prj.task_name')}</label>
                  <input id="prj-task-name" className={`form-control${errors.name ? ' is-invalid' : ''}`} value={task.name} onChange={(e) => setTask((f) => ({ ...f, name: e.target.value }))} />
                </div>
              </div>
              <button type="submit" className="btn btn-sec btn-sm mt-2" disabled={!task.code || !task.name}>{t('prj.add_task')}</button>
            </form>
          )}

          <h3 className="h6">{t('prj.members')}</h3>
          {(project.members ?? []).length === 0 && <p className="sub2">{t('prj.no_members')}</p>}
          <ul className="list-unstyled">
            {(project.members ?? []).map((m) => (
              <li key={m.id} className="mb-1">
                <b>{m.employee_name}</b>{m.role && <span className="sub2">{t('prj.role_suffix', { role: m.role })}</span>}{' '}
                <span className="sub2">{period(m.starts_on, m.ends_on)}</span>
              </li>
            ))}
          </ul>
          {editable && (
            <form onSubmit={(e) => { e.preventDefault(); void run(() => api.post(`/projects/${project.id}/members`, { employment_id: member.employment_id, role: member.role || null, starts_on: member.starts_on || null }), 'prj.member_added').then((ok) => { if (ok) setMember({ employment_id: '', role: '', starts_on: '' }) }) }} noValidate>
              <div className="mb-2">
                <label className="form-label" htmlFor="prj-mem">{t('prj.add_member')}</label>
                <select id="prj-mem" className={`form-select${errors.employment_id ? ' is-invalid' : ''}`} value={member.employment_id} onChange={(e) => setMember((f) => ({ ...f, employment_id: e.target.value }))}>
                  <option value="">{t('prj.choose')}</option>
                  {employments.map((m) => <option key={m.id} value={m.id}>{m.person_name ?? m.employee_code}</option>)}
                </select>
              </div>
              <div className="row g-2">
                <div className="col-6">
                  <label className="form-label" htmlFor="prj-mem-role">{t('prj.role')}</label>
                  <input id="prj-mem-role" className="form-control" value={member.role} onChange={(e) => setMember((f) => ({ ...f, role: e.target.value }))} />
                </div>
                <div className="col-6">
                  <label className="form-label" htmlFor="prj-mem-from">{t('prj.starts_on')}</label>
                  <input id="prj-mem-from" type="date" className="form-control" value={member.starts_on} onChange={(e) => setMember((f) => ({ ...f, starts_on: e.target.value }))} />
                </div>
              </div>
              <button type="submit" className="btn btn-sec btn-sm mt-2" disabled={!member.employment_id}>{t('prj.add')}</button>
            </form>
          )}
        </>
      )}
    </SidePanel>
  )
}
