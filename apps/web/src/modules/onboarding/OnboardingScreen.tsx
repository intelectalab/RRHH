'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { ask } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn, type TableFilter } from '@/ui/components/DataTable'
import { Modal } from '@/ui/components/Modal'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { ReasonModal } from './ReasonModal'
import { ProbationTab } from './ProbationTab'
import { TemplatesTab } from './TemplatesTab'
import { PROCESS_STATUSES, PROCESS_TONE, SECTIONS, inviteBody, type DelayCause, type InviteForm, type OnboardingDashboard, type OnboardingProcess, type PreboardingReview, type Section } from './onboarding'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type Option = { id: string; name: string }
type Options = { legal_entities: Option[]; job_profiles: Option[]; org_units: Option[]; sites: Option[]; contract_types: Option[]; document_types: string[] }

/**
 * Personas → Onboarding (ONB-1 a ONB-4). Procesos de pre-ingreso y onboarding con su avance; registrar un
 * pre-ingreso envía el enlace personal al futuro colaborador. En el detalle, RRHH revisa lo recibido (aprueba u
 * observa con motivo), confirma el alta y sigue las tareas de cada responsable. Las plantillas, en su pestaña.
 * ONB-5 · Tablero con los procesos en curso y los atrasados con su causa; hitos de seguimiento en el detalle.
 * ONB-6 · Pestaña de evaluaciones del periodo de prueba.
 */
export function OnboardingScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState('processes')
  const initial = typeof window === 'undefined' ? null : new URLSearchParams(window.location.search).get('id')
  const [detail, setDetail] = useState<string | null>(initial)
  const [inviting, setInviting] = useState(false)
  const [reloadKey, setReloadKey] = useState(0)

  const columns: Array<TableColumn<OnboardingProcess>> = [
    { key: 'person', label: t('onb.person'), hideable: false, render: (r) => <b>{r.person_name ?? ''}</b> },
    { key: 'date', label: t('onb.hire_date'), render: (r) => formatDate(locale, r.reference_date) },
    { key: 'entity', label: t('onb.entity'), render: (r) => r.legal_entity_name ?? '' },
    { key: 'progress', label: t('onb.progress'), render: (r) => r.status === 'preboarding' ? t('onb.preboarding_progress', { pct: r.preboarding?.completion ?? 0 }) : `${r.progress} %` },
    { key: 'overdue', label: t('onb.overdue'), render: (r) => (r.overdue_tasks > 0 ? <span className="st wa">{r.overdue_tasks}</span> : '') },
    { key: 'delayed', label: t('onb.delayed'), render: (r) => (r.delayed ? <span className="st er">{t('onb.delayed_yes')}</span> : '') },
    { key: 'status', label: t('onb.status'), render: (r) => <span className={`st ${PROCESS_TONE[r.status]}`}>{t(`onb.status_${r.status}`)}</span> },
  ]
  const filters: TableFilter[] = [{ key: 'status', label: t('onb.status'), options: PROCESS_STATUSES.map((s) => ({ value: s, label: t(`onb.status_${s}`) })) }]

  const processes = (
    <DataTable<OnboardingProcess>
      resource="onboarding-processes"
      endpoint="/onboarding-processes"
      defaultSort="reference_date"
      searchLabel={t('onb.search')}
      reloadKey={reloadKey}
      rowKey={(r) => r.id}
      columns={columns}
      filters={filters}
      toolbar={can('onboarding.processes.create') ? () => <button type="button" className="btn btn-primary" onClick={() => setInviting(true)}>{t('onb.new_preboarding')}</button> : undefined}
      empty={<EmptyState title={t('onb.empty_title')} text={t('onb.empty_text')} />}
      rowActions={(r) => <button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(r.id)}>{t('onb.detail')}</button>}
    />
  )

  return (
    <>
      <PageHeader title={t('onb.title')} sub={t('onb.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs label={t('onb.title')} value={tab} onChange={setTab} items={[
          { id: 'processes', label: t('onb.tab_processes'), content: processes },
          ...(can('onboarding.templates.view') ? [{ id: 'dashboard', label: t('onb.tab_dashboard'), content: <DashboardTab onOpen={setDetail} reloadKey={reloadKey} /> }] : []),
          // ONB-6 · Evaluaciones del periodo de prueba (el jefe, las de su equipo; RRHH, las de su alcance).
          { id: 'probation', label: t('onb.tab_probation'), content: <ProbationTab toast={toast} /> },
          ...(can('onboarding.templates.view') ? [{ id: 'templates', label: t('onb.tab_templates'), content: <TemplatesTab toast={toast} /> }] : []),
        ]} />
      </main>
      {inviting && <InviteModal onClose={() => setInviting(false)} onSaved={() => { setInviting(false); setReloadKey((k) => k + 1); toast(t('onb.invited')) }} toast={toast} />}
      {detail && <ProcessPanel id={detail} onClose={() => setDetail(null)} onChanged={() => setReloadKey((k) => k + 1)} toast={toast} />}
      {toastNode}
    </>
  )
}

