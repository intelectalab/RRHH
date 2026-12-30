'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { useDragMove } from '@/ui/useDragMove'
import {
  ASSIGNMENT_TONE, SHIFT_KINDS, SWAP_TONE, addDays, cellId, hoursLabel, isoWeekday, mondayOf, parseCell, planSummary, rangeDates, segmentsLabel,
  type BoardRow, type Coverage, type Issue, type PlanResult, type Shift, type ShiftPattern, type SwapRequest,
} from './scheduling'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type Unit = { id: string; name: string }
/** Lo que se arrastra: un turno del catálogo (o descanso) sobre una celda persona × día. */
type DragItem = { shiftId: string | null }

/**
 * Tiempo → Turnos (TUR-3 a TUR-6). Planificador por equipo y periodo: se arrastra un turno (o descanso) sobre
 * una persona y un día; queda en borrador hasta publicar (RN-TUR-04). Conflictos, horas frente a la jornada y
 * cobertura los calcula el servidor (regla 11). Desde aquí también se mantienen el catálogo de turnos, los
 * patrones rotativos y se ven los intercambios.
 */
export function ShiftPlannerScreen() {
  const { t } = useT()
  const [tab, setTab] = useState('planner')
  const { toast, node: toastNode } = useToast()
  const [shifts, setShifts] = useState<Shift[]>([])
  const [reloadShifts, setReloadShifts] = useState(0)

  useEffect(() => {
    void api.get<{ data: Shift[] }>('/shifts').then((r) => setShifts(r.data)).catch(loadFailed(() => setShifts([])))
  }, [reloadShifts])

  return (
    <>
      <PageHeader title={t('tur.planner_title')} sub={t('tur.planner_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs label={t('tur.planner_title')} value={tab} onChange={setTab} items={[
          { id: 'planner', label: t('tur.tab_planner'), content: <Planner shifts={shifts.filter((s) => s.status === 'active')} toast={toast} /> },
          { id: 'shifts', label: t('tur.tab_shifts'), content: <ShiftCatalog shifts={shifts} onChanged={() => setReloadShifts((k) => k + 1)} toast={toast} /> },
          { id: 'patterns', label: t('tur.tab_patterns'), content: <Patterns shifts={shifts.filter((s) => s.status === 'active')} toast={toast} /> },
          { id: 'swaps', label: t('tur.tab_swaps'), content: <Swaps /> },
        ]} />
      </main>
      {toastNode}
    </>
  )
}

