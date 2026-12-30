'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn, type TableFilter } from '@/ui/components/DataTable'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { SCHEDULE_KINDS, daysBody, hoursLabel, weekForm, type Issue, type WorkSchedule } from './scheduling'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type History = { id: string; work_schedule_name: string | null; weekly_hours: string | null; attendance_exempt: boolean; valid_from: string; valid_to: string | null; is_current: boolean }

/**
 * Tiempo → Horarios (TUR-1). Jornadas y horarios con sus días; la jornada máxima la valida el servidor con los
 * parámetros legales (lo «por validar» vuelve como aviso). La asignación a un trabajador tiene vigencia: asignar
 * desde una fecha cierra la anterior (regla 2).
 */
export function WorkSchedulesScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [reloadKey, setReloadKey] = useState(0)
  const [editing, setEditing] = useState<WorkSchedule | 'new' | null>(null)
  const [assigning, setAssigning] = useState(false)
  const [warnings, setWarnings] = useState<Issue[]>([])

  const columns: Array<TableColumn<WorkSchedule>> = [
    { key: 'name', label: t('tur.col_name'), hideable: false, width: 240, render: (r) => <><b>{r.name}</b><span className="sub2">{r.code}</span></> },
    { key: 'kind', label: t('tur.col_kind'), render: (r) => t(`tur.kind_${r.kind}`) },
    { key: 'weekly_hours', label: t('tur.col_weekly'), render: (r) => t('tur.hours_n', { n: r.weekly_hours }) },
    { key: 'days', label: t('tur.col_days'), render: (r) => t('tur.working_days_n', { n: r.working_days ?? 0 }) },
    { key: 'status', label: t('tur.col_status'), render: (r) => <span className={`st ${r.status === 'active' ? 'ok' : 'ne'}`}>{t(`tur.status_${r.status}`)}</span> },
  ]
  const filters: TableFilter[] = [
    { key: 'status', label: t('tur.col_status'), options: ['active', 'archived'].map((s) => ({ value: s, label: t(`tur.status_${s}`) })) },
    { key: 'kind', label: t('tur.col_kind'), options: SCHEDULE_KINDS.map((k) => ({ value: k, label: t(`tur.kind_${k}`) })) },
  ]

  return (
    <>
      <PageHeader
        title={t('tur.schedules_title')}
        sub={t('tur.schedules_sub')}
        actions={<>
          {can('time.schedules.update') && <button type="button" className="btn btn-sec" onClick={() => setAssigning(true)}>{t('tur.assign_schedule')}</button>}
          {can('time.schedules.create') && <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>{t('tur.new_schedule')}</button>}
        </>}
      />
      <main className="main" id="contenido" tabIndex={-1}>
        {warnings.length > 0 && (
          <Notice tone="warn" title={t('tur.saved_with_warnings')} onDismiss={() => setWarnings([])}>
            <ul className="list-unstyled mb-0">{warnings.map((w, i) => <li key={i}>{w.message}</li>)}</ul>
          </Notice>
        )}
        <DataTable<WorkSchedule>
          resource="work-schedules"
          endpoint="/work-schedules"
          defaultSort="name"
          searchLabel={t('tur.search')}
          reloadKey={reloadKey}
          rowKey={(r) => r.id}
          columns={columns}
          filters={filters}
          empty={<EmptyState title={t('tur.schedules_empty_title')} text={t('tur.schedules_empty_text')} />}
          rowActions={(r) => <button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing(r)}>{t('tur.open')}</button>}
        />
      </main>
      {editing && <ScheduleForm schedule={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={(w) => { setWarnings(w); setReloadKey((k) => k + 1) }} toast={toast} />}
      {assigning && <AssignPanel onClose={() => setAssigning(false)} toast={toast} />}
      {toastNode}
    </>
  )
}