/** ONB-5 · Tablero: procesos por estado, avance promedio y atrasados con su causa. */
function DashboardTab({ onOpen, reloadKey }: { onOpen: (id: string) => void; reloadKey: number }) {
  const { t } = useT()
  const [data, setData] = useState<OnboardingDashboard | null>(null)
  useEffect(() => { void api.get<{ data: OnboardingDashboard }>('/onboarding-dashboard').then((r) => setData(r.data)).catch(loadFailed(() => setData(null))) }, [reloadKey])
  if (!data) return <span className="esq" style={{ width: 240 }} />
  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <dl className="d-flex flex-wrap gap-4">
        {PROCESS_STATUSES.map((s) => <div key={s}><dt className="sub2">{t(`onb.status_${s}`)}</dt><dd className="h5">{data.counts[s] ?? 0}</dd></div>)}
        <div><dt className="sub2">{t('onb.average_progress')}</dt><dd className="h5">{data.average_progress === null ? '—' : `${data.average_progress} %`}</dd></div>
      </dl>
      <section className="card" style={{ padding: 16 }} aria-labelledby="onb-delayed">
        <h2 id="onb-delayed" className="h6">{t('onb.delayed_title', { count: data.delayed.length })}</h2>
        {data.delayed.length === 0 ? <p>{t('onb.delayed_none')}</p> : (
          <table className="table table-sm">
            <thead><tr><th>{t('onb.person')}</th><th>{t('onb.progress')}</th><th>{t('onb.delay_cause')}</th><th /></tr></thead>
            <tbody>
              {data.delayed.map((p) => (
                <tr key={p.id}>
                  <td>{p.person_name ?? ''}</td>
                  <td>{`${p.progress} %`}</td>
                  <td><ul className="list-unstyled mb-0">{p.delay_causes.map((c, i) => <li key={i}><DelayCauseText cause={c} /></li>)}</ul></td>
                  <td className="text-end"><button type="button" className="btn btn-ter btn-sm" onClick={() => onOpen(p.id)}>{t('onb.detail')}</button></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </div>
  )
}

function DelayCauseText({ cause }: { cause: DelayCause }) {
  const { t } = useT()
  return cause.kind === 'task'
    ? <>{t('onb.cause_task', { title: cause.title, days: cause.days, who: cause.assignee_name ?? t(`onb.assignee_${cause.assignee_kind ?? 'hr'}`) })}</>
    : <>{t('onb.cause_checkpoint', { day: cause.day_offset, days: cause.days })}</>
}

function InviteModal({ onClose, onSaved, toast }: { onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const [options, setOptions] = useState<Options | null>(null)
  const [form, setForm] = useState<InviteForm>({ first_names: '', paternal_surname: '', maternal_surname: '', document_type: 'dni', document_number: '', personal_email: '',
    mobile_phone: '', legal_entity_id: '', hire_date: '', contract_type_id: '', job_profile_id: '', org_unit_id: '', site_id: '', manager_employment_id: '' })
  const [errors, setErrors] = useState<Record<string, string>>({})

  useEffect(() => {
    void api.get<{ data: Options }>('/employment-options').then((r) => {
      setOptions(r.data)
      setForm((f) => ({ ...f, legal_entity_id: r.data.legal_entities[0]?.id ?? '', contract_type_id: r.data.contract_types[0]?.id ?? '' }))
    }).catch(loadFailed(() => setOptions(null)))
  }, [])

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setErrors({})
    try {
      await api.post('/onboarding-processes', inviteBody(form))
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(Object.fromEntries(Object.entries(fields).map(([k, v]) => [k.replace(/^(person|hire)\./, ''), v])))
      if (general) toast(general, 'error')
    }
  }

  const set = (key: keyof InviteForm) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }))
  const text = (key: keyof InviteForm, label: string, type = 'text', required = false) => (
    <div className="mb-3">
      <label className="form-label" htmlFor={`onb-${key}`}>{label}{required && ' *'}</label>
      <input id={`onb-${key}`} type={type} className={`form-control${errors[key] ? ' is-invalid' : ''}`} value={form[key]} onChange={set(key)} />
      {errors[key] && <div className="invalid-feedback" role="alert">{errors[key]}</div>}
    </div>
  )
  const select = (key: keyof InviteForm, label: string, rows: Option[], required = false) => (
    <div className="mb-3">
      <label className="form-label" htmlFor={`onb-${key}`}>{label}{required && ' *'}</label>
      <select id={`onb-${key}`} className={`form-select${errors[key] ? ' is-invalid' : ''}`} value={form[key]} onChange={set(key)}>
        {!required && <option value="">{t('onb.none')}</option>}
        {rows.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
      </select>
      {errors[key] && <div className="invalid-feedback" role="alert">{errors[key]}</div>}
    </div>
  )

  return (
    <Modal title={t('onb.new_preboarding')} size="l" onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="onb-invite" className="btn btn-primary">{t('onb.send_invitation')}</button>
    </>}>
      <form id="onb-invite" onSubmit={submit} noValidate>
        <p className="text-muted">{t('onb.invite_help')}</p>
        <div className="row g-2">
          <div className="col-sm-4">{text('first_names', t('onb.first_names'), 'text', true)}</div>
          <div className="col-sm-4">{text('paternal_surname', t('onb.paternal_surname'), 'text', true)}</div>
          <div className="col-sm-4">{text('maternal_surname', t('onb.maternal_surname'))}</div>
          <div className="col-sm-4">
            <div className="mb-3">
              <label className="form-label" htmlFor="onb-doc-type">{t('onb.document_type')} *</label>
              <select id="onb-doc-type" className="form-select" value={form.document_type} onChange={set('document_type')}>
                {(options?.document_types ?? ['dni']).map((d) => <option key={d} value={d}>{t(`emp.doc_${d}`)}</option>)}
              </select>
            </div>
          </div>
          <div className="col-sm-4">{text('document_number', t('onb.document_number'), 'text', true)}</div>
          <div className="col-sm-4">{text('hire_date', t('onb.hire_date'), 'date', true)}</div>
          <div className="col-sm-6">{text('personal_email', t('onb.personal_email'), 'email', true)}</div>
          <div className="col-sm-6">{text('mobile_phone', t('onb.mobile_phone'), 'tel')}</div>
          <div className="col-sm-6">{select('legal_entity_id', t('onb.entity'), options?.legal_entities ?? [], true)}</div>
          <div className="col-sm-6">{select('contract_type_id', t('onb.contract_type'), options?.contract_types ?? [], true)}</div>
          <div className="col-sm-4">{select('job_profile_id', t('onb.job_profile'), options?.job_profiles ?? [])}</div>
          <div className="col-sm-4">{select('org_unit_id', t('onb.org_unit'), options?.org_units ?? [])}</div>
          <div className="col-sm-4">{select('site_id', t('onb.site'), options?.sites ?? [])}</div>
        </div>
      </form>
    </Modal>
  )
}

function ProcessPanel({ id, onClose, onChanged, toast }: { id: string; onClose: () => void; onChanged: () => void; toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [process, setProcess] = useState<OnboardingProcess | null>(null)
  const [review, setReview] = useState<PreboardingReview | null>(null)
  const [asking, setAsking] = useState<{ title: string; label?: string; run: (reason: string) => Promise<unknown> } | null>(null)

  const load = useCallback(async () => {
    const r = await api.get<{ data: OnboardingProcess }>(`/onboarding-processes/${id}`)
    setProcess(r.data)
    const submitted = r.data.preboarding && ['submitted', 'rejected'].includes(r.data.preboarding.status)
    if (r.data.status === 'preboarding' && submitted && can('onboarding.processes.review_preboarding')) {
      setReview((await api.get<{ data: PreboardingReview }>(`/onboarding-processes/${id}/preboarding`)).data)
    } else {
      setReview(null)
    }
  }, [id, can])
  useEffect(() => { void load().catch(() => toast(t('common.error_generic'), 'error')) }, [load, toast, t])

  async function run(action: () => Promise<unknown>, done: string) {
    try {
      await action()
      await load()
      onChanged()
      toast(done)
    } catch (err) {
      const { general } = formErrors(err, t)
      toast(general ?? t('common.error_generic'), 'error')
    }
  }
  const post = (path: string, body?: unknown) => api.post(`/onboarding-processes/${id}${path}`, body)
  const ask = (title: string, path: string, done: string) => setAsking({ title, run: (reason) => run(() => post(path, { reason }), done) })

  if (!process) return null
  const pb = process.preboarding
  const actions = process.allowed_actions

  return (
    <SidePanel wide title={process.person_name ?? t('onb.detail')} onClose={onClose} closeLabel={t('common.close')} footer={<div className="d-flex flex-wrap gap-2">
      {actions.includes('resend_invitation') && can('onboarding.processes.create') && <button type="button" className="btn btn-sec" onClick={() => void run(() => post('/resend-invitation'), t('onb.invited'))}>{t('onb.resend')}</button>}
      {actions.includes('confirm_hire') && can('onboarding.processes.start') && pb?.status === 'submitted' && <button type="button" className="btn btn-primary" onClick={() => void run(() => post('/confirm-hire'), t('onb.hired'))}>{t('onb.confirm_hire')}</button>}
      {actions.includes('pause') && can('onboarding.processes.create') && <button type="button" className="btn btn-sec" onClick={() => ask(t('onb.pause'), '/pause', t('onb.paused'))}>{t('onb.pause')}</button>}
      {actions.includes('resume') && can('onboarding.processes.create') && <button type="button" className="btn btn-sec" onClick={() => void run(() => post('/resume'), t('onb.resumed'))}>{t('onb.resume')}</button>}
      {actions.includes('complete') && can('onboarding.processes.complete') && <button type="button" className="btn btn-primary" onClick={() => void run(() => post('/complete'), t('onb.completed'))}>{t('onb.complete')}</button>}
      {actions.includes('cancel') && can('onboarding.processes.cancel') && <button type="button" className="btn btn-ter text-danger" onClick={() => ask(t('onb.cancel'), '/cancel', t('onb.cancelled'))}>{t('onb.cancel')}</button>}
    </div>}>
      <p>
        <span className={`st ${PROCESS_TONE[process.status]}`}>{t(`onb.status_${process.status}`)}</span>{' '}
        {t('onb.hire_on', { date: formatDate(locale, process.reference_date) })}
        {process.template_name && <> · {t('onb.template_used', { name: process.template_name })}</>}
      </p>
      {process.status_reason && <Notice tone="warn">{process.status_reason}</Notice>}
      {process.delayed && (
        <Notice tone="warn">
          <b>{t('onb.delayed_because')}</b>
          <ul className="mb-0">{process.delay_causes.map((c, i) => <li key={i}><DelayCauseText cause={c} /></li>)}</ul>
        </Notice>
      )}

      {pb && process.status === 'preboarding' && (
        <section className="mb-4" aria-labelledby="onb-pb">
          <h3 id="onb-pb" className="h6">{t('onb.preboarding')}</h3>
          <p>{t(`onb.pb_status_${pb.status}`)} · {t('onb.preboarding_progress', { pct: pb.completion })}</p>
          <ul className="list-unstyled">
            {pb.sections.map((s) => <li key={s.section}>{t(`onb.section_${s.section}`)}: {s.filled ? t(s.review ? `onb.review_${s.review}` : 'onb.filled') : t('onb.missing')}</li>)}
            <li>{t('onb.documents_count', { uploaded: pb.documents.uploaded, requested: pb.documents.requested })}</li>
          </ul>
          {review && <ReviewBlock processId={id} review={review} onDone={() => void load()} toast={toast} />}
        </section>
      )}

      {process.tasks && process.tasks.length > 0 && (
        <section aria-labelledby="onb-tasks">
          <h3 id="onb-tasks" className="h6">{t('onb.tasks_required', { done: process.required_done, total: process.required_total, pct: process.progress })}</h3>
          <table className="table table-sm">
            <thead><tr><th>{t('onb.task')}</th><th>{t('onb.assignee')}</th><th>{t('onb.due')}</th><th>{t('onb.status')}</th><th /></tr></thead>
            <tbody>
              {process.tasks.map((task) => (
                <tr key={task.id}>
                  <td>{task.title}{task.is_compliance && <span className="st in ms-1">{t('onb.compliance')}</span>}{!task.is_required && <small className="text-muted ms-1">{t('onb.optional')}</small>}</td>
                  <td>{task.assignee_name ?? t(`onb.assignee_${task.assignee_kind ?? 'hr'}`)}</td>
                  <td className={task.overdue ? 'text-danger' : ''}>{task.due_on ? formatDate(locale, task.due_on) : ''}</td>
                  <td>{t(`onb.task_${task.status}`)}</td>
                  <td className="text-end">
                    {process.status === 'in_progress' && ['pending', 'in_progress'].includes(task.status) && (task.mine || can('onboarding.processes.complete')) && (
                      <button type="button" className="btn btn-ter btn-sm" onClick={() => void run(() => post(`/tasks/${task.id}/complete`), t('onb.task_done'))}>{t('onb.mark_done')}</button>
                    )}
                    {process.status === 'in_progress' && ['pending', 'in_progress', 'blocked'].includes(task.status) && can('onboarding.processes.complete') && (
                      <button type="button" className="btn btn-ter btn-sm" onClick={() => ask(t('onb.skip'), `/tasks/${task.id}/skip`, t('onb.task_skipped_msg'))}>{t('onb.skip')}</button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}
      {process.checkpoints && process.checkpoints.length > 0 && (
        <section className="mt-4" aria-labelledby="onb-checkpoints">
          <h3 id="onb-checkpoints" className="h6">{t('onb.checkpoints')}</h3>
          <table className="table table-sm">
            <thead><tr><th>{t('onb.checkpoint')}</th><th>{t('onb.due')}</th><th>{t('onb.status')}</th><th /></tr></thead>
            <tbody>
              {process.checkpoints.map((c) => (
                <tr key={c.id}>
                  <td>{t('onb.checkpoint_day', { day: c.day_offset })}{c.notes && <div className="sub2">{c.notes}</div>}</td>
                  <td className={c.overdue ? 'text-danger' : ''}>{formatDate(locale, c.due_on)}</td>
                  <td>{c.status === 'held' ? t('onb.checkpoint_held', { who: c.held_by_name ?? '' }) : t(`onb.checkpoint_${c.status}`)}</td>
                  <td className="text-end">
                    {c.status === 'pending' && ['in_progress', 'paused'].includes(process.status) && (
                      <button type="button" className="btn btn-ter btn-sm" onClick={() => setAsking({ title: t('onb.checkpoint_record', { day: c.day_offset }), label: t('onb.checkpoint_notes'),
                        run: (notes) => run(() => post(`/checkpoints/${c.id}/hold`, { notes }), t('onb.checkpoint_saved')) })}>{t('onb.checkpoint_record_short')}</button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}
      {asking && <ReasonModal title={asking.title} label={asking.label} onClose={() => setAsking(null)} onSubmit={async (reason) => { await asking.run(reason); setAsking(null) }} />}
    </SidePanel>
  )
}

function ReviewBlock({ processId, review, onDone, toast }: { processId: string; review: PreboardingReview; onDone: () => void; toast: Toast }) {
  const { t } = useT()
  const [observing, setObserving] = useState<{ title: string; path: string; body: Record<string, string> } | null>(null)
  const decide = async (path: string, body: Record<string, string>) => {
    try {
      await api.post(`/onboarding-processes/${processId}${path}`, body)
      onDone()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('common.error_generic'), 'error')
    }
  }
  const value = (s: Section): string => {
    if (s === 'personal') return [review.personal?.birth_date, review.personal?.address?.address].filter(Boolean).join(' · ')
    const v = s === 'bank_account' ? review.bank_account : review.emergency_contact
    return v ? Object.values(v).filter(Boolean).join(' · ') : ''
  }
  const buttons = (state: string | undefined, path: string, extra: Record<string, string>, title: string) => state === 'approved' ? <span className="st ok">{t('onb.review_approved')}</span> : (
    <span className="d-inline-flex gap-1">
      <button type="button" className="btn btn-ter btn-sm" onClick={() => void decide(path, { ...extra, decision: 'approve' })}>{t('onb.approve')}</button>
      <button type="button" className="btn btn-ter btn-sm" onClick={() => setObserving({ title, path, body: extra })}>{t('onb.observe')}</button>
    </span>
  )

  return (
    <div className="card p-3 mb-3">
      <p className="text-muted small">{t('onb.review_help')}</p>
      {SECTIONS.filter((s) => (s === 'bank_account' ? review.bank_account : s === 'personal' ? review.personal : review.emergency_contact)).map((s) => (
        <div key={s} className="d-flex justify-content-between align-items-center border-bottom py-2">
          <div><b>{t(`onb.section_${s}`)}</b><div className="small">{value(s)}</div>{review.review[s]?.status === 'observed' && <div className="small text-danger">{review.review[s]?.reason}</div>}</div>
          {buttons(review.review[s]?.status, '/preboarding/review', { section: s }, t(`onb.section_${s}`))}
        </div>
      ))}
      {review.documents.map((d) => (
        <div key={d.id} className="d-flex justify-content-between align-items-center border-bottom py-2">
          <div><b>{d.title}</b> <small className="text-muted">{t(`onb.doc_${d.status}`)}</small>{d.observation && <div className="small text-danger">{d.observation}</div>}</div>
          <span className="d-inline-flex gap-1">
            {d.status !== 'requested' && <a className="btn btn-ter btn-sm" href={`/api/v1/onboarding-processes/${processId}/preboarding/documents/${d.id}/file`}>{t('onb.view_file')}</a>}
            {d.status === 'uploaded' && buttons(undefined, `/preboarding/documents/${d.id}/review`, {}, d.title)}
            {d.status === 'approved' && <span className="st ok">{t('onb.review_approved')}</span>}
          </span>
        </div>
      ))}
      {observing && <ReasonModal title={t('onb.observe_title', { item: observing.title })} onClose={() => setObserving(null)} onSubmit={async (reason) => { await decide(observing.path, { ...observing.body, decision: 'observe', reason }); setObserving(null) }} />}
    </div>
  )
}
