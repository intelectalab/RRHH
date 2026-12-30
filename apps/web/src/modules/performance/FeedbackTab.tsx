'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Modal } from '@/ui/components/Modal'
import { EmptyState } from '@/ui/components/States'
import { FEEDBACK_KINDS, FEEDBACK_VISIBILITIES, type Feedback, type FeedbackKind, type FeedbackRequest, type FeedbackVisibility } from './conversations'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type Person = { employment_id: string; display_name: string }

/**
 * FBK-3 · Feedback continuo: recibido, dado y del equipo (según la visibilidad que aplica la API), solicitudes por
 * responder y enviadas, dar y pedir feedback. El autor no llega si el feedback es anónimo.
 */
export function FeedbackTab({ toast, openRequest }: { toast: Toast; openRequest?: string | null }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [box, setBox] = useState<'received' | 'given' | 'team'>('received')
  const [rows, setRows] = useState<Feedback[] | null>(null)
  const [requests, setRequests] = useState<FeedbackRequest[]>([])
  const [sent, setSent] = useState<FeedbackRequest[]>([])
  const [giving, setGiving] = useState<{ request?: FeedbackRequest } | null>(null)
  const [asking, setAsking] = useState(false)
  const [declining, setDeclining] = useState<FeedbackRequest | null>(null)

  const load = useCallback(() => {
    void api.get<{ data: Feedback[] }>(`/feedback?filter[box]=${box}`).then((r) => setRows(r.data)).catch(loadFailed(() => setRows([])))
    void api.get<{ data: FeedbackRequest[] }>('/feedback-requests?filter[box]=received').then((r) => setRequests(r.data)).catch(loadFailed(() => setRequests([])))
    void api.get<{ data: FeedbackRequest[] }>('/feedback-requests?filter[box]=sent').then((r) => setSent(r.data)).catch(loadFailed(() => setSent([])))
  }, [box])
  useEffect(load, [load])
  useEffect(() => {
    const r = openRequest ? requests.find((x) => x.id === openRequest && x.allowed_actions.includes('answer')) : undefined
    if (r) setGiving({ request: r })
  }, [openRequest, requests])

  const pending = requests.filter((r) => r.status === 'pending')
  const canCreate = can('performance.feedback.create')

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {canCreate && (
        <div className="d-flex gap-2">
          <button type="button" className="btn btn-primary" onClick={() => setGiving({})}>{t('fbk.give')}</button>
          <button type="button" className="btn btn-sec" onClick={() => setAsking(true)}>{t('fbk.ask')}</button>
        </div>
      )}

      {pending.length > 0 && (
        <section className="card" style={{ padding: 16 }} aria-labelledby="fbk-pending">
          <h2 id="fbk-pending" className="h6">{t('fbk.pending_title', { count: pending.length })}</h2>
          <ul className="list-unstyled mb-0">
            {pending.map((r) => (
              <li key={r.id} className="mb-2">
                <b>{r.requester_name}</b> · {t('fbk.about', { name: r.about_name })}: {r.question}
                {r.due_on && <small className="text-muted ms-1">{t('fbk.due', { date: formatDate(locale, r.due_on) })}</small>}
                <span className="ms-2">
                  <button type="button" className="btn btn-sec btn-sm" onClick={() => setGiving({ request: r })}>{t('fbk.answer')}</button>
                  <button type="button" className="btn btn-ter btn-sm ms-1" onClick={() => setDeclining(r)}>{t('fbk.decline')}</button>
                </span>
              </li>
            ))}
          </ul>
        </section>
      )}

      <div className="d-flex gap-2 align-items-end">
        <div>
          <label className="form-label" htmlFor="fbk-box">{t('fbk.box')}</label>
          <select id="fbk-box" className="form-select" value={box} onChange={(e) => setBox(e.target.value as 'received' | 'given' | 'team')}>
            <option value="received">{t('fbk.box_received')}</option>
            <option value="given">{t('fbk.box_given')}</option>
            {can('performance.feedback.view_team') && <option value="team">{t('fbk.box_team')}</option>}
          </select>
        </div>
      </div>
      {rows === null ? <span className="esq" style={{ width: 240 }} /> : rows.length === 0 ? <EmptyState title={t('fbk.empty_title')} text={t('fbk.empty_text')} /> : (
        <ul className="list-unstyled">
          {rows.map((f) => (
            <li key={f.id} className="card mb-2" style={{ padding: 12 }}>
              <div className="d-flex flex-wrap gap-2 align-items-center">
                <span className="st in">{t(`fbk.kind_${f.kind}`)}</span>
                <b>{box === 'received' ? (f.author_name ?? t('fbk.anonymous')) : t('fbk.about', { name: f.about_name })}</b>
                {box !== 'received' && f.author_name && !f.is_mine && <small className="text-muted">{t('fbk.by', { name: f.author_name })}</small>}
                <small className="text-muted">{formatDate(locale, f.created_at)} · {t(`fbk.vis_${f.visibility}`)}</small>
              </div>
              <p className="mb-1 mt-1">{f.content}</p>
              {(f.competency_name || f.goal_title) && <small className="text-muted">{[f.competency_name, f.goal_title].filter(Boolean).join(' · ')}</small>}
            </li>
          ))}
        </ul>
      )}

      {sent.length > 0 && (
        <section aria-labelledby="fbk-sent">
          <h2 id="fbk-sent" className="h6">{t('fbk.sent_title')}</h2>
          <table className="table table-sm">
            <thead><tr><th>{t('fbk.asked')}</th><th>{t('fbk.question')}</th><th>{t('fbk.status')}</th></tr></thead>
            <tbody>
              {sent.map((r) => (
                <tr key={r.id}><td>{r.asked_name}</td><td>{r.question}</td><td>{t(`fbk.req_${r.status}`)}{r.decline_reason ? ` · ${r.decline_reason}` : ''}</td></tr>
              ))}
            </tbody>
          </table>
        </section>
      )}

      {giving && <GiveModal request={giving.request} onClose={() => setGiving(null)} onSaved={() => { setGiving(null); load(); toast(t('fbk.given')) }} toast={toast} />}
      {asking && <AskModal onClose={() => setAsking(false)} onSaved={() => { setAsking(false); load(); toast(t('fbk.asked_ok')) }} toast={toast} />}
      {declining && <DeclineModal request={declining} onClose={() => setDeclining(null)} onSaved={() => { setDeclining(null); load(); toast(t('fbk.declined')) }} toast={toast} />}
    </div>
  )
}