function ScheduleForm({ schedule, onClose, onSaved, toast }: { schedule: WorkSchedule | null; onClose: () => void; onSaved: (warnings: Issue[]) => void; toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const [form, setForm] = useState({
    code: schedule?.code ?? '', name: schedule?.name ?? '', kind: schedule?.kind ?? 'fixed', break_minutes: String(schedule?.break_minutes ?? 60),
    tolerance_minutes: String(schedule?.tolerance_minutes ?? 0), flex_window_minutes: schedule?.flex_window_minutes === null || schedule?.flex_window_minutes === undefined ? '' : String(schedule.flex_window_minutes),
    cycle_days: String(schedule?.cycle_days ?? 7), weekly_hours: schedule?.weekly_hours ?? '',
  })
  const [days, setDays] = useState(() => weekForm(schedule?.days, schedule?.cycle_days ?? 7))
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const cyclic = form.kind === 'rotating' || form.kind === 'atypical'
  const locked = schedule?.in_use === true

  useEffect(() => {
    const n = cyclic ? Math.max(1, Math.min(56, Number(form.cycle_days) || 7)) : 7
    setDays((d) => (d.length === n ? d : weekForm(d.map((x) => ({ ...x, break_start: null, break_end: null, crosses_midnight: false, expected_minutes: 0, start_time: x.start_time || null, end_time: x.end_time || null })), n)))
  }, [cyclic, form.cycle_days])

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    const body: Record<string, unknown> = locked ? { name: form.name } : {
      name: form.name, kind: form.kind, break_minutes: Number(form.break_minutes || 0), tolerance_minutes: Number(form.tolerance_minutes || 0),
      flex_window_minutes: form.kind === 'flexible' && form.flex_window_minutes !== '' ? Number(form.flex_window_minutes) : null,
      cycle_days: cyclic ? Number(form.cycle_days) : null, weekly_hours: form.weekly_hours.trim() === '' ? null : form.weekly_hours.trim(), days: daysBody(days),
    }
    try {
      const res = schedule
        ? await api.request<{ meta?: { warnings?: Issue[] } }>(`/work-schedules/${schedule.id}`, 'PATCH', body)
        : await api.post<{ meta?: { warnings?: Issue[] } }>('/work-schedules', { ...body, code: form.code })
      toast(t('tur.saved'))
      // Ya quedó guardado: el panel se cierra y los avisos se leen en la lista (dejarlo abierto invitaba a guardar dos veces).
      onSaved(res.meta?.warnings ?? [])
      onClose()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }

  async function transition(action: 'archive' | 'restore') {
    if (!schedule) return
    try {
      await api.post(`/work-schedules/${schedule.id}/${action}`, {})
      toast(t(`tur.done_${action}`))
      onSaved([])
      onClose()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('tur.error'), 'error')
    }
  }

  const footer = (
    <>
      {schedule && can('time.schedules.archive') && schedule.allowed_actions.map((a) => (
        <button key={a} type="button" className="btn btn-sec" onClick={() => void transition(a as 'archive' | 'restore')}>{t(`tur.action_${a}`)}</button>
      ))}
      <button type="submit" form="horario" className="btn btn-primary" disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t('tur.save')}</button>
    </>
  )

  return (
    <SidePanel title={schedule ? schedule.name : t('tur.new_schedule')} onClose={onClose} closeLabel={t('common.close')} footer={footer}>
      {locked && <Notice tone="info">{t('tur.schedule_locked')}</Notice>}
      <form id="horario" onSubmit={submit} noValidate>
        <div className="row g-2 mb-3">
          <div className="col-4">
            <label className="form-label" htmlFor="ws-code">{t('tur.code')} *</label>
            <input id="ws-code" className={`form-control${errors.code ? ' is-invalid' : ''}`} value={form.code} disabled={schedule !== null} onChange={(e) => setForm((f) => ({ ...f, code: e.target.value }))} />
            {errors.code && <div className="invalid-feedback" role="alert">{errors.code}</div>}
          </div>
          <div className="col-8">
            <label className="form-label" htmlFor="ws-name">{t('tur.col_name')} *</label>
            <input id="ws-name" className={`form-control${errors.name ? ' is-invalid' : ''}`} value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} />
            {errors.name && <div className="invalid-feedback" role="alert">{errors.name}</div>}
          </div>
        </div>
        <fieldset disabled={locked}>
          <div className="row g-2 mb-3">
            <div className="col-6">
              <label className="form-label" htmlFor="ws-kind">{t('tur.col_kind')}</label>
              <select id="ws-kind" className="form-select" value={form.kind} onChange={(e) => setForm((f) => ({ ...f, kind: e.target.value as WorkSchedule['kind'] }))}>
                {SCHEDULE_KINDS.map((k) => <option key={k} value={k}>{t(`tur.kind_${k}`)}</option>)}
              </select>
            </div>
            <div className="col-6">
              <label className="form-label" htmlFor="ws-weekly">{t('tur.weekly_hours')}</label>
              <input id="ws-weekly" inputMode="decimal" className={`form-control${errors.weekly_hours ? ' is-invalid' : ''}`} placeholder={t('tur.weekly_auto')} value={form.weekly_hours} onChange={(e) => setForm((f) => ({ ...f, weekly_hours: e.target.value }))} />
              {errors.weekly_hours && <div className="invalid-feedback" role="alert">{errors.weekly_hours}</div>}
            </div>
            <div className="col-4">
              <label className="form-label" htmlFor="ws-break">{t('tur.break_minutes')}</label>
              <input id="ws-break" type="number" min={0} className="form-control" value={form.break_minutes} onChange={(e) => setForm((f) => ({ ...f, break_minutes: e.target.value }))} />
            </div>
            <div className="col-4">
              <label className="form-label" htmlFor="ws-tol">{t('tur.tolerance')}</label>
              <input id="ws-tol" type="number" min={0} className="form-control" value={form.tolerance_minutes} onChange={(e) => setForm((f) => ({ ...f, tolerance_minutes: e.target.value }))} />
            </div>
            {form.kind === 'flexible' && (
              <div className="col-4">
                <label className="form-label" htmlFor="ws-flex">{t('tur.flex_window')}</label>
                <input id="ws-flex" type="number" min={0} className="form-control" value={form.flex_window_minutes} onChange={(e) => setForm((f) => ({ ...f, flex_window_minutes: e.target.value }))} />
              </div>
            )}
            {cyclic && (
              <div className="col-4">
                <label className="form-label" htmlFor="ws-cycle">{t('tur.cycle_days')}</label>
                <input id="ws-cycle" type="number" min={1} max={56} className="form-control" value={form.cycle_days} onChange={(e) => setForm((f) => ({ ...f, cycle_days: e.target.value }))} />
              </div>
            )}
          </div>
          <table className="table table-sm">
            <caption>{t('tur.days_caption')}</caption>
            <thead><tr><th scope="col">{t('tur.day')}</th><th scope="col">{t('tur.works')}</th><th scope="col">{t('tur.start')}</th><th scope="col">{t('tur.end')}</th></tr></thead>
            <tbody>
              {days.map((d, i) => (
                <tr key={d.day_index}>
                  <th scope="row">{cyclic ? t('tur.day_n', { n: d.day_index }) : t(`tur.weekday_${d.day_index}`)}</th>
                  <td><input type="checkbox" className="form-check-input" aria-label={t('tur.works')} checked={d.is_working} onChange={(e) => setDays((all) => all.map((x, j) => (j === i ? { ...x, is_working: e.target.checked } : x)))} /></td>
                  <td><input type="time" className="form-control form-control-sm" aria-label={t('tur.start')} value={d.start_time} disabled={!d.is_working} onChange={(e) => setDays((all) => all.map((x, j) => (j === i ? { ...x, start_time: e.target.value } : x)))} /></td>
                  <td><input type="time" className="form-control form-control-sm" aria-label={t('tur.end')} value={d.end_time} disabled={!d.is_working} onChange={(e) => setDays((all) => all.map((x, j) => (j === i ? { ...x, end_time: e.target.value } : x)))} /></td>
                </tr>
              ))}
            </tbody>
          </table>
          {errors.days && <p className="text-danger" role="alert">{errors.days}</p>}
          {schedule && <p className="sub2">{schedule.days.filter((d) => d.is_working).map((d) => `${t(`tur.weekday_short_${((d.day_index - 1) % 7) + 1}`)} ${hoursLabel(d.expected_minutes)}`).join(' · ')}</p>}
        </fieldset>
      </form>
    </SidePanel>
  )
}

