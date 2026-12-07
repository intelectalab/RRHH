'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn, type TableFilter } from '@/ui/components/DataTable'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { OFFBOARDING_ACTIONS, OFFBOARDING_STATUSES, OFFBOARDING_TONE, type OffboardingProcess, type OffboardingTask } from './offboarding'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type DocOption = { id: string; title: string }
type EmploymentOption = { id: string; person_name?: string | null; employee_code: string }

/**
 * Personas → Salidas (OFF-1 a OFF-5). Cada cese abre un proceso: carta y documentos del despido, sucesor, tareas de la
 * plantilla, liquidación y documentos de cese (de solo lectura) y la entrevista confidencial. Qué falta, qué se completa
 * solo y quién ve el motivo detallado lo decide el servidor.
 */
export function OffboardingScreen() {
  const { t, locale } = useT()
  const { toast, node: toastNode } = useToast()
  const [reloadKey, setReloadKey] = useState(0)
  const [detail, setDetail] = useState<string | null>(null)

  const columns: Array<TableColumn<OffboardingProcess>> = [
    { key: 'employee', label: t('off.employee'), hideable: false, render: (r) => <b>{r.employee_name ?? r.employee_code}</b> },
    { key: 'category', label: t('off.category'), render: (r) => t(`off.category_${r.termination_category}`) },
    { key: 'last_day', label: t('off.last_day'), render: (r) => formatDate(locale, r.last_working_day) },
    { key: 'progress', label: t('off.progress'), render: (r) => t('off.progress_pct', { pct: r.progress }) },
    { key: 'status', label: t('off.status'), render: (r) => <span className={`st ${OFFBOARDING_TONE[r.status]}`}>{t(`off.status_${r.status}`)}</span> },
  ]
  const filters: TableFilter[] = [{ key: 'status', label: t('off.status'), options: OFFBOARDING_STATUSES.map((s) => ({ value: s, label: t(`off.status_${s}`) })) }]

  return (
    <>
      <PageHeader title={t('off.title')} sub={t('off.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <DataTable<OffboardingProcess>
          resource="offboarding-processes"
          endpoint="/offboarding-processes"
          defaultSort="last_working_day"
          searchLabel={t('off.search')}
          reloadKey={reloadKey}
          rowKey={(r) => r.id}
          columns={columns}
          filters={filters}
          empty={<EmptyState title={t('off.empty_title')} text={t('off.empty_text')} />}
          rowActions={(r) => <button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(r.id)}>{t('off.detail')}</button>}
        />
      </main>
      {detail && <OffboardingPanel id={detail} onClose={() => setDetail(null)} onChanged={() => setReloadKey((k) => k + 1)} toast={toast} />}
      {toastNode}
    </>
  )
}

function OffboardingPanel({ id, onClose, onChanged, toast }: { id: string; onClose: () => void; onChanged: () => void; toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [process, setProcess] = useState<OffboardingProcess | null>(null)
  const [docs, setDocs] = useState<DocOption[]>([])
  const [employments, setEmployments] = useState<EmploymentOption[]>([])
  const [form, setForm] = useState({ letter_document_id: '', charge_letter_document_id: '', successor_employment_id: '', dismissal_justification: '' })

  const load = useCallback(async () => {
    const res = await api.get<{ data: OffboardingProcess }>(`/offboarding-processes/${id}`)
    setProcess(res.data)
    setForm({ letter_document_id: res.data.letter_document_id ?? '', charge_letter_document_id: res.data.charge_letter_document_id ?? '',
      successor_employment_id: res.data.successor_employment_id ?? '', dismissal_justification: res.data.dismissal_justification ?? '' })
    void api.get<{ data: DocOption[] }>(`/employments/${res.data.employment_id}/documents`).then((r) => setDocs(r.data)).catch(() => setDocs([]))
  }, [id])

  useEffect(() => {
    void load().catch((e: unknown) => toast(e instanceof Error ? e.message : t('off.error'), 'error'))
    void api.get<{ data: EmploymentOption[] }>('/employments?filter[status]=active&sort=person_name&per_page=100').then((r) => setEmployments(r.data)).catch(() => setEmployments([]))
  }, [load, toast, t])

  async function run(fn: () => Promise<unknown>, done: string): Promise<boolean> {
    try {
      await fn()
      toast(t(done))
      await load()
      onChanged()
      return true
    } catch (err) {
      const { general, fields } = formErrors(err, t)
      toast(general ?? Object.values(fields)[0] ?? t('off.error'), 'error')
      await load().catch(() => undefined)
      return false
    }
  }

  const open = process !== null && !['completed', 'cancelled'].includes(process.status)
  const editable = open && can('onboarding.offboardings.update')
  const sensitive = can('onboarding.offboardings.exit_reason.view')
  const save = () => run(() => api.request(`/offboarding-processes/${id}`, 'PATCH', {
    letter_document_id: form.letter_document_id || null,
    charge_letter_document_id: form.charge_letter_document_id || null,
    successor_employment_id: form.successor_employment_id || null,
    ...(sensitive && process?.termination_category === 'dismissal' ? { dismissal_justification: form.dismissal_justification || null } : {}),
  }), 'off.saved')

  const docSelect = (key: 'letter_document_id' | 'charge_letter_document_id', label: string) => (
    <div className="mb-2">
      <label className="form-label" htmlFor={`off-${key}`}>{label}</label>
      <select id={`off-${key}`} className="form-select" disabled={!editable} value={form[key]} onChange={(e) => setForm((f) => ({ ...f, [key]: e.target.value }))}>
        <option value="">{t('off.none')}</option>
        {docs.map((d) => <option key={d.id} value={d.id}>{d.title}</option>)}
      </select>
    </div>
  )

  return (
    <SidePanel title={process ? t('off.panel_title', { name: process.employee_name ?? '' }) : t('off.detail')} onClose={onClose} closeLabel={t('common.close')} footer={process && (
      <div className="d-flex flex-wrap gap-2">
        {OFFBOARDING_ACTIONS.filter((a) => process.allowed_actions.includes(a) && can(`onboarding.offboardings.${a}`)).map((a) => (
          <button key={a} type="button" className={a === 'cancel' ? 'btn btn-ter' : 'btn btn-primary'} onClick={() => { void run(() => api.post(`/offboarding-processes/${id}/${a}`, {}), `off.done_${a}`) }}>{t(`off.action_${a}`)}</button>
        ))}
      </div>
    )}>
      {!process && <span className="esq" style={{ width: 240 }} />}
      {process && (
        <>
          <dl className="ficha mb-3">
            <dt>{t('off.status')}</dt><dd><span className={`st ${OFFBOARDING_TONE[process.status]}`}>{t(`off.status_${process.status}`)}</span></dd>
            <dt>{t('off.category')}</dt><dd>{t(`off.category_${process.termination_category}`)}</dd>
            {process.reason_name && <><dt>{t('off.reason')}</dt><dd>{process.reason_name}{process.reason_detail ? ` · ${process.reason_detail}` : ''}</dd></>}
            <dt>{t('off.last_day')}</dt><dd>{formatDate(locale, process.last_working_day)}</dd>
            <dt>{t('off.termination_date')}</dt><dd>{formatDate(locale, process.termination_date)}</dd>
            <dt>{t('off.template')}</dt><dd>{process.template_name ?? t('off.standard_template')}</dd>
            <dt>{t('off.access')}</dt><dd>{process.access_revoked_at ? t('off.access_revoked') : t('off.access_active')}</dd>
            {(process.pending_assets ?? 0) > 0 && <><dt>{t('off.assets')}</dt><dd>{t('off.assets_pending', { count: process.pending_assets ?? 0 })}</dd></>}
          </dl>

          {(process.requirements ?? []).length > 0 && (
            <div className="alert alert-warning" role="status">
              <b>{t('off.requirements')}</b>
              <ul className="mb-0">{(process.requirements ?? []).map((r) => <li key={r.code}>{r.message}</li>)}</ul>
            </div>
          )}

          <h3 className="h6">{t('off.documents_and_successor')}</h3>
          {docSelect('letter_document_id', t('off.letter'))}
          {process.termination_category === 'dismissal' && docSelect('charge_letter_document_id', t('off.charge_letter'))}
          {process.termination_category === 'dismissal' && sensitive && (
            <div className="mb-2">
              <label className="form-label" htmlFor="off-just">{t('off.dismissal_justification')}</label>
              <textarea id="off-just" className="form-control" rows={2} disabled={!editable} value={form.dismissal_justification} onChange={(e) => setForm((f) => ({ ...f, dismissal_justification: e.target.value }))} />
            </div>
          )}
          {((process.direct_reports ?? 0) > 0 || (process.pending_approvals ?? 0) > 0 || process.successor_employment_id) && (
            <div className="mb-2">
              <label className="form-label" htmlFor="off-succ">{t('off.successor')}</label>
              <select id="off-succ" className="form-select" disabled={!editable} value={form.successor_employment_id} onChange={(e) => setForm((f) => ({ ...f, successor_employment_id: e.target.value }))}>
                <option value="">{t('off.none')}</option>
                {employments.filter((m) => m.id !== process.employment_id).map((m) => <option key={m.id} value={m.id}>{m.person_name ?? m.employee_code}</option>)}
              </select>
              <div className="form-text">{t('off.successor_hint', { reports: process.direct_reports ?? 0, approvals: process.pending_approvals ?? 0 })}</div>
            </div>
          )}
          {editable && <button type="button" className="btn btn-sec btn-sm mb-3" onClick={() => { void save() }}>{t('common.save')}</button>}

          <h3 className="h6">{t('off.tasks')}</h3>
          {(process.tasks ?? []).length === 0 && <p className="sub2">{t('off.no_tasks')}</p>}
          <ul className="list-unstyled">
            {(process.tasks ?? []).map((task) => <TaskRow key={task.id} task={task} processId={id} running={open} canManage={can('onboarding.offboardings.update')} run={run} />)}
          </ul>

          <h3 className="h6">{t('off.settlement')}</h3>
          <p className="sub2">{process.settlement ? t('off.settlement_status', { status: t(`off.settlement_${process.settlement.status}`) }) : t('off.settlement_none')}</p>
          <h3 className="h6">{t('off.termination_documents')}</h3>
          {(process.termination_documents ?? []).length === 0 && <p className="sub2">{t('off.no_documents')}</p>}
          <ul className="list-unstyled">
            {(process.termination_documents ?? []).map((d) => <li key={d.id}>{d.title} <span className="sub2">{t(`off.doc_${d.status}`)}</span></li>)}
          </ul>

          {sensitive && <ExitInterview processId={id} editable={editable} toast={toast} />}
        </>
      )}
    </SidePanel>
  )
}

function TaskRow({ task, processId, running, canManage, run }: { task: OffboardingTask; processId: string; running: boolean; canManage: boolean; run: (fn: () => Promise<unknown>, done: string) => Promise<boolean> }) {
  const { t, locale } = useT()
  const open = ['pending', 'in_progress', 'blocked'].includes(task.status)
  const canComplete = running && open && !task.automatic && (task.mine || canManage)
  return (
    <li className="mb-2">
      <span className={`st ${task.status === 'done' ? 'ok' : task.overdue ? 'wa' : 'ne'}`}>{t(`off.taskst_${task.status}`)}</span>{' '}
      <b>{task.title}</b>{task.is_required ? '' : <span className="sub2"> {t('off.optional')}</span>}
      <div className="sub2">
        {task.assignee_name ?? t('off.unassigned')}{task.due_on ? ` · ${formatDate(locale, task.due_on)}` : ''}{task.automatic ? ` · ${t('off.automatic')}` : ''}
      </div>
      {task.notes && <div className="sub2">{task.notes}</div>}
      {canComplete && <button type="button" className="btn btn-link btn-sm" onClick={() => { void run(() => api.post(`/offboarding-processes/${processId}/tasks/${task.id}/complete`, {}), 'off.task_done') }}>{t('off.complete_task')}</button>}
      {running && open && canManage && !task.is_required && (
        <button type="button" className="btn btn-link btn-sm" onClick={() => { void run(() => api.post(`/offboarding-processes/${processId}/tasks/${task.id}/skip`, { reason: t('off.skip_reason') }), 'off.task_skipped') }}>{t('off.skip_task')}</button>
      )}
    </li>
  )
}

type Interview = { conducted_at: string | null; main_reason_code: string | null; would_recommend: number | null; notes: string | null; answers: Array<{ question: string; answer: string }>; guide: Array<{ key: string; question: string }> }

function ExitInterview({ processId, editable, toast }: { processId: string; editable: boolean; toast: Toast }) {
  const { t } = useT()
  const [data, setData] = useState<Interview | null>(null)
  const [answers, setAnswers] = useState<Record<string, string>>({})
  const [notes, setNotes] = useState('')
  const [reason, setReason] = useState('')
  const [conducted, setConducted] = useState('')

  useEffect(() => {
    void api.get<{ data: Interview }>(`/offboarding-processes/${processId}/exit-interview`).then((r) => {
      setData(r.data)
      setNotes(r.data.notes ?? '')
      setReason(r.data.main_reason_code ?? '')
      setConducted(r.data.conducted_at ? r.data.conducted_at.slice(0, 10) : '')
      setAnswers(Object.fromEntries(r.data.answers.map((a) => [a.question, a.answer])))
    }).catch(() => setData(null))
  }, [processId])

  if (!data) return null
  async function save() {
    try {
      await api.request(`/offboarding-processes/${processId}/exit-interview`, 'PUT', {
        conducted_at: conducted || null, main_reason_code: reason || null, notes: notes || null,
        answers: (data?.guide ?? []).map((g) => ({ question: g.question, answer: answers[g.question] ?? '' })),
      })
      toast(t('off.interview_saved'))
    } catch (err) {
      const { general } = formErrors(err, t)
      toast(general ?? t('off.error'), 'error')
    }
  }

  return (
    <section className="mt-3">
      <h3 className="h6">{t('off.interview')}</h3>
      <p className="sub2">{t('off.interview_confidential')}</p>
      <div className="row g-2 mb-2">
        <div className="col-6">
          <label className="form-label" htmlFor="off-int-date">{t('off.interview_date')}</label>
          <input id="off-int-date" type="date" className="form-control" disabled={!editable} value={conducted} onChange={(e) => setConducted(e.target.value)} />
        </div>
        <div className="col-6">
          <label className="form-label" htmlFor="off-int-reason">{t('off.interview_reason')}</label>
          <input id="off-int-reason" className="form-control" disabled={!editable} value={reason} onChange={(e) => setReason(e.target.value)} />
        </div>
      </div>
      {data.guide.map((g) => (
        <div className="mb-2" key={g.key}>
          <label className="form-label" htmlFor={`off-q-${g.key}`}>{g.question}</label>
          <textarea id={`off-q-${g.key}`} className="form-control" rows={2} disabled={!editable} value={answers[g.question] ?? ''} onChange={(e) => setAnswers((a) => ({ ...a, [g.question]: e.target.value }))} />
        </div>
      ))}
      <div className="mb-2">
        <label className="form-label" htmlFor="off-int-notes">{t('off.interview_notes')}</label>
        <textarea id="off-int-notes" className="form-control" rows={3} disabled={!editable} value={notes} onChange={(e) => setNotes(e.target.value)} />
      </div>
      {editable && <button type="button" className="btn btn-sec btn-sm" onClick={() => { void save() }}>{t('off.interview_save')}</button>}
    </section>
  )
}
