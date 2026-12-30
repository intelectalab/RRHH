'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { DecisionModal } from '@/modules/attendance/AttendanceScreen'
import { hm } from '@/modules/attendance/attendance'
import { ExportButton } from '@/modules/exports/ExportButton'
import { useSession } from '@/modules/session/SessionProvider'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { fromGrid, money, mondayOf, TIMESHEET_TONE, toGrid, weekDays, type ChargeableProject, type GridRow, type ProjectCostRow, type Timesheet } from './timesheets'

type Toast = (text: string, kind?: 'ok' | 'error') => void

/**
 * Tiempo → Hojas de tiempo (TSH-2, TSH-3, TSH-4). Mi semana: proyectos en filas y días en columnas, frente a lo
 * trabajado según asistencia; se envía a aprobación. Por aprobar: semanas enviadas del equipo o de mis proyectos.
 * Costeo: horas y costo del tiempo aprobado (el costo por persona solo llega con su permiso).
 */
export function TimesheetsScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState('mine')
  const items = [
    ...(can('time.timesheets.create') ? [{ id: 'mine', label: t('tms.tab_mine'), content: <MyWeek toast={toast} /> }] : []),
    ...(can('time.timesheets.approve') ? [{ id: 'decide', label: t('tms.tab_decide'), content: <ToDecide toast={toast} /> }] : []),
    { id: 'costs', label: t('tms.tab_costs'), content: <Costs toast={toast} /> },
  ]
  return (
    <>
      <PageHeader title={t('tms.title')} sub={t('tms.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs items={items} value={items.some((i) => i.id === tab) ? tab : (items[0]?.id ?? 'costs')} onChange={setTab} label={t('tms.title')} />
      </main>
      {toastNode}
    </>
  )
}

function MyWeek({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const [week, setWeek] = useState(mondayOf(localToday()))
  const [sheet, setSheet] = useState<Timesheet | null | false>(null)
  const [grid, setGrid] = useState<GridRow[]>([])
  const [projects, setProjects] = useState<ChargeableProject[]>([])
  const [justification, setJustification] = useState('')
  const [busy, setBusy] = useState(false)
  const [adding, setAdding] = useState('')

  const load = useCallback(async () => {
    setSheet(null)
    try {
      const list = await api.get<{ data: Timesheet[] }>(`/timesheets?filter[from]=${week}&filter[to]=${week}`)
      const own = list.data.find((s) => s.period_start === week)
      if (!own) {
        setSheet(false)
        setGrid([])
        return
      }
      const full = await api.get<{ data: Timesheet }>(`/timesheets/${own.id}`)
      setSheet(full.data)
      setGrid(toGrid(full.data.entries))
      setJustification(full.data.justification ?? '')
    } catch {
      setSheet(false)
    }
  }, [week])
  useEffect(() => { void load() }, [load])
  useEffect(() => {
    api.get<{ data: ChargeableProject[] }>(`/me/projects?date=${week}`).then((r) => setProjects(r.data)).catch(loadFailed(() => setProjects([])))
  }, [week])

  function fail(err: unknown) {
    const e = formErrors(err, t)
    toast(e.general ?? Object.values(e.fields)[0] ?? t('common.error'), 'error')
  }

  async function open(copy: boolean) {
    setBusy(true)
    try {
      await api.post('/timesheets', { period_start: week, copy_previous: copy })
      await load()
    } catch (err) { fail(err) } finally { setBusy(false) }
  }

  async function save(): Promise<Timesheet | null> {
    if (!sheet) return null
    setBusy(true)
    try {
      const r = await api.request<{ data: Timesheet }>(`/timesheets/${sheet.id}`, 'PATCH', { entries: fromGrid(grid), justification })
      setSheet(r.data)
      setGrid(toGrid(r.data.entries))
      toast(t('tms.saved'))
      return r.data
    } catch (err) { fail(err); return null } finally { setBusy(false) }
  }

  async function submit() {
    if (!sheet) return
    const saved = sheet.editable ? await save() : sheet
    if (!saved) return
    setBusy(true)
    try {
      const r = await api.post<{ data: Timesheet }>(`/timesheets/${saved.id}/submit`, { justification })
      setSheet(r.data)
      toast(t('tms.submitted'))
    } catch (err) { fail(err) } finally { setBusy(false) }
  }

  const days = weekDays(week)
  const comparison = new Map((sheet ? sheet.comparison?.days ?? [] : []).map((d) => [d.date, d]))
  const shift = (n: number) => setWeek(new Date(new Date(`${week}T12:00:00Z`).getTime() + n * 7 * 86400000).toISOString().slice(0, 10))

  return (
    <>
      <div className="d-flex flex-wrap gap-2 align-items-center mb-3">
        <button type="button" className="btn btn-ter btn-sm" onClick={() => shift(-1)}>{t('tms.prev_week')}</button>
        <strong>{t('tms.week_of', { from: formatDate(locale, days[0]), to: formatDate(locale, days[6]) })}</strong>
        <button type="button" className="btn btn-ter btn-sm" onClick={() => shift(1)}>{t('tms.next_week')}</button>
        {sheet && <span className={`chip chip-${TIMESHEET_TONE[sheet.status]}`}>{t(`tms.s_${sheet.status}`)}</span>}
      </div>
      {sheet === null && <span className="esq" style={{ width: 320 }} />}
      {sheet === false && (
        <EmptyState title={t('tms.none')} text={t('tms.none_text')}
          action={<div className="d-flex gap-2"><button type="button" className="btn btn-primary" disabled={busy} onClick={() => void open(false)}>{t('tms.open')}</button>
            <button type="button" className="btn btn-sec" disabled={busy} onClick={() => void open(true)}>{t('tms.copy_previous')}</button></div>} />
      )}
      {sheet && (
        <>
          {sheet.status === 'rejected' && sheet.decision_reason && <p className="alert alert-warning">{t('tms.returned', { reason: sheet.decision_reason })}</p>}
          <div className="table-responsive">
            <table className="table">
              <thead><tr>
                <th scope="col">{t('tms.project')}</th>
                {days.map((d) => <th key={d} scope="col" className="text-end">{formatDate(locale, d)}</th>)}
              </tr></thead>
              <tbody>
                {grid.map((r) => (
                  <tr key={r.key}>
                    <th scope="row">{r.label}</th>
                    {days.map((d) => (
                      <td key={d} className="text-end">
                        <input type="number" min="0" max="24" step="0.25" className="form-control form-control-sm text-end" style={{ width: 72 }} disabled={!sheet.editable}
                          aria-label={t('tms.hours_for', { project: r.label, date: formatDate(locale, d) })} value={r.hours[d] ?? ''}
                          onChange={(e) => setGrid((g) => g.map((x) => (x.key === r.key ? { ...x, hours: { ...x.hours, [d]: e.target.value } } : x)))} />
                      </td>
                    ))}
                  </tr>
                ))}
                <tr className="sub2">
                  <th scope="row">{t('tms.attendance')}</th>
                  {days.map((d) => {
                    const c = comparison.get(d)
                    return <td key={d} className={`text-end${c?.exceeds ? ' text-danger' : ''}`}>{c?.worked_minutes == null ? '—' : hm(c.worked_minutes)}{c?.exceeds && c.difference_minutes !== null ? ` (${c.difference_minutes > 0 ? '+' : '−'}${hm(Math.abs(c.difference_minutes))})` : ''}</td>
                  })}
                </tr>
              </tbody>
            </table>
          </div>
          {sheet.editable && (
            <div className="d-flex gap-2 align-items-end mb-3">
              <div>
                <label className="form-label" htmlFor="tms-add">{t('tms.add_project')}</label>
                <select id="tms-add" className="form-select" value={adding} onChange={(e) => setAdding(e.target.value)}>
                  <option value="">—</option>
                  {projects.flatMap((p) => [{ key: `${p.id}|`, label: `${p.code} ${p.name}` }, ...p.tasks.map((k) => ({ key: `${p.id}|${k.id}`, label: `${p.code} ${p.name} · ${k.name}` }))])
                    .filter((o) => !grid.some((g) => g.key === o.key)).map((o) => <option key={o.key} value={o.key}>{o.label}</option>)}
                </select>
              </div>
              <button type="button" className="btn btn-sec" disabled={adding === ''} onClick={() => {
                const [pid, tid] = adding.split('|')
                const p = projects.find((x) => x.id === pid)
                const task = p?.tasks.find((k) => k.id === tid)
                setGrid((g) => [...g, { key: adding, project_id: pid ?? '', project_task_id: tid ? tid : null, label: `${p?.code ?? ''} ${p?.name ?? ''}${task ? ` · ${task.name}` : ''}`, hours: {} }])
                setAdding('')
              }}>{t('tms.add')}</button>
            </div>
          )}
          {(sheet.requires_justification || sheet.justification) && (
            <div className="mb-3">
              <label className="form-label" htmlFor="tms-just">{t('tms.justification')}</label>
              <textarea id="tms-just" className="form-control" disabled={!sheet.editable} value={justification} onChange={(e) => setJustification(e.target.value)} />
              {sheet.requires_justification && <p className="sub2">{t('tms.justification_hint', { minutes: sheet.comparison?.tolerance_minutes ?? 0 })}</p>}
            </div>
          )}
          <p>{t('tms.total', { hours: sheet.total_hours })}</p>
          {sheet.editable && (
            <div className="d-flex gap-2">
              <button type="button" className="btn btn-sec" disabled={busy} onClick={() => void save()}>{t('tms.save')}</button>
              <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void submit()}>{t('tms.submit')}</button>
            </div>
          )}
        </>
      )}
    </>
  )
}

function ToDecide({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const [rows, setRows] = useState<Timesheet[] | null>(null)
  const [deciding, setDeciding] = useState<{ sheet: Timesheet; action: 'approve' | 'reject' } | null>(null)
  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: Timesheet[] }>('/timesheets?filter[to_decide]=1')).data)
    } catch {
      setRows([])
    }
  }, [])
  useEffect(() => { void load() }, [load])
  return (
    <>
      {rows === null && <span className="esq" style={{ width: 320 }} />}
      {rows !== null && rows.length === 0 && <EmptyState title={t('tms.none_to_decide')} text={t('tms.none_to_decide_text')} />}
      {rows !== null && rows.length > 0 && (
        <table className="table">
          <thead><tr><th scope="col">{t('tms.person')}</th><th scope="col">{t('tms.week')}</th><th scope="col" className="text-end">{t('tms.hours')}</th><th scope="col">{t('tms.justification')}</th><th scope="col"><span className="visually-hidden">{t('tms.actions')}</span></th></tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id}>
                <td>{r.person_name ?? '—'}</td>
                <td>{formatDate(locale, r.period_start)}</td>
                <td className="text-end">{r.total_hours}</td>
                <td className="sub2">{r.justification ?? '—'}</td>
                <td className="text-nowrap">
                  {r.allowed_actions.includes('approve') && <button type="button" className="btn btn-ter btn-sm" onClick={() => setDeciding({ sheet: r, action: 'approve' })}>{t('tms.approve')}</button>}
                  {r.allowed_actions.includes('reject') && <button type="button" className="btn btn-ter btn-sm" onClick={() => setDeciding({ sheet: r, action: 'reject' })}>{t('tms.return')}</button>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {deciding && (
        <DecisionModal
          title={t(deciding.action === 'approve' ? 'tms.approve_title' : 'tms.return_title', { name: deciding.sheet.person_name ?? '', date: formatDate(locale, deciding.sheet.period_start) })}
          required={deciding.action === 'reject'}
          endpoint={`/timesheets/${deciding.sheet.id}/${deciding.action}`}
          extra={{}}
          onClose={() => setDeciding(null)}
          onDone={() => { setDeciding(null); toast(t(deciding.action === 'approve' ? 'tms.approved' : 'tms.returned_ok')); void load() }}
        />
      )}
    </>
  )
}

function Costs({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const today = localToday()
  const [from, setFrom] = useState(`${today.slice(0, 7)}-01`)
  const [to, setTo] = useState(today)
  const [groupBy, setGroupBy] = useState<'project' | 'client' | 'cost_center' | 'person'>('project')
  const [rows, setRows] = useState<ProjectCostRow[] | null>(null)
  const load = useCallback(async () => {
    setRows(null)
    try {
      setRows((await api.get<{ data: ProjectCostRow[] }>(`/project-costs?from=${from}&to=${to}&group_by=${groupBy}`)).data)
    } catch (err) {
      setRows([])
      const e = formErrors(err, t)
      toast(e.general ?? Object.values(e.fields)[0] ?? t('common.error'), 'error')
    }
  }, [from, to, groupBy, t, toast])
  useEffect(() => { void load() }, [load])
  const person = groupBy === 'person'
  return (
    <>
      <div className="d-flex flex-wrap gap-2 align-items-end mb-3">
        <div><label className="form-label" htmlFor="tms-from">{t('tms.from')}</label><input id="tms-from" type="date" className="form-control" value={from} onChange={(e) => setFrom(e.target.value)} /></div>
        <div><label className="form-label" htmlFor="tms-to">{t('tms.to')}</label><input id="tms-to" type="date" className="form-control" value={to} onChange={(e) => setTo(e.target.value)} /></div>
        <div>
          <label className="form-label" htmlFor="tms-group">{t('tms.group_by')}</label>
          <select id="tms-group" className="form-select" value={groupBy} onChange={(e) => setGroupBy(e.target.value as typeof groupBy)}>
            {(['project', 'client', 'cost_center', 'person'] as const).map((g) => <option key={g} value={g}>{t(`tms.g_${g}`)}</option>)}
          </select>
        </div>
        <ExportButton resource="project_costs" filters={{ from, to, group_by: groupBy }} onError={(m) => toast(m, 'error')} onQueued={(m) => toast(m)} />
      </div>
      {rows === null && <span className="esq" style={{ width: 320 }} />}
      {rows !== null && rows.length === 0 && <EmptyState title={t('tms.costs_none')} text={t('tms.costs_none_text')} />}
      {rows !== null && rows.length > 0 && (
        <table className="table">
          <thead><tr>
            {person && <th scope="col">{t('tms.person')}</th>}
            <th scope="col">{t(`tms.g_${person ? 'project' : groupBy}`)}</th>
            <th scope="col" className="text-end">{t('tms.hours')}</th>
            <th scope="col" className="text-end">{t(person ? 'tms.person_cost' : 'tms.total_cost')}</th>
            {person && <th scope="col" className="text-end">{t('tms.hourly_cost')}</th>}
          </tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id}>
                {person && <td>{r.person_name ?? '—'}</td>}
                <td>{r.group_name || t('tms.no_group')}{r.uncosted_lines > 0 && <span className="sub2"> · {t('tms.uncosted', { count: r.uncosted_lines })}</span>}</td>
                <td className="text-end">{r.hours}</td>
                <td className="text-end">{money(person ? r.person_cost : r.total_cost, locale)}</td>
                {person && <td className="text-end">{money(r.hourly_cost, locale)}</td>}
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </>
  )
}
