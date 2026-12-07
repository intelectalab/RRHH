'use client'

import { useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn } from '@/ui/components/DataTable'
import { Modal } from '@/ui/components/Modal'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { TEMPLATE_ASSIGNEES, TEMPLATE_TASK_KINDS, TERMINATION_CATEGORIES, type OffboardingTemplate, type TemplateTask } from './offboarding'

/**
 * Personas → Plantillas de salida (OFF-2). Tareas por motivo de salida con responsable y desfase en días respecto del
 * último día de labores. Publicar y retirar son acciones; las tareas de una plantilla publicada no cambian.
 */
export function OffboardingTemplatesScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [reloadKey, setReloadKey] = useState(0)
  const [creating, setCreating] = useState(false)

  async function act(row: OffboardingTemplate, action: 'publish' | 'retire') {
    try {
      await api.post(`/offboarding-templates/${row.id}/${action}`, {})
      toast(t(`offt.done_${action}`))
      setReloadKey((k) => k + 1)
    } catch (err) {
      const { general } = formErrors(err, t)
      toast(general ?? t('off.error'), 'error')
    }
  }

  const columns: Array<TableColumn<OffboardingTemplate>> = [
    { key: 'name', label: t('offt.name'), hideable: false, render: (r) => <b>{r.name}</b> },
    { key: 'category', label: t('off.category'), render: (r) => r.termination_category ? t(`off.category_${r.termination_category}`) : t('offt.any_category') },
    { key: 'tasks', label: t('off.tasks'), render: (r) => String(r.tasks.length) },
    { key: 'status', label: t('off.status'), render: (r) => <span className={`st ${r.status === 'active' ? 'ok' : 'ne'}`}>{t(`offt.status_${r.status}`)}</span> },
  ]

  return (
    <>
      <PageHeader title={t('offt.title')} sub={t('offt.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <DataTable<OffboardingTemplate>
          resource="offboarding-templates"
          endpoint="/offboarding-templates"
          defaultSort="name"
          searchLabel={t('offt.search')}
          reloadKey={reloadKey}
          rowKey={(r) => r.id}
          columns={columns}
          toolbar={can('onboarding.templates.create') ? () => <button type="button" className="btn btn-primary" onClick={() => setCreating(true)}>{t('offt.new')}</button> : undefined}
          empty={<EmptyState title={t('offt.empty_title')} text={t('offt.empty_text')} />}
          rowActions={(r) => (
            <>
              {r.allowed_actions.includes('publish') && can('onboarding.templates.publish') && <button type="button" className="btn btn-ter btn-sm" onClick={() => { void act(r, 'publish') }}>{t('offt.publish')}</button>}
              {r.allowed_actions.includes('retire') && can('onboarding.templates.retire') && <button type="button" className="btn btn-ter btn-sm" onClick={() => { void act(r, 'retire') }}>{t('offt.retire')}</button>}
            </>
          )}
        />
      </main>
      {creating && <TemplateModal onClose={() => setCreating(false)} onSaved={() => { setCreating(false); setReloadKey((k) => k + 1); toast(t('offt.saved')) }} onError={(m) => toast(m, 'error')} />}
      {toastNode}
    </>
  )
}

function TemplateModal({ onClose, onSaved, onError }: { onClose: () => void; onSaved: () => void; onError: (m: string) => void }) {
  const { t } = useT()
  const [name, setName] = useState('')
  const [category, setCategory] = useState('')
  const [tasks, setTasks] = useState<TemplateTask[]>([{ task_kind: 'letter', assignee_kind: 'hr', offset_days: 0, is_required: true, title: null }])
  const [errors, setErrors] = useState<Record<string, string>>({})
  const setTask = (i: number, patch: Partial<TemplateTask>) => setTasks((all) => all.map((x, j) => (j === i ? { ...x, ...patch } : x)))

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setErrors({})
    try {
      await api.post('/offboarding-templates', { name, termination_category: category || null, tasks })
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) onError(general)
    }
  }

  return (
    <Modal title={t('offt.new')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="offt-form" className="btn btn-primary">{t('common.save')}</button>
    </>}>
      <form id="offt-form" onSubmit={submit} noValidate>
        <div className="mb-3">
          <label className="form-label" htmlFor="offt-name">{t('offt.name')} *</label>
          <input id="offt-name" className={`form-control${errors.name ? ' is-invalid' : ''}`} value={name} onChange={(e) => setName(e.target.value)} />
          {errors.name && <div className="invalid-feedback" role="alert">{errors.name}</div>}
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="offt-cat">{t('off.category')}</label>
          <select id="offt-cat" className="form-select" value={category} onChange={(e) => setCategory(e.target.value)}>
            <option value="">{t('offt.any_category')}</option>
            {TERMINATION_CATEGORIES.map((c) => <option key={c} value={c}>{t(`off.category_${c}`)}</option>)}
          </select>
        </div>
        <h3 className="h6">{t('off.tasks')}</h3>
        {errors.tasks && <div className="text-danger small" role="alert">{errors.tasks}</div>}
        {tasks.map((task, i) => (
          <div key={i} className="row g-2 align-items-end mb-2">
            <div className="col-4">
              <label className="form-label" htmlFor={`offt-kind-${i}`}>{t('offt.task_kind')}</label>
              <select id={`offt-kind-${i}`} className="form-select" value={task.task_kind} onChange={(e) => setTask(i, { task_kind: e.target.value })}>
                {TEMPLATE_TASK_KINDS.map((k) => <option key={k} value={k}>{t(`offt.kind_${k}`)}</option>)}
              </select>
            </div>
            <div className="col-3">
              <label className="form-label" htmlFor={`offt-who-${i}`}>{t('offt.assignee')}</label>
              <select id={`offt-who-${i}`} className="form-select" value={task.assignee_kind} onChange={(e) => setTask(i, { assignee_kind: e.target.value })}>
                {TEMPLATE_ASSIGNEES.map((k) => <option key={k} value={k}>{t(`offt.assignee_${k}`)}</option>)}
              </select>
            </div>
            <div className="col-2">
              <label className="form-label" htmlFor={`offt-off-${i}`}>{t('offt.offset')}</label>
              <input id={`offt-off-${i}`} type="number" className="form-control" value={task.offset_days} onChange={(e) => setTask(i, { offset_days: Number(e.target.value) || 0 })} />
            </div>
            <div className="col-3 form-check">
              <input id={`offt-req-${i}`} type="checkbox" className="form-check-input" checked={task.is_required} onChange={(e) => setTask(i, { is_required: e.target.checked })} />
              <label className="form-check-label" htmlFor={`offt-req-${i}`}>{t('offt.required')}</label>
            </div>
          </div>
        ))}
        <button type="button" className="btn btn-link btn-sm" onClick={() => setTasks((all) => [...all, { task_kind: 'task', assignee_kind: 'hr', offset_days: 0, is_required: true, title: null }])}>{t('offt.add_task')}</button>
      </form>
    </Modal>
  )
}