function Planner({ shifts, toast }: { shifts: Shift[]; toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [from, setFrom] = useState(() => mondayOf(localToday()))
  const [weeks, setWeeks] = useState(1)
  const [units, setUnits] = useState<Unit[]>([])
  const [unit, setUnit] = useState('')
  const [rows, setRows] = useState<BoardRow[] | null>(null)
  const [coverage, setCoverage] = useState<Coverage[]>([])
  const [warnings, setWarnings] = useState<Issue[]>([])
  const [reload, setReload] = useState(0)
  const [bulk, setBulk] = useState(false)
  const to = addDays(from, weeks * 7 - 1)
  const dates = useMemo(() => rangeDates(from, to), [from, to])
  const canPlan = can('time.shift_assignments.create')

  useEffect(() => {
    void api.get<{ data: Unit[] }>('/org-units').then((r) => setUnits(r.data)).catch(loadFailed(() => setUnits([])))
  }, [])
  useEffect(() => {
    const q = new URLSearchParams({ from, to })
    if (unit) q.set('filter[org_unit_id]', unit)
    void api.get<{ data: BoardRow[]; meta: { coverage: Coverage[]; warnings: Issue[] } }>(`/shift-planner?${q.toString()}`)
      .then((r) => { setRows(r.data); setCoverage(r.meta.coverage); setWarnings(r.meta.warnings) })
      .catch(() => { setRows([]); setCoverage([]) })
  }, [from, to, unit, reload])

  const place = useCallback(async (item: DragItem, target: string) => {
    const cell = parseCell(target)
    if (!cell) return
    const row = rows?.find((r) => r.employment_id === cell.employmentId)
    const current = row?.days.find((d) => d.date === cell.date)?.assignment
    const body = item.shiftId === null ? { is_rest_day: true } : { shift_id: item.shiftId }
    try {
      const res = current && current.status !== 'cancelled'
        ? await api.request<{ meta?: { warnings?: Issue[] } }>(`/shift-assignments/${current.id}`, 'PATCH', body)
        : await api.post<{ meta?: { warnings?: Issue[] } }>('/shift-assignments', { employment_id: cell.employmentId, date: cell.date, ...body })
      const warn = (res.meta?.warnings ?? []).filter((w) => w.code !== 'legal_pending_validation')
      toast(warn.length > 0 ? warn[0]!.message : t('tur.planned'), warn.length > 0 ? 'error' : 'ok')
    } catch (err) {
      toast(formErrors(err, t).general ?? t('tur.error'), 'error')
    }
    setReload((k) => k + 1)
  }, [rows, t, toast])
  const { dragging, over, onPointerDown } = useDragMove<DragItem>(place)

  async function publish() {
    try {
      const r = await api.post<{ data: { published: number; people: number } }>('/shift-assignments/publish', { from, to, ...(unit ? { org_unit_id: unit } : { employment_ids: rows?.map((x) => x.employment_id) ?? [] }) })
      toast(t('tur.published_n', { n: r.data.published, people: r.data.people }))
      setReload((k) => k + 1)
    } catch (err) {
      toast(formErrors(err, t).general ?? t('tur.error'), 'error')
    }
  }

  async function copyPrevious() {
    try {
      const body = { source_from: addDays(from, -weeks * 7), source_to: addDays(from, -1), target_from: from, confirm: true, ...(unit ? { org_unit_id: unit } : { employment_ids: rows?.map((x) => x.employment_id) ?? [] }) }
      const r = await api.post<{ data: PlanResult }>('/shift-assignments/copy', body)
      toast(t('tur.copied_n', { n: planSummary(r.data).writes, blocked: r.data.blocked.length }))
      setReload((k) => k + 1)
    } catch (err) {
      toast(formErrors(err, t).general ?? t('tur.error'), 'error')
    }
  }

  async function cancel(id: string) {
    try {
      await api.request(`/shift-assignments/${id}`, 'DELETE')
      setReload((k) => k + 1)
    } catch (err) {
      toast(formErrors(err, t).general ?? t('tur.error'), 'error')
    }
  }

  const weekday = (date: string) => new Intl.DateTimeFormat(locale, { weekday: 'short' }).format(new Date(`${date}T12:00:00`))
  const day = (date: string) => new Intl.DateTimeFormat(locale, { day: 'numeric' }).format(new Date(`${date}T12:00:00`))

  return (
    <section aria-label={t('tur.tab_planner')}>
      <div className="d-flex flex-wrap gap-2 align-items-end mb-2">
        <button type="button" className="btn btn-sec btn-sm" onClick={() => setFrom((f) => addDays(f, -7))} aria-label={t('tur.previous')}>{'‹'}</button>
        <div>
          <label className="form-label" htmlFor="pl-from">{t('tur.week_of')}</label>
          <input id="pl-from" type="date" className="form-control form-control-sm" value={from} onChange={(e) => e.target.value && setFrom(mondayOf(e.target.value))} />
        </div>
        <button type="button" className="btn btn-sec btn-sm" onClick={() => setFrom((f) => addDays(f, 7))} aria-label={t('tur.next')}>{'›'}</button>
        <div>
          <label className="form-label" htmlFor="pl-weeks">{t('tur.period')}</label>
          <select id="pl-weeks" className="form-select form-select-sm" value={weeks} onChange={(e) => setWeeks(Number(e.target.value))}>
            {[1, 2, 4].map((w) => <option key={w} value={w}>{t('tur.weeks_n', { n: w })}</option>)}
          </select>
        </div>
        <div>
          <label className="form-label" htmlFor="pl-unit">{t('tur.unit')}</label>
          <select id="pl-unit" className="form-select form-select-sm" value={unit} onChange={(e) => setUnit(e.target.value)}>
            <option value="">{t('tur.my_scope')}</option>
            {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </select>
        </div>
        <div className="ms-auto d-flex gap-2">
          {canPlan && <button type="button" className="btn btn-sec btn-sm" onClick={() => void copyPrevious()}>{t('tur.copy_previous')}</button>}
          {canPlan && <button type="button" className="btn btn-sec btn-sm" onClick={() => setBulk(true)}>{t('tur.bulk')}</button>}
          {can('time.shift_assignments.publish') && <button type="button" className="btn btn-primary btn-sm" onClick={() => void publish()}>{t('tur.publish')}</button>}
        </div>
      </div>
      {warnings.map((w, i) => <Notice key={i} tone="warn">{w.message}</Notice>)}
      {canPlan && (
        <div className="turnos-paleta" aria-label={t('tur.palette')}>
          <span className="sub2">{t('tur.drag_hint')}</span>
          {shifts.map((s) => (
            <span key={s.id} className={`turno-chip${dragging?.shiftId === s.id ? ' arrastrando' : ''}`} style={{ borderColor: s.color ?? undefined }} onPointerDown={onPointerDown({ shiftId: s.id })} title={`${s.start_time}–${s.end_time}`}>
              {s.name} <span className="sub2">{s.start_time}–{s.end_time}</span>
            </span>
          ))}
          <span className="turno-chip descanso" onPointerDown={onPointerDown({ shiftId: null })}>{t('tur.rest_day')}</span>
        </div>
      )}
      {rows && rows.length === 0 && <EmptyState title={t('tur.planner_empty_title')} text={t('tur.planner_empty_text')} />}
      {rows && rows.length > 0 && (
        <div className="cal-eq-wrap">
          <table className="cal-eq turnos">
            <caption className="visually-hidden">{t('tur.planner_caption', { from: formatDate(locale, from), to: formatDate(locale, to) })}</caption>
            <thead>
              <tr>
                <th scope="col" className="per">{t('tur.worker')}</th>
                {dates.map((d) => <th key={d} scope="col" className={isoWeekday(d) >= 6 ? 'fin' : undefined}>{weekday(d)}<br />{day(d)}</th>)}
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.employment_id}>
                  <th scope="row" className="per">
                    <b>{r.person_name}</b>
                    <span className="sub2"> · {t('tur.hours_vs', { planned: hoursLabel(r.planned_minutes), expected: hoursLabel(r.expected_minutes) })}</span>
                  </th>
                  {r.days.map((d) => {
                    const id = cellId(r.employment_id, d.date)
                    const a = d.assignment
                    const blocked = d.absence !== null
                    const text = [a ? (a.is_rest_day ? t('tur.rest_day') : `${a.shift_name ?? ''} ${segmentsLabel(a.segments)}`) : '', a ? t(`tur.astatus_${a.status}`) : '', d.absence ? t(`tur.absence_${d.absence}`) : '', d.holiday ?? '', ...d.issues.map((i) => i.message)].filter(Boolean).join(' · ')
                    return (
                      <td key={d.date} data-drop={canPlan && !blocked ? id : undefined} className={`dia${over === id ? ' encima' : ''}${d.issues.length > 0 ? ' alerta' : ''}${d.holiday ? ' feriado' : ''}`} title={text}>
                        {d.absence && <span className={`t-${d.absence === 'vacation' ? 'vac' : 'abs'}`} role="img" aria-label={text}><span /></span>}
                        {a && !d.absence && (
                          <span className={`turno st ${ASSIGNMENT_TONE[a.status]}`} style={{ borderColor: a.color ?? undefined }}>
                            {a.is_rest_day ? t('tur.rest_short') : (a.shift_code ?? a.shift_name)}
                            {canPlan && <button type="button" className="quitar" aria-label={t('tur.remove_shift', { date: formatDate(locale, d.date) })} onClick={() => void cancel(a.id)}>{'×'}</button>}
                          </span>
                        )}
                        {d.issues.length > 0 && <span className="visually-hidden">{text}</span>}
                      </td>
                    )
                  })}
                </tr>
              ))}
            </tbody>
            <tfoot>
              <tr>
                <td className="per">{t('tur.coverage')}</td>
                {coverage.map((c) => <td key={c.date} className={c.below ? 'over' : undefined}>{c.scheduled}{c.min_coverage !== null ? `/${c.min_coverage}` : ''}</td>)}
              </tr>
            </tfoot>
          </table>
        </div>
      )}
      <div className="cal-eq-leyenda" aria-hidden="true">
        <span><i className="t-pend" />{t('tur.astatus_planned')}</span>
        <span><i className="t-vac" />{t('tur.absence_vacation')}</span>
        <span><i className="t-abs" />{t('tur.absence_absence')}</span>
      </div>
      {bulk && <BulkPanel shifts={shifts} from={from} to={to} unit={unit} onClose={() => setBulk(false)} onDone={() => setReload((k) => k + 1)} toast={toast} />}
    </section>
  )
}

