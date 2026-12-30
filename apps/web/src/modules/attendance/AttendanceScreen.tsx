'use client'

import { useCallback, useEffect, useState, type FormEvent, type ReactNode } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Modal } from '@/ui/components/Modal'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import {
  DAY_STATUSES, DAY_TONE, hm,
  type AttendanceCorrection, type AttendanceDashboard, type AttendanceDay, type AttendanceIncident, type LegalRegisterRow,
} from './attendance'

type Toast = (text: string, kind?: 'ok' | 'error') => void

/**
 * Tiempo → Asistencia (ASI-8, ASI-9, ASI-10). Tablero del día por sede, días calculados por la API, incidencias
 * con su justificación, regularizaciones por decidir y registro de control de asistencia para inspección. El
 * navegador no calcula horas, tardanzas ni faltas (regla 11): las muestra tal como las entrega el servidor, que
 * también aplica el alcance (propio, equipo u organización).
 */
export function AttendanceScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState('today')
  const items = [
    { id: 'today', label: t('atc.tab_today'), content: <TodayTab /> },
    { id: 'days', label: t('atc.tab_days'), content: <DaysTab toast={toast} /> },
    { id: 'incidents', label: t('atc.tab_incidents'), content: <IncidentsTab /> },
    { id: 'corrections', label: t('atc.tab_corrections'), content: <CorrectionsTab toast={toast} /> },
    ...(can('time.attendance_days.export_legal') ? [{ id: 'register', label: t('atc.tab_register'), content: <RegisterTab /> }] : []),
  ]

  return (
    <>
      <PageHeader title={t('atc.title')} sub={t('atc.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs items={items} value={tab} onChange={setTab} label={t('atc.title')} />
      </main>
      {toastNode}
    </>
  )
}

function TodayTab() {
  const { t } = useT()
  const [data, setData] = useState<AttendanceDashboard | null>(null)
  const [failed, setFailed] = useState(false)
  const load = useCallback(async () => {
    try {
      setData((await api.get<{ data: AttendanceDashboard }>('/attendance-dashboard')).data)
      setFailed(false)
    } catch {
      setFailed(true)
    }
  }, [])
  useEffect(() => {
    void load()
    const timer = window.setInterval(() => { void load() }, 120_000)
    return () => window.clearInterval(timer)
  }, [load])

  if (failed) return <p role="alert">{t('atc.load_error')}</p>
  if (!data) return <span className="esq" style={{ width: 320 }} />
  const metrics = ['expected', 'present', 'late', 'absent', 'not_arrived', 'on_leave'] as const

  return (
    <>
      <dl className="row g-3 mb-3">
        {metrics.map((m) => (
          <div key={m} className="col-6 col-md-2">
            <div className="card card-body mb-0"><dt className="sub2 fw-normal">{t(`atc.m_${m}`)}</dt><dd className="cifra">{data.totals[m]}</dd></div>
          </div>
        ))}
      </dl>
      {data.sites.length > 1 && (
        <div className="table-responsive mb-3">
          <table className="table">
            <caption>{t('atc.by_site')}</caption>
            <thead><tr><th scope="col">{t('atc.site')}</th>{metrics.map((m) => <th key={m} scope="col" className="text-end">{t(`atc.m_${m}`)}</th>)}</tr></thead>
            <tbody>
              {data.sites.map((s) => (
                <tr key={String(s.site_id)}><th scope="row">{s.site_name ?? t('atc.no_site')}</th>{metrics.map((m) => <td key={m} className="text-end">{String(s[m] ?? 0)}</td>)}</tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {data.people.length === 0
        ? <EmptyState title={t('atc.none_today')} text={t('atc.none_today_text')} />
        : (
          <table className="table">
            <thead><tr><th scope="col">{t('atc.employee')}</th><th scope="col">{t('atc.site')}</th><th scope="col">{t('atc.state')}</th><th scope="col">{t('atc.first_in')}</th></tr></thead>
            <tbody>
              {data.people.map((p) => (
                <tr key={p.employment_id}>
                  <td>{p.person_name ?? '—'}</td>
                  <td>{p.site_name ?? '—'}</td>
                  <td>{t(`atc.p_${p.status}`)}{p.late_minutes > 0 && <span className="sub2"> · {t('atc.late_by', { time: hm(p.late_minutes) })}</span>}</td>
                  <td>{p.first_in ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
    </>
  )
}

function DaysTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const today = localToday()
  const [range, setRange] = useState({ from: today.slice(0, 8) + '01', to: today, status: '' })
  const [rows, setRows] = useState<AttendanceDay[] | null>(null)
  const [justify, setJustify] = useState<AttendanceDay | null>(null)
  const [busy, setBusy] = useState(false)

  const load = useCallback(async () => {
    const q = new URLSearchParams({ 'filter[from]': range.from, 'filter[to]': range.to, per_page: '500' })
    if (range.status) q.set('filter[status]', range.status)
    try {
      setRows((await api.get<{ data: AttendanceDay[] }>(`/attendance-days?${q.toString()}`)).data)
    } catch {
      setRows([])
    }
  }, [range])
  useEffect(() => { void load() }, [load])

  async function recalculate() {
    setBusy(true)
    try {
      const res = await api.post<{ data: { changed: number; locked: number } }>('/attendance-days/recalculate', { from: range.from, to: range.to })
      toast(t('atc.recalculated', { changed: res.data.changed, locked: res.data.locked }))
      await load()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('atc.load_error'), 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <form className="filtros mb-3" onSubmit={(e) => { e.preventDefault(); void load() }}>
        <label className="form-label" htmlFor="atc-from">{t('atc.from')}</label>
        <input id="atc-from" type="date" className="form-control" value={range.from} onChange={(e) => setRange((r) => ({ ...r, from: e.target.value }))} />
        <label className="form-label" htmlFor="atc-to">{t('atc.to')}</label>
        <input id="atc-to" type="date" className="form-control" value={range.to} onChange={(e) => setRange((r) => ({ ...r, to: e.target.value }))} />
        <label className="form-label" htmlFor="atc-status">{t('atc.state')}</label>
        <select id="atc-status" className="form-select" value={range.status} onChange={(e) => setRange((r) => ({ ...r, status: e.target.value }))}>
          <option value="">{t('atc.all')}</option>
          {DAY_STATUSES.map((s) => <option key={s} value={s}>{t(`atc.s_${s}`)}</option>)}
        </select>
        {can('time.attendance_days.recalculate') && (
          <button type="button" className="btn btn-sec" onClick={() => { void recalculate() }} disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t('atc.recalculate')}</button>
        )}
      </form>
      {rows === null && <span className="esq" style={{ width: 320 }} />}
      {rows !== null && rows.length === 0 && <EmptyState title={t('atc.no_days')} text={t('atc.no_days_text')} />}
      {rows !== null && rows.length > 0 && (
        <table className="table">
          <thead>
            <tr>
              <th scope="col">{t('atc.employee')}</th><th scope="col">{t('atc.date')}</th><th scope="col">{t('atc.state')}</th>
              <th scope="col">{t('atc.in_out')}</th><th scope="col" className="text-end">{t('atc.worked')}</th><th scope="col" className="text-end">{t('atc.late')}</th>
              <th scope="col" className="text-end">{t('atc.overtime')}</th><th scope="col" className="text-end">{t('atc.night')}</th><th scope="col"><span className="visually-hidden">{t('atc.actions')}</span></th>
            </tr>
          </thead>
          <tbody>
            {rows.map((d) => (
              <tr key={d.id}>
                <td>{d.person_name ?? '—'}<span className="sub2">{d.employee_code ? ` · ${d.employee_code}` : ''}</span></td>
                <td>{formatDate(locale, d.date)}</td>
                <td><span className={`st ${DAY_TONE[d.status]}`}>{t(`atc.s_${d.status}`)}</span>{d.is_locked && <span className="sub2"> · {t('atc.locked')}</span>}</td>
                <td>{d.first_in ?? '—'} – {d.last_out ?? '—'}</td>
                <td className="text-end">{hm(d.worked_minutes)}</td>
                <td className="text-end">{d.late_minutes > 0 ? hm(d.late_minutes) : '—'}</td>
                <td className="text-end">{d.overtime_minutes > 0 ? hm(d.overtime_minutes) : '—'}</td>
                <td className="text-end">{d.night_minutes > 0 ? hm(d.night_minutes) : '—'}</td>
                <td>
                  {can('time.attendance_days.justify') && !d.is_locked && ['absent', 'incomplete', 'complete'].includes(d.status) && (d.status !== 'complete' || d.late_minutes > 0) && (
                    <button type="button" className="btn btn-ter btn-sm" onClick={() => setJustify(d)}>{t('atc.justify')}</button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {justify && <JustifyModal day={justify} onClose={() => setJustify(null)} onDone={() => { setJustify(null); toast(t('atc.justified')); void load() }} />}
    </>
  )
}

function JustifyModal({ day, onClose, onDone }: { day: AttendanceDay; onClose: () => void; onDone: () => void }) {
  const { t, locale } = useT()
  const [text, setText] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      await api.post(`/attendance-days/${day.id}/justify`, { justification: text })
      onDone()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setError(fields.justification ?? general ?? t('atc.load_error'))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Modal title={t('atc.justify_title', { name: day.person_name ?? '', date: formatDate(locale, day.date) })} onClose={onClose}
      footer={<><button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button><button type="submit" form="atc-justify" className="btn btn-primary" disabled={busy}>{t('atc.justify')}</button></>}>
      <form id="atc-justify" onSubmit={submit} noValidate>
        <label className="form-label" htmlFor="atc-justification">{t('atc.justification')} *</label>
        <textarea id="atc-justification" rows={3} className={`form-control${error ? ' is-invalid' : ''}`} value={text} onChange={(e) => setText(e.target.value)} />
        {error && <div className="invalid-feedback" role="alert">{error}</div>}
      </form>
    </Modal>
  )
}

function IncidentsTab() {
  const { t, locale } = useT()
  const [date, setDate] = useState(localToday())
  const [rows, setRows] = useState<AttendanceIncident[] | null>(null)
  useEffect(() => {
    setRows(null)
    void api.get<{ data: AttendanceIncident[] }>(`/attendance-incidents?filter[date]=${date}`).then((r) => setRows(r.data)).catch(loadFailed(() => setRows([])))
  }, [date])
  return (
    <>
      <div className="filtros mb-3">
        <label className="form-label" htmlFor="atc-idate">{t('atc.date')}</label>
        <input id="atc-idate" type="date" className="form-control" value={date} onChange={(e) => setDate(e.target.value)} />
      </div>
      {rows === null && <span className="esq" style={{ width: 320 }} />}
      {rows !== null && rows.length === 0 && <EmptyState title={t('atc.no_incidents')} text={t('atc.no_incidents_text')} />}
      {rows !== null && rows.length > 0 && (
        <table className="table">
          <thead><tr><th scope="col">{t('atc.employee')}</th><th scope="col">{t('atc.date')}</th><th scope="col">{t('atc.incident')}</th><th scope="col" className="text-end">{t('atc.minutes')}</th></tr></thead>
          <tbody>
            {rows.map((i) => (
              <tr key={i.id}><td>{i.person_name ?? '—'}</td><td>{formatDate(locale, i.date)}</td><td>{t(`atc.i_${i.kind}`)}</td><td className="text-end">{i.minutes ? hm(i.minutes) : '—'}</td></tr>
            ))}
          </tbody>
        </table>
      )}
    </>
  )
}

function CorrectionsTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const [rows, setRows] = useState<AttendanceCorrection[] | null>(null)
  const [deciding, setDeciding] = useState<{ row: AttendanceCorrection; action: 'approve' | 'reject' } | null>(null)
  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: AttendanceCorrection[] }>('/attendance-corrections?filter[status]=pending')).data)
    } catch {
      setRows([])
    }
  }, [])
  useEffect(() => { void load() }, [load])

  return (
    <>
      {rows === null && <span className="esq" style={{ width: 320 }} />}
      {rows !== null && rows.length === 0 && <EmptyState title={t('atc.no_corrections')} text={t('atc.no_corrections_text')} />}
      {rows !== null && rows.length > 0 && (
        <table className="table">
          <thead><tr><th scope="col">{t('atc.employee')}</th><th scope="col">{t('atc.date')}</th><th scope="col">{t('atc.request')}</th><th scope="col">{t('atc.reason')}</th><th scope="col"><span className="visually-hidden">{t('atc.actions')}</span></th></tr></thead>
          <tbody>
            {rows.map((c) => (
              <tr key={c.id}>
                <td>{c.person_name ?? '—'}</td>
                <td>{formatDate(locale, c.date)}</td>
                <td>{t(`atc.c_${c.kind}`)}{c.proposed_kind && <span className="sub2"> · {t(`att.kind_${c.proposed_kind}`)}</span>}{c.proposed_punched_at && <span className="sub2"> · {new Date(c.proposed_punched_at).toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' })}</span>}</td>
                <td>{c.reason}</td>
                <td className="text-nowrap">
                  {c.approval_request_id && <span className="sub2">{t('atc.in_flow')}</span>}
                  {c.allowed_actions.includes('approve') && <button type="button" className="btn btn-ter btn-sm" onClick={() => setDeciding({ row: c, action: 'approve' })}>{t('atc.approve')}</button>}
                  {c.allowed_actions.includes('reject') && <button type="button" className="btn btn-ter btn-sm" onClick={() => setDeciding({ row: c, action: 'reject' })}>{t('atc.reject')}</button>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {deciding && (
        <DecisionModal
          title={t(deciding.action === 'approve' ? 'atc.approve_title' : 'atc.reject_title')}
          required={deciding.action === 'reject'}
          endpoint={`/attendance-corrections/${deciding.row.id}/${deciding.action}`}
          onClose={() => setDeciding(null)}
          onDone={() => { setDeciding(null); toast(t(deciding.action === 'approve' ? 'atc.approved' : 'atc.rejected')); void load() }}
        />
      )}
    </>
  )
}

/** Confirmar una decisión con motivo (obligatorio al rechazar). */
export function DecisionModal({ title, required, endpoint, extra, onClose, onDone, children }: { title: string; required: boolean; endpoint: string; extra?: Record<string, unknown>; onClose: () => void; onDone: () => void; children?: ReactNode }) {
  const { t } = useT()
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      await api.post(endpoint, { ...(extra ?? {}), reason: reason || undefined })
      onDone()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setError(fields.reason ?? general ?? t('atc.load_error'))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Modal title={title} onClose={onClose}
      footer={<><button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button><button type="submit" form="atc-decision" className="btn btn-primary" disabled={busy}>{t('atc.confirm')}</button></>}>
      <form id="atc-decision" onSubmit={submit} noValidate>
        {children}
        <label className="form-label" htmlFor="atc-decision-reason">{t('atc.reason')}{required ? ' *' : ''}</label>
        <textarea id="atc-decision-reason" rows={3} className={`form-control${error ? ' is-invalid' : ''}`} value={reason} onChange={(e) => setReason(e.target.value)} />
        {error && <div className="invalid-feedback" role="alert">{error}</div>}
      </form>
    </Modal>
  )
}

function RegisterTab() {
  const { t, locale } = useT()
  const today = localToday()
  const [range, setRange] = useState({ from: today.slice(0, 8) + '01', to: today })
  const [rows, setRows] = useState<LegalRegisterRow[] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  async function generate(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      setRows((await api.get<{ data: LegalRegisterRow[] }>(`/attendance-legal-register?from=${range.from}&to=${range.to}`)).data)
    } catch (err) {
      setError(formErrors(err, t).general ?? t('atc.load_error'))
      setRows(null)
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <Notice tone="info">{t('atc.register_hint')}</Notice>
      <form className="filtros my-3" onSubmit={generate}>
        <label className="form-label" htmlFor="atc-rfrom">{t('atc.from')}</label>
        <input id="atc-rfrom" type="date" className="form-control" value={range.from} onChange={(e) => setRange((r) => ({ ...r, from: e.target.value }))} />
        <label className="form-label" htmlFor="atc-rto">{t('atc.to')}</label>
        <input id="atc-rto" type="date" className="form-control" value={range.to} onChange={(e) => setRange((r) => ({ ...r, to: e.target.value }))} />
        <button type="submit" className="btn btn-primary" disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t('atc.generate')}</button>
      </form>
      {error && <p role="alert" className="text-danger">{error}</p>}
      {rows !== null && rows.length === 0 && <EmptyState title={t('atc.no_days')} text={t('atc.no_days_text')} />}
      {rows !== null && rows.length > 0 && (
        <table className="table">
          <thead>
            <tr>
              <th scope="col">{t('atc.employee')}</th><th scope="col">{t('atc.document')}</th><th scope="col">{t('atc.date')}</th><th scope="col">{t('atc.time_in')}</th>
              <th scope="col">{t('atc.time_out')}</th><th scope="col" className="text-end">{t('atc.worked')}</th><th scope="col" className="text-end">{t('atc.overtime')}</th><th scope="col">{t('atc.corrections')}</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={`${r.employment_id}-${r.date}`}>
                <td>{r.person_name}<span className="sub2"> · {r.legal_name} ({r.tax_id})</span></td>
                <td>{r.document_type ? `${r.document_type.toUpperCase()} ${r.document_number ?? ''}` : '—'}</td>
                <td>{formatDate(locale, r.date)}</td>
                <td>{r.time_in ?? '—'}</td>
                <td>{r.time_out ?? '—'}</td>
                <td className="text-end">{hm(r.worked_minutes)}</td>
                <td className="text-end">{r.overtime_minutes > 0 ? hm(r.overtime_minutes) : '—'}</td>
                <td>{r.corrections.map((c, i) => <span key={i} className="d-block sub2">{c.original ?? '—'} → {c.corrected ?? t('atc.annulled')}: {c.reason}</span>)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </>
  )
}
