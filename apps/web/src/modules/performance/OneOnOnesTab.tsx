'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate, formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Modal } from '@/ui/components/Modal'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { CADENCES, MEETING_TONE, type Cadence, type ItemKind, type OneOnOneItem, type OneOnOneMeeting, type OneOnOneSeries } from './conversations'

type Toast = (text: string, kind?: 'ok' | 'error') => void

/**
 * FBK-1 · FBK-2 · Reuniones 1:1: series donde participo (como jefe o colaborador), con la próxima reunión, su agenda,
 * notas (las privadas solo las ve su autor; lo filtra la API) y compromisos. Los compromisos abiertos de reuniones
 * anteriores aparecen en la agenda de la siguiente.
 */
export function OneOnOnesTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<OneOnOneSeries[] | null>(null)
  const [creating, setCreating] = useState(false)
  const [meeting, setMeeting] = useState<string | null>(null)
  const [series, setSeries] = useState<string | null>(null)
  const load = useCallback(() => { void api.get<{ data: OneOnOneSeries[] }>('/one-on-one-series').then((r) => setRows(r.data)).catch(loadFailed(() => setRows([]))) }, [])
  useEffect(load, [load])

  return (
    <div style={{ display: 'grid', gap: 12 }}>
      {can('performance.one_on_ones.create') && can('people.team.view') && (
        <div><button type="button" className="btn btn-primary" onClick={() => setCreating(true)}>{t('conv.new_series')}</button></div>
      )}
      {rows === null ? <span className="esq" style={{ width: 240 }} /> : rows.length === 0 ? (
        <EmptyState title={t('conv.series_empty_title')} text={t('conv.series_empty_text')} />
      ) : (
        <table className="table table-sm">
          <thead><tr><th>{t('conv.with')}</th><th>{t('conv.cadence')}</th><th>{t('conv.next_meeting')}</th><th>{t('conv.last_held')}</th><th>{t('conv.open_commitments')}</th><th /></tr></thead>
          <tbody>
            {rows.map((s) => (
              <tr key={s.id}>
                <td><b>{s.my_role === 'manager' ? s.report_name : s.manager_name}</b> <small className="text-muted">{t(`conv.role_${s.my_role}`)}</small>{!s.is_active && <span className="st gr ms-1">{t('conv.closed')}</span>}</td>
                <td>{s.cadence === 'custom' ? t('conv.cadence_custom_days', { days: s.cadence_days ?? 0 }) : t(`conv.cadence_${s.cadence}`)}</td>
                <td>{formatDateTime(locale, s.next_meeting_at)}</td>
                <td>{formatDate(locale, s.last_held_at)}</td>
                <td>{s.open_commitments}</td>
                <td className="text-end d-flex gap-1 justify-content-end">
                  {s.next_meeting_id && <button type="button" className="btn btn-sec btn-sm" onClick={() => setMeeting(s.next_meeting_id)}>{t('conv.open_meeting')}</button>}
                  <button type="button" className="btn btn-ter btn-sm" onClick={() => setSeries(s.id)}>{t('conv.history')}</button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {creating && <NewSeriesModal onClose={() => setCreating(false)} onSaved={() => { setCreating(false); load(); toast(t('conv.series_created')) }} toast={toast} />}
      {meeting && <MeetingPanel id={meeting} onClose={() => setMeeting(null)} onChanged={load} toast={toast} />}
      {series && <SeriesPanel id={series} onClose={() => setSeries(null)} onOpen={(id) => { setSeries(null); setMeeting(id) }} onChanged={load} toast={toast} />}
    </div>
  )
}

function NewSeriesModal({ onClose, onSaved, toast }: { onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const [team, setTeam] = useState<Array<{ id: string; person_name: string | null }>>([])
  const [report, setReport] = useState('')
  const [cadence, setCadence] = useState<Cadence>('biweekly')
  const [days, setDays] = useState('')
  const [first, setFirst] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  useEffect(() => { void api.get<{ data: Array<{ id: string; person_name: string | null }> }>('/my-team?per_page=200').then((r) => setTeam(r.data)).catch(loadFailed(() => setTeam([]))) }, [])

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setErrors({})
    try {
      await api.post('/one-on-one-series', { report_employment_id: report, cadence, cadence_days: cadence === 'custom' ? Number(days) : null, first_meeting_at: first ? new Date(first).toISOString() : '' })
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }

  return (
    <Modal title={t('conv.new_series')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="conv-series" className="btn btn-primary">{t('common.save')}</button>
    </>}>
      <form id="conv-series" onSubmit={submit} noValidate>
        <div className="mb-2">
          <label className="form-label" htmlFor="conv-report">{t('conv.report')} *</label>
          <select id="conv-report" className={`form-select${errors.report_employment_id ? ' is-invalid' : ''}`} value={report} onChange={(e) => setReport(e.target.value)}>
            <option value="">{t('conv.choose')}</option>
            {team.map((m) => <option key={m.id} value={m.id}>{m.person_name ?? ''}</option>)}
          </select>
          {errors.report_employment_id && <div className="invalid-feedback" role="alert">{errors.report_employment_id}</div>}
        </div>
        <div className="row g-2">
          <div className="col-sm-6 mb-2">
            <label className="form-label" htmlFor="conv-cadence">{t('conv.cadence')} *</label>
            <select id="conv-cadence" className="form-select" value={cadence} onChange={(e) => setCadence(e.target.value as Cadence)}>
              {CADENCES.map((c) => <option key={c} value={c}>{t(`conv.cadence_${c}`)}</option>)}
            </select>
          </div>
          {cadence === 'custom' && (
            <div className="col-sm-6 mb-2">
              <label className="form-label" htmlFor="conv-days">{t('conv.cadence_days')} *</label>
              <input id="conv-days" type="number" min={1} max={180} className={`form-control${errors.cadence_days ? ' is-invalid' : ''}`} value={days} onChange={(e) => setDays(e.target.value)} />
              {errors.cadence_days && <div className="invalid-feedback" role="alert">{errors.cadence_days}</div>}
            </div>
          )}
        </div>
        <div className="mb-2">
          <label className="form-label" htmlFor="conv-first">{t('conv.first_meeting')} *</label>
          <input id="conv-first" type="datetime-local" className={`form-control${errors.first_meeting_at ? ' is-invalid' : ''}`} value={first} onChange={(e) => setFirst(e.target.value)} />
          {errors.first_meeting_at && <div className="invalid-feedback" role="alert">{errors.first_meeting_at}</div>}
        </div>
      </form>
    </Modal>
  )
}

function SeriesPanel({ id, onClose, onOpen, onChanged, toast }: { id: string; onClose: () => void; onOpen: (meetingId: string) => void; onChanged: () => void; toast: Toast }) {
  const { t, locale } = useT()
  const [series, setSeries] = useState<OneOnOneSeries | null>(null)
  const [reason, setReason] = useState('')
  const load = useCallback(() => { void api.get<{ data: OneOnOneSeries }>(`/one-on-one-series/${id}`).then((r) => setSeries(r.data)).catch(() => toast(t('common.error_generic'), 'error')) }, [id, toast, t])
  useEffect(load, [load])

  async function close() {
    try {
      await api.post(`/one-on-one-series/${id}/close`, { reason: reason.trim() })
      load()
      onChanged()
      toast(t('conv.series_closed'))
    } catch (err) {
      toast(formErrors(err, t).general ?? t('common.error_generic'), 'error')
    }
  }

  return (
    <SidePanel title={series ? (series.my_role === 'manager' ? series.report_name : series.manager_name) : t('conv.history')} onClose={onClose} closeLabel={t('common.close')}>
      {!series ? <span className="esq" style={{ width: 200 }} /> : (
        <>
          {!series.is_active && <p className="text-muted">{t('conv.closed_reason', { reason: series.closed_reason ?? '' })}</p>}
          <table className="table table-sm">
            <thead><tr><th>{t('conv.date')}</th><th>{t('conv.status')}</th><th /></tr></thead>
            <tbody>
              {(series.meetings ?? []).map((m) => (
                <tr key={m.id}>
                  <td>{formatDateTime(locale, m.scheduled_at)}</td>
                  <td><span className={`st ${MEETING_TONE[m.status]}`}>{t(`conv.meeting_${m.status}`)}</span></td>
                  <td className="text-end"><button type="button" className="btn btn-ter btn-sm" onClick={() => onOpen(m.id)}>{t('conv.open_meeting')}</button></td>
                </tr>
              ))}
            </tbody>
          </table>
          {series.allowed_actions.includes('close') && (
            <div className="border-top pt-2">
              <label className="form-label" htmlFor="conv-close-reason">{t('conv.close_reason')}</label>
              <input id="conv-close-reason" className="form-control mb-2" value={reason} onChange={(e) => setReason(e.target.value)} />
              <button type="button" className="btn btn-sec" disabled={reason.trim().length < 3} onClick={() => void close()}>{t('conv.close_series')}</button>
            </div>
          )}
        </>
      )}
    </SidePanel>
  )
}

function MeetingPanel({ id, onClose, onChanged, toast }: { id: string; onClose: () => void; onChanged: () => void; toast: Toast }) {
  const { t, locale } = useT()
  const [m, setM] = useState<OneOnOneMeeting | null>(null)
  const [kind, setKind] = useState<ItemKind>('topic')
  const [content, setContent] = useState('')
  const [isPrivate, setIsPrivate] = useState(false)
  const [owner, setOwner] = useState('')
  const [due, setDue] = useState('')
  const [notes, setNotes] = useState('')
  const [cancelReason, setCancelReason] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const load = useCallback(async () => {
    const r = await api.get<{ data: OneOnOneMeeting }>(`/one-on-ones/${id}`)
    setM(r.data)
    setNotes(r.data.shared_notes ?? '')
  }, [id])
  useEffect(() => { void load().catch(() => toast(t('common.error_generic'), 'error')) }, [load, toast, t])

  async function run(fn: () => Promise<unknown>, done: string) {
    setErrors({})
    try {
      await fn()
      await load()
      onChanged()
      toast(done)
      return true
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
      return false
    }
  }
  async function add(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const ok = await run(() => api.post(`/one-on-ones/${id}/items`, { kind, content: content.trim(), is_private: isPrivate, owner_employment_id: kind === 'commitment' && owner ? owner : null, due_on: kind === 'commitment' ? due || null : null }), t('conv.item_added'))
    if (ok) { setContent(''); setIsPrivate(false); setDue('') }
  }

  if (!m) return <SidePanel title={t('conv.meeting')} onClose={onClose} closeLabel={t('common.close')}><span className="esq" style={{ width: 200 }} /></SidePanel>
  const open = m.status === 'scheduled' && m.allowed_actions.length > 0
  const itemsOf = (k: ItemKind) => m.items.filter((i) => i.kind === k)

  return (
    <SidePanel wide title={t('conv.meeting_title', { manager: m.manager_name, report: m.report_name })} onClose={onClose} closeLabel={t('common.close')}>
      <p className="mb-2">{formatDateTime(locale, m.scheduled_at)} · <span className={`st ${MEETING_TONE[m.status]}`}>{t(`conv.meeting_${m.status}`)}</span></p>
      {m.cancellation_reason && <p className="text-muted">{t('conv.cancelled_reason', { reason: m.cancellation_reason })}</p>}

      {m.carried_commitments.length > 0 && (
        <section aria-labelledby="conv-carried" className="mb-3">
          <h3 id="conv-carried" className="h6">{t('conv.carried')}</h3>
          <ItemList items={m.carried_commitments} onAction={(i, a) => void run(() => api.post(`/one-on-one-items/${i.id}/${a}`), t('conv.commitment_updated'))} />
        </section>
      )}
      {(['topic', 'note', 'commitment'] as ItemKind[]).map((k) => (
        <section key={k} aria-labelledby={`conv-${k}`} className="mb-3">
          <h3 id={`conv-${k}`} className="h6">{t(`conv.kind_${k}_plural`)}</h3>
          {itemsOf(k).length === 0 ? <p className="text-muted small">{t('conv.none')}</p> : (
            <ItemList items={itemsOf(k)} onAction={(i, a) => void run(() => api.post(`/one-on-one-items/${i.id}/${a}`), t('conv.commitment_updated'))} />
          )}
        </section>
      ))}

      {open && (
        <form onSubmit={(e) => void add(e)} noValidate className="border-top pt-2 mb-3">
          <div className="row g-2">
            <div className="col-sm-4">
              <label className="form-label" htmlFor="conv-kind">{t('conv.kind')}</label>
              <select id="conv-kind" className="form-select" value={kind} onChange={(e) => setKind(e.target.value as ItemKind)}>
                {(['topic', 'note', 'commitment'] as ItemKind[]).map((k) => <option key={k} value={k}>{t(`conv.kind_${k}`)}</option>)}
              </select>
            </div>
            {kind === 'commitment' && (
              <>
                <div className="col-sm-4">
                  <label className="form-label" htmlFor="conv-owner">{t('conv.owner')}</label>
                  <select id="conv-owner" className={`form-select${errors.owner_employment_id ? ' is-invalid' : ''}`} value={owner} onChange={(e) => setOwner(e.target.value)}>
                    <option value={m.report_employment_id}>{m.report_name}</option>
                    <option value={m.manager_employment_id}>{m.manager_name}</option>
                  </select>
                </div>
                <div className="col-sm-4">
                  <label className="form-label" htmlFor="conv-due">{t('conv.due_on')} *</label>
                  <input id="conv-due" type="date" className={`form-control${errors.due_on ? ' is-invalid' : ''}`} value={due} onChange={(e) => setDue(e.target.value)} />
                  {errors.due_on && <div className="invalid-feedback" role="alert">{errors.due_on}</div>}
                </div>
              </>
            )}
          </div>
          <label className="form-label mt-2" htmlFor="conv-content">{t('conv.content')} *</label>
          <textarea id="conv-content" rows={2} className={`form-control${errors.content ? ' is-invalid' : ''}`} value={content} onChange={(e) => setContent(e.target.value)} />
          {errors.content && <div className="invalid-feedback" role="alert">{errors.content}</div>}
          <div className="form-check my-2">
            <input id="conv-private" type="checkbox" className="form-check-input" checked={isPrivate} onChange={(e) => setIsPrivate(e.target.checked)} aria-describedby="conv-private-help" />
            <label className="form-check-label" htmlFor="conv-private">{t('conv.private')}</label>
            <div id="conv-private-help" className="form-text">{t('conv.private_help')}</div>
          </div>
          <button type="submit" className="btn btn-sec btn-sm" disabled={content.trim().length < 2}>{t('conv.add')}</button>
        </form>
      )}

      <section aria-labelledby="conv-notes">
        <h3 id="conv-notes" className="h6">{t('conv.shared_notes')}</h3>
        {open && m.allowed_actions.includes('complete') ? (
          <>
            <textarea id="conv-notes-text" aria-labelledby="conv-notes" rows={3} className="form-control mb-2" value={notes} onChange={(e) => setNotes(e.target.value)} />
            <div className="d-flex flex-wrap gap-2 align-items-end">
              <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post(`/one-on-ones/${id}/complete`, { shared_notes: notes.trim() || null }), t('conv.meeting_done'))}>{t('conv.complete')}</button>
              <input aria-label={t('conv.cancel_reason')} placeholder={t('conv.cancel_reason')} className="form-control" style={{ maxWidth: 240 }} value={cancelReason} onChange={(e) => setCancelReason(e.target.value)} />
              <button type="button" className="btn btn-ter" disabled={cancelReason.trim().length < 3} onClick={() => void run(() => api.post(`/one-on-ones/${id}/cancel`, { reason: cancelReason.trim() }), t('conv.meeting_cancelled'))}>{t('conv.cancel_meeting')}</button>
            </div>
          </>
        ) : <p>{m.shared_notes ?? t('conv.none')}</p>}
        {m.held_by_name && <small className="text-muted">{t('conv.held_by', { name: m.held_by_name, date: formatDateTime(locale, m.held_at) })}</small>}
      </section>
    </SidePanel>
  )
}

function ItemList({ items, onAction }: { items: OneOnOneItem[]; onAction: (item: OneOnOneItem, action: 'complete' | 'drop') => void }) {
  const { t, locale } = useT()
  return (
    <ul className="list-unstyled mb-0">
      {items.map((i) => (
        <li key={i.id} className="mb-1">
          {i.content}
          {i.is_private && <span className="st gr ms-1">{t('conv.private_badge')}</span>}
          <small className="text-muted ms-1">{i.author_name ?? ''}</small>
          {i.kind === 'commitment' && (
            <small className="ms-1">
              {t('conv.commitment_meta', { owner: i.owner_name ?? '', date: formatDate(locale, i.due_on) })}
              {' · '}<span className={`st ${i.status === 'done' ? 'ok' : i.overdue ? 'er' : i.status === 'dropped' ? 'gr' : 'wa'}`}>{i.overdue ? t('conv.overdue') : t(`conv.commitment_${i.status}`)}</span>
            </small>
          )}
          {i.allowed_actions.map((a) => <button key={a} type="button" className="btn btn-ter btn-sm ms-1" onClick={() => onAction(i, a)}>{t(`conv.commitment_${a}`)}</button>)}
        </li>
      ))}
    </ul>
  )
}

/** FBK-2 · Mis compromisos abiertos de reuniones 1:1. */
export function MyCommitmentsTab({ toast }: { toast: Toast }) {
  const { t } = useT()
  const [rows, setRows] = useState<OneOnOneItem[] | null>(null)
  const load = useCallback(() => { void api.get<{ data: OneOnOneItem[] }>('/me/one-on-one-commitments').then((r) => setRows(r.data)).catch(loadFailed(() => setRows([]))) }, [])
  useEffect(load, [load])
  async function act(i: OneOnOneItem, a: 'complete' | 'drop') {
    try {
      await api.post(`/one-on-one-items/${i.id}/${a}`)
      load()
      toast(t('conv.commitment_updated'))
    } catch (err) {
      toast(formErrors(err, t).general ?? t('common.error_generic'), 'error')
    }
  }
  if (rows === null) return <span className="esq" style={{ width: 240 }} />
  return rows.length === 0 ? <EmptyState title={t('conv.commitments_empty_title')} text={t('conv.commitments_empty_text')} /> : <ItemList items={rows} onAction={(i, a) => void act(i, a)} />
}