function PlanPreview({ result }: { result: PlanResult }) {
  const { t } = useT()
  const s = planSummary(result)
  return (
    <div className="mb-3" aria-live="polite">
      <Notice tone={s.blocked > 0 ? 'warn' : 'info'}>{t('tur.preview', { people: result.people, days: result.days, writes: s.writes, blocked: s.blocked, skipped: result.skipped_published })}</Notice>
      {result.blocked.slice(0, 10).map((b, i) => <p key={i} className="sub2 mb-1">{b.date} · {b.message}</p>)}
    </div>
  )
}

function BulkPanel({ shifts, from, to, unit, onClose, onDone, toast }: { shifts: Shift[]; from: string; to: string; unit: string; onClose: () => void; onDone: () => void; toast: Toast }) {
  const { t } = useT()
  const [shiftId, setShiftId] = useState('')
  const [weekdays, setWeekdays] = useState<number[]>([1, 2, 3, 4, 5])
  const [range, setRange] = useState({ from, to })
  const [preview, setPreview] = useState<PlanResult | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)

  async function run(confirm: boolean) {
    setBusy(true)
    setErrors({})
    try {
      const body = { ...range, weekdays, confirm, ...(shiftId === 'rest' ? { is_rest_day: true } : { shift_id: shiftId || null }), ...(unit ? { org_unit_id: unit } : {}) }
      const r = await api.post<{ data: PlanResult }>('/shift-assignments/bulk', body)
      setPreview(r.data)
      if (confirm) { toast(t('tur.bulk_done', { n: planSummary(r.data).writes })); onDone(); onClose() }
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <SidePanel title={t('tur.bulk')} onClose={onClose} closeLabel={t('common.close')}
      footer={<>
        <button type="button" className="btn btn-sec" disabled={busy} onClick={() => void run(false)}>{t('tur.preview_action')}</button>
        <button type="button" className="btn btn-primary" disabled={busy || preview === null} onClick={() => void run(true)}>{t('tur.confirm')}</button>
      </>}>
      {!unit && <Notice tone="info">{t('tur.bulk_choose_unit')}</Notice>}
      {preview && <PlanPreview result={preview} />}
      <form onSubmit={(e: FormEvent) => { e.preventDefault(); void run(false) }} noValidate>
        <div className="mb-3">
          <label className="form-label" htmlFor="bk-shift">{t('tur.shift')} *</label>
          <select id="bk-shift" className={`form-select${errors.shift_id ? ' is-invalid' : ''}`} value={shiftId} onChange={(e) => { setShiftId(e.target.value); setPreview(null) }}>
            <option value="">{t('tur.choose')}</option>
            {shifts.map((s) => <option key={s.id} value={s.id}>{s.name} · {s.start_time}–{s.end_time}</option>)}
            <option value="rest">{t('tur.rest_day')}</option>
          </select>
          {errors.shift_id && <div className="invalid-feedback" role="alert">{errors.shift_id}</div>}
        </div>
        <div className="row g-2 mb-3">
          <div className="col-6"><label className="form-label" htmlFor="bk-from">{t('tur.from')}</label><input id="bk-from" type="date" className="form-control" value={range.from} onChange={(e) => { setRange((r) => ({ ...r, from: e.target.value })); setPreview(null) }} /></div>
          <div className="col-6"><label className="form-label" htmlFor="bk-to">{t('tur.to')}</label><input id="bk-to" type="date" className={`form-control${errors.to ? ' is-invalid' : ''}`} value={range.to} onChange={(e) => { setRange((r) => ({ ...r, to: e.target.value })); setPreview(null) }} />{errors.to && <div className="invalid-feedback" role="alert">{errors.to}</div>}</div>
        </div>
        <fieldset className="mb-3">
          <legend className="form-label">{t('tur.weekdays')}</legend>
          {[1, 2, 3, 4, 5, 6, 7].map((d) => (
            <div key={d} className="form-check form-check-inline">
              <input id={`bk-wd-${d}`} type="checkbox" className="form-check-input" checked={weekdays.includes(d)} onChange={(e) => { setWeekdays((w) => (e.target.checked ? [...w, d] : w.filter((x) => x !== d))); setPreview(null) }} />
              <label className="form-check-label" htmlFor={`bk-wd-${d}`}>{t(`tur.weekday_short_${d}`)}</label>
            </div>
          ))}
        </fieldset>
      </form>
    </SidePanel>
  )
}