function AssignPanel({ onClose, toast }: { onClose: () => void; toast: Toast }) {
  const { t, locale } = useT()
  const [person, setPerson] = useState<Person | null>(null)
  const [schedules, setSchedules] = useState<WorkSchedule[]>([])
  const [scheduleId, setScheduleId] = useState('')
  const [from, setFrom] = useState('')
  const [reason, setReason] = useState('')
  const [history, setHistory] = useState<History[]>([])
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    void api.get<{ data: WorkSchedule[] }>('/work-schedules?filter[status]=active').then((r) => setSchedules(r.data)).catch(loadFailed(() => setSchedules([])))
  }, [])
  const loadHistory = useCallback((id: string) => {
    void api.get<{ data: History[] }>(`/employments/${id}/work-schedules`).then((r) => setHistory(r.data)).catch(loadFailed(() => setHistory([])))
  }, [])
  useEffect(() => { if (person) loadHistory(person.id); else setHistory([]) }, [person, loadHistory])

  const search = useCallback(async (q: string): Promise<Person[]> => {
    const p = new URLSearchParams({ per_page: '10', 'filter[status]': 'active' })
    if (q !== '') p.set('q', q)
    const r = await api.get<{ data: Array<{ id: string; person_name?: string | null; employee_code: string }> }>(`/employments?${p.toString()}`)
    return r.data.map((e) => ({ id: e.id, name: e.person_name ?? e.employee_code, detail: e.employee_code }))
  }, [])

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    if (!person) return
    setBusy(true)
    setErrors({})
    try {
      await api.post(`/employments/${person.id}/work-schedules`, { work_schedule_id: scheduleId || null, effective_from: from, reason: reason || null })
      toast(t('tur.assigned'))
      loadHistory(person.id)
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <SidePanel title={t('tur.assign_schedule')} onClose={onClose} closeLabel={t('common.close')}
      footer={<button type="submit" form="asignar-horario" className="btn btn-primary" disabled={busy || !person}>{busy && <span className="spin" aria-hidden="true" />}{t('tur.assign')}</button>}>
      <form id="asignar-horario" onSubmit={submit} noValidate>
        <div className="mb-3"><PersonPicker label={t('tur.worker')} value={person} onChange={setPerson} search={search} required /></div>
        <div className="mb-3">
          <label className="form-label" htmlFor="as-sch">{t('tur.schedule')} *</label>
          <select id="as-sch" className={`form-select${errors.work_schedule_id ? ' is-invalid' : ''}`} value={scheduleId} onChange={(e) => setScheduleId(e.target.value)}>
            <option value="">{t('tur.choose')}</option>
            {schedules.map((s) => <option key={s.id} value={s.id}>{s.name} · {t('tur.hours_n', { n: s.weekly_hours })}</option>)}
          </select>
          {errors.work_schedule_id && <div className="invalid-feedback" role="alert">{errors.work_schedule_id}</div>}
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="as-from">{t('tur.effective_from')} *</label>
          <input id="as-from" type="date" className={`form-control${errors.effective_from ? ' is-invalid' : ''}`} value={from} onChange={(e) => setFrom(e.target.value)} />
          {errors.effective_from && <div className="invalid-feedback" role="alert">{errors.effective_from}</div>}
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="as-reason">{t('tur.reason')}</label>
          <input id="as-reason" className="form-control" value={reason} onChange={(e) => setReason(e.target.value)} />
        </div>
      </form>
      {person && (
        <section aria-label={t('tur.history')}>
          <h3 className="h6">{t('tur.history')}</h3>
          {history.length === 0 ? <p className="sub2">{t('tur.history_empty')}</p> : (
            <ul className="list-unstyled">
              {history.map((h) => (
                <li key={h.id} className="mb-1">
                  <b>{h.work_schedule_name ?? t('tur.exempt')}</b>
                  <span className="sub2"> · {t('tur.validity', { from: formatDate(locale, h.valid_from), to: h.valid_to ? formatDate(locale, h.valid_to) : t('tur.open_end') })}</span>
                  {h.is_current && <span className="st ok"> {t('tur.current')}</span>}
                </li>
              ))}
            </ul>
          )}
        </section>
      )}
    </SidePanel>
  )
}