function usePeople() {
  const [people, setPeople] = useState<Person[]>([])
  useEffect(() => { void api.get<{ data: Person[] }>('/directory?per_page=100').then((r) => setPeople(r.data)).catch(loadFailed(() => setPeople([]))) }, [])
  return people
}

function GiveModal({ request, onClose, onSaved, toast }: { request?: FeedbackRequest; onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const people = usePeople()
  const [about, setAbout] = useState(request?.about_employment_id ?? '')
  const [kind, setKind] = useState<FeedbackKind>('praise')
  const [visibility, setVisibility] = useState<FeedbackVisibility>('recipient')
  const [content, setContent] = useState('')
  const [anonymous, setAnonymous] = useState(false)
  const [errors, setErrors] = useState<Record<string, string>>({})

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setErrors({})
    try {
      await api.post('/feedback', { about_employment_id: request ? undefined : about || null, feedback_request_id: request?.id, kind, visibility, content: content.trim(), is_anonymous: anonymous })
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }

  return (
    <Modal title={t(request ? 'fbk.answer' : 'fbk.give')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="fbk-give" className="btn btn-primary">{t('common.save')}</button>
    </>}>
      <form id="fbk-give" onSubmit={(e) => void submit(e)} noValidate>
        {request ? <p><b>{request.requester_name}</b>: {request.question}</p> : (
          <div className="mb-2">
            <label className="form-label" htmlFor="fbk-about">{t('fbk.to')} *</label>
            <select id="fbk-about" className={`form-select${errors.about_employment_id ? ' is-invalid' : ''}`} value={about} onChange={(e) => setAbout(e.target.value)}>
              <option value="">{t('fbk.choose')}</option>
              {people.map((p) => <option key={p.employment_id} value={p.employment_id}>{p.display_name}</option>)}
            </select>
            {errors.about_employment_id && <div className="invalid-feedback" role="alert">{errors.about_employment_id}</div>}
          </div>
        )}
        <div className="row g-2">
          <div className="col-sm-6 mb-2">
            <label className="form-label" htmlFor="fbk-kind">{t('fbk.kind')}</label>
            <select id="fbk-kind" className="form-select" value={kind} onChange={(e) => setKind(e.target.value as FeedbackKind)}>
              {FEEDBACK_KINDS.map((k) => <option key={k} value={k}>{t(`fbk.kind_${k}`)}</option>)}
            </select>
          </div>
          <div className="col-sm-6 mb-2">
            <label className="form-label" htmlFor="fbk-vis">{t('fbk.visibility')}</label>
            <select id="fbk-vis" className="form-select" value={visibility} onChange={(e) => setVisibility(e.target.value as FeedbackVisibility)}>
              {FEEDBACK_VISIBILITIES.map((v) => <option key={v} value={v}>{t(`fbk.vis_${v}`)}</option>)}
            </select>
          </div>
        </div>
        <label className="form-label" htmlFor="fbk-content">{t('fbk.content')} *</label>
        <textarea id="fbk-content" rows={4} className={`form-control${errors.content ? ' is-invalid' : ''}`} value={content} onChange={(e) => setContent(e.target.value)} />
        {errors.content && <div className="invalid-feedback" role="alert">{errors.content}</div>}
        <div className="form-check mt-2">
          <input id="fbk-anon" type="checkbox" className={`form-check-input${errors.is_anonymous ? ' is-invalid' : ''}`} checked={anonymous} onChange={(e) => setAnonymous(e.target.checked)} aria-describedby="fbk-anon-help" />
          <label className="form-check-label" htmlFor="fbk-anon">{t('fbk.anonymous_option')}</label>
          <div id="fbk-anon-help" className="form-text">{t('fbk.anonymous_help')}</div>
          {errors.is_anonymous && <div className="invalid-feedback" role="alert">{errors.is_anonymous}</div>}
        </div>
      </form>
    </Modal>
  )
}

function AskModal({ onClose, onSaved, toast }: { onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const people = usePeople()
  const [asked, setAsked] = useState('')
  const [question, setQuestion] = useState('')
  const [due, setDue] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setErrors({})
    try {
      await api.post('/feedback-requests', { asked_employment_id: asked || null, question: question.trim(), due_on: due || null })
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }

  return (
    <Modal title={t('fbk.ask')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="fbk-ask" className="btn btn-primary">{t('common.save')}</button>
    </>}>
      <form id="fbk-ask" onSubmit={(e) => void submit(e)} noValidate>
        <div className="mb-2">
          <label className="form-label" htmlFor="fbk-asked">{t('fbk.asked')} *</label>
          <select id="fbk-asked" className={`form-select${errors.asked_employment_id || errors.asked_user_id ? ' is-invalid' : ''}`} value={asked} onChange={(e) => setAsked(e.target.value)}>
            <option value="">{t('fbk.choose')}</option>
            {people.map((p) => <option key={p.employment_id} value={p.employment_id}>{p.display_name}</option>)}
          </select>
          {(errors.asked_employment_id || errors.asked_user_id) && <div className="invalid-feedback" role="alert">{errors.asked_employment_id ?? errors.asked_user_id}</div>}
        </div>
        <label className="form-label" htmlFor="fbk-question">{t('fbk.question')} *</label>
        <textarea id="fbk-question" rows={3} className={`form-control${errors.question ? ' is-invalid' : ''}`} value={question} onChange={(e) => setQuestion(e.target.value)} />
        {errors.question && <div className="invalid-feedback" role="alert">{errors.question}</div>}
        <label className="form-label mt-2" htmlFor="fbk-due">{t('fbk.due_on')}</label>
        <input id="fbk-due" type="date" className={`form-control${errors.due_on ? ' is-invalid' : ''}`} value={due} onChange={(e) => setDue(e.target.value)} />
        {errors.due_on && <div className="invalid-feedback" role="alert">{errors.due_on}</div>}
      </form>
    </Modal>
  )
}

function DeclineModal({ request, onClose, onSaved, toast }: { request: FeedbackRequest; onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const [reason, setReason] = useState('')
  async function submit() {
    try {
      await api.post(`/feedback-requests/${request.id}/decline`, { reason: reason.trim() })
      onSaved()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('common.error_generic'), 'error')
    }
  }
  return (
    <Modal title={t('fbk.decline')} size="s" onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="button" className="btn btn-primary" disabled={reason.trim().length < 3} onClick={() => void submit()}>{t('common.save')}</button>
    </>}>
      <label className="form-label" htmlFor="fbk-decline">{t('fbk.decline_reason')} *</label>
      <textarea id="fbk-decline" className="form-control" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
    </Modal>
  )
}