function ShiftCatalog({ shifts, onChanged, toast }: { shifts: Shift[]; onChanged: () => void; toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const [editing, setEditing] = useState<Shift | 'new' | null>(null)
  return (
    <section aria-label={t('tur.tab_shifts')}>
      {can('time.shifts.create') && <div className="mb-2"><button type="button" className="btn btn-primary btn-sm" onClick={() => setEditing('new')}>{t('tur.new_shift')}</button></div>}
      {shifts.length === 0 ? <EmptyState title={t('tur.shifts_empty_title')} text={t('tur.shifts_empty_text')} /> : (
        <table className="table">
          <thead><tr><th scope="col">{t('tur.col_name')}</th><th scope="col">{t('tur.col_hours')}</th><th scope="col">{t('tur.col_site')}</th><th scope="col">{t('tur.col_status')}</th><th scope="col"><span className="visually-hidden">{t('tur.open')}</span></th></tr></thead>
          <tbody>
            {shifts.map((s) => (
              <tr key={s.id}>
                <td><span className="turno-color" style={{ background: s.color ?? undefined }} aria-hidden="true" /> <b>{s.name}</b> <span className="sub2">{s.code} · {t(`tur.skind_${s.kind}`)}</span></td>
                <td>{s.start_time}–{s.end_time}{s.second_start_time && ` · ${s.second_start_time}–${s.second_end_time}`} <span className="sub2">({hoursLabel(s.duration_minutes)}{s.crosses_midnight ? ` · ${t('tur.crosses_midnight')}` : ''})</span></td>
                <td>{s.site_name ?? t('tur.all_sites')}</td>
                <td><span className={`st ${s.status === 'active' ? 'ok' : 'ne'}`}>{t(`tur.status_${s.status}`)}</span></td>
                <td><button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing(s)}>{t('tur.open')}</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {editing && <ShiftForm shift={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={onChanged} toast={toast} />}
    </section>
  )
}

function ShiftForm({ shift, onClose, onSaved, toast }: { shift: Shift | null; onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const [sites, setSites] = useState<Unit[]>([])
  const [form, setForm] = useState({
    code: shift?.code ?? '', name: shift?.name ?? '', kind: shift?.kind ?? 'morning', start_time: shift?.start_time ?? '', end_time: shift?.end_time ?? '',
    second_start_time: shift?.second_start_time ?? '', second_end_time: shift?.second_end_time ?? '', break_minutes: String(shift?.break_minutes ?? 0),
    color: shift?.color ?? '', site_id: shift?.site_id ?? '', generates_night_hours: shift?.generates_night_hours ?? false,
  })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  useEffect(() => { void api.get<{ data: Unit[] }>('/sites').then((r) => setSites(r.data)).catch(loadFailed(() => setSites([]))) }, [])

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    const split = form.kind === 'split'
    const body = { name: form.name, kind: form.kind, start_time: form.start_time, end_time: form.end_time, second_start_time: split ? form.second_start_time || null : null,
      second_end_time: split ? form.second_end_time || null : null, break_minutes: Number(form.break_minutes || 0), color: form.color || null, site_id: form.site_id || null, generates_night_hours: form.generates_night_hours }
    try {
      if (shift) await api.request(`/shifts/${shift.id}`, 'PATCH', body)
      else await api.post('/shifts', { ...body, code: form.code })
      toast(t('tur.saved'))
      onSaved()
      onClose()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }
  async function transition(action: string) {
    if (!shift) return
    try { await api.post(`/shifts/${shift.id}/${action}`, {}); toast(t(`tur.done_${action}`)); onSaved(); onClose() } catch (err) { toast(formErrors(err, t).general ?? t('tur.error'), 'error') }
  }
  const input = (key: keyof typeof form, label: string, type = 'text', col = 'col-6') => (
    <div className={col}>
      <label className="form-label" htmlFor={`sh-${key}`}>{label}</label>
      <input id={`sh-${key}`} type={type} className={`form-control${errors[key] ? ' is-invalid' : ''}`} value={String(form[key])} disabled={key === 'code' && shift !== null} onChange={(e) => setForm((f) => ({ ...f, [key]: e.target.value }))} />
      {errors[key] && <div className="invalid-feedback" role="alert">{errors[key]}</div>}
    </div>
  )
  return (
    <SidePanel title={shift ? shift.name : t('tur.new_shift')} onClose={onClose} closeLabel={t('common.close')}
      footer={<>
        {shift && can('time.shifts.archive') && shift.allowed_actions.map((a) => <button key={a} type="button" className="btn btn-sec" onClick={() => void transition(a)}>{t(`tur.action_${a}`)}</button>)}
        <button type="submit" form="turno" className="btn btn-primary" disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t('tur.save')}</button>
      </>}>
      <form id="turno" onSubmit={submit} noValidate>
        <div className="row g-2 mb-3">
          {input('code', `${t('tur.code')} *`, 'text', 'col-4')}
          {input('name', `${t('tur.col_name')} *`, 'text', 'col-8')}
          <div className="col-6">
            <label className="form-label" htmlFor="sh-kind">{t('tur.col_kind')}</label>
            <select id="sh-kind" className="form-select" value={form.kind} onChange={(e) => setForm((f) => ({ ...f, kind: e.target.value as Shift['kind'] }))}>
              {SHIFT_KINDS.map((k) => <option key={k} value={k}>{t(`tur.skind_${k}`)}</option>)}
            </select>
          </div>
          <div className="col-6">
            <label className="form-label" htmlFor="sh-site">{t('tur.col_site')}</label>
            <select id="sh-site" className="form-select" value={form.site_id} onChange={(e) => setForm((f) => ({ ...f, site_id: e.target.value }))}>
              <option value="">{t('tur.all_sites')}</option>
              {sites.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          </div>
          {input('start_time', `${t('tur.start')} *`, 'time')}
          {input('end_time', `${t('tur.end')} *`, 'time')}
          {form.kind === 'split' && input('second_start_time', t('tur.second_start'), 'time')}
          {form.kind === 'split' && input('second_end_time', t('tur.second_end'), 'time')}
          {input('break_minutes', t('tur.break_minutes'), 'number')}
          {input('color', t('tur.color'), 'color')}
          <div className="col-12 form-check ms-2">
            <input id="sh-night" type="checkbox" className="form-check-input" checked={form.generates_night_hours} onChange={(e) => setForm((f) => ({ ...f, generates_night_hours: e.target.checked }))} />
            <label className="form-check-label" htmlFor="sh-night">{t('tur.night_hours')}</label>
          </div>
        </div>
        <p className="sub2">{t('tur.midnight_note')}</p>
      </form>
    </SidePanel>
  )
}

function Patterns({ shifts, toast }: { shifts: Shift[]; toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const [items, setItems] = useState<ShiftPattern[]>([])
  const [reload, setReload] = useState(0)
  const [creating, setCreating] = useState(false)
  const [applying, setApplying] = useState<ShiftPattern | null>(null)
  useEffect(() => { void api.get<{ data: ShiftPattern[] }>('/shift-patterns').then((r) => setItems(r.data)).catch(loadFailed(() => setItems([]))) }, [reload])
  return (
    <section aria-label={t('tur.tab_patterns')}>
      {can('time.shifts.create') && <div className="mb-2"><button type="button" className="btn btn-primary btn-sm" onClick={() => setCreating(true)}>{t('tur.new_pattern')}</button></div>}
      {items.length === 0 ? <EmptyState title={t('tur.patterns_empty_title')} text={t('tur.patterns_empty_text')} /> : (
        <ul className="list-unstyled">
          {items.map((p) => (
            <li key={p.id} className="mb-2">
              <b>{p.name}</b> <span className="sub2">{p.code} · {t('tur.cycle_n', { n: p.cycle_length })}</span>
              <div className="turnos-paleta">{p.days.map((d) => <span key={d.day} className={`turno-chip${d.is_rest_day ? ' descanso' : ''}`} style={{ borderColor: d.color ?? undefined }}>{d.is_rest_day ? t('tur.rest_short') : d.shift_name}</span>)}</div>
              {can('time.shift_assignments.create') && p.status === 'active' && <button type="button" className="btn btn-ter btn-sm" onClick={() => setApplying(p)}>{t('tur.apply_pattern')}</button>}
            </li>
          ))}
        </ul>
      )}
      {creating && <PatternForm shifts={shifts} onClose={() => setCreating(false)} onSaved={() => setReload((k) => k + 1)} toast={toast} />}
      {applying && <ApplyPattern pattern={applying} onClose={() => setApplying(null)} toast={toast} />}
    </section>
  )
}

function PatternForm({ shifts, onClose, onSaved, toast }: { shifts: Shift[]; onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const [form, setForm] = useState({ code: '', name: '' })
  const [days, setDays] = useState<string[]>(['', '', '', '', '', '', ''])
  const [errors, setErrors] = useState<Record<string, string>>({})
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setErrors({})
    try {
      await api.post('/shift-patterns', { ...form, days: days.map((d) => ({ shift_id: d || null })) })
      toast(t('tur.saved'))
      onSaved()
      onClose()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }
  return (
    <SidePanel title={t('tur.new_pattern')} onClose={onClose} closeLabel={t('common.close')} footer={<button type="submit" form="patron" className="btn btn-primary">{t('tur.save')}</button>}>
      <form id="patron" onSubmit={submit} noValidate>
        <div className="row g-2 mb-3">
          <div className="col-4"><label className="form-label" htmlFor="pt-code">{t('tur.code')} *</label><input id="pt-code" className={`form-control${errors.code ? ' is-invalid' : ''}`} value={form.code} onChange={(e) => setForm((f) => ({ ...f, code: e.target.value }))} />{errors.code && <div className="invalid-feedback" role="alert">{errors.code}</div>}</div>
          <div className="col-8"><label className="form-label" htmlFor="pt-name">{t('tur.col_name')} *</label><input id="pt-name" className={`form-control${errors.name ? ' is-invalid' : ''}`} value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} />{errors.name && <div className="invalid-feedback" role="alert">{errors.name}</div>}</div>
        </div>
        {days.map((d, i) => (
          <div key={i} className="mb-2">
            <label className="form-label" htmlFor={`pt-d${i}`}>{t('tur.day_n', { n: i + 1 })}</label>
            <select id={`pt-d${i}`} className="form-select form-select-sm" value={d} onChange={(e) => setDays((all) => all.map((x, j) => (j === i ? e.target.value : x)))}>
              <option value="">{t('tur.rest_day')}</option>
              {shifts.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          </div>
        ))}
        <div className="d-flex gap-2">
          <button type="button" className="btn btn-sec btn-sm" onClick={() => setDays((all) => [...all, ''])}>{t('tur.add_day')}</button>
          {days.length > 1 && <button type="button" className="btn btn-ter btn-sm" onClick={() => setDays((all) => all.slice(0, -1))}>{t('tur.remove_day')}</button>}
        </div>
        {errors.days && <p className="text-danger" role="alert">{errors.days}</p>}
      </form>
    </SidePanel>
  )
}

function ApplyPattern({ pattern, onClose, toast }: { pattern: ShiftPattern; onClose: () => void; toast: Toast }) {
  const { t } = useT()
  const [units, setUnits] = useState<Unit[]>([])
  const [unit, setUnit] = useState('')
  const [range, setRange] = useState({ from: mondayOf(localToday()), to: addDays(mondayOf(localToday()), 27) })
  const [startDay, setStartDay] = useState('1')
  const [preview, setPreview] = useState<PlanResult | null>(null)
  useEffect(() => { void api.get<{ data: Unit[] }>('/org-units').then((r) => setUnits(r.data)).catch(loadFailed(() => setUnits([]))) }, [])
  async function run(confirm: boolean) {
    try {
      const r = await api.post<{ data: PlanResult }>(`/shift-patterns/${pattern.id}/apply`, { ...range, org_unit_id: unit || null, start_day: Number(startDay), confirm })
      setPreview(r.data)
      if (confirm) { toast(t('tur.bulk_done', { n: planSummary(r.data).writes })); onClose() }
    } catch (err) {
      toast(formErrors(err, t).general ?? t('tur.error'), 'error')
    }
  }
  return (
    <SidePanel title={t('tur.apply_pattern_title', { name: pattern.name })} onClose={onClose} closeLabel={t('common.close')}
      footer={<><button type="button" className="btn btn-sec" onClick={() => void run(false)}>{t('tur.preview_action')}</button><button type="button" className="btn btn-primary" disabled={preview === null} onClick={() => void run(true)}>{t('tur.confirm')}</button></>}>
      {preview && <PlanPreview result={preview} />}
      <div className="mb-3">
        <label className="form-label" htmlFor="ap-unit">{t('tur.unit')} *</label>
        <select id="ap-unit" className="form-select" value={unit} onChange={(e) => { setUnit(e.target.value); setPreview(null) }}>
          <option value="">{t('tur.choose')}</option>
          {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
        </select>
      </div>
      <div className="row g-2 mb-3">
        <div className="col-6"><label className="form-label" htmlFor="ap-from">{t('tur.from')}</label><input id="ap-from" type="date" className="form-control" value={range.from} onChange={(e) => { setRange((r) => ({ ...r, from: e.target.value })); setPreview(null) }} /></div>
        <div className="col-6"><label className="form-label" htmlFor="ap-to">{t('tur.to')}</label><input id="ap-to" type="date" className="form-control" value={range.to} onChange={(e) => { setRange((r) => ({ ...r, to: e.target.value })); setPreview(null) }} /></div>
        <div className="col-6"><label className="form-label" htmlFor="ap-start">{t('tur.start_day')}</label><input id="ap-start" type="number" min={1} max={pattern.cycle_length} className="form-control" value={startDay} onChange={(e) => { setStartDay(e.target.value); setPreview(null) }} /></div>
      </div>
    </SidePanel>
  )
}

function Swaps() {
  const { t, locale } = useT()
  const [items, setItems] = useState<SwapRequest[] | null>(null)
  useEffect(() => { void api.get<{ data: SwapRequest[] }>('/shift-swap-requests').then((r) => setItems(r.data)).catch(loadFailed(() => setItems([]))) }, [])
  if (items === null) return <span className="esq" style={{ width: 240 }} />
  if (items.length === 0) return <EmptyState title={t('tur.swaps_empty_title')} text={t('tur.swaps_empty_text')} />
  return (
    <section aria-label={t('tur.tab_swaps')}>
      <Notice tone="info">{t('tur.swaps_approval_note')}</Notice>
      <table className="table">
        <thead><tr><th scope="col">{t('tur.date')}</th><th scope="col">{t('tur.requester')}</th><th scope="col">{t('tur.counterpart')}</th><th scope="col">{t('tur.col_status')}</th></tr></thead>
        <tbody>
          {items.map((s) => (
            <tr key={s.id}>
              <td>{s.date ? formatDate(locale, s.date) : '—'}</td>
              <td>{s.requester_name} <span className="sub2">{s.requester_shift?.shift_name ?? ''}</span></td>
              <td>{s.counterpart_name} <span className="sub2">{s.counterpart_shift?.shift_name ?? ''}</span></td>
              <td><span className={`st ${SWAP_TONE[s.status]}`}>{t(`tur.swap_${s.status}`)}</span></td>
            </tr>
          ))}
        </tbody>
      </table>
    </section>
  )
}
