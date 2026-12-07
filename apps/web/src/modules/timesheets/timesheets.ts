import { formatNumber } from '@/lib/format'

/**
 * TSH-2 · TSH-3 · TSH-4 · Tipos y ayudas de presentación de hojas de tiempo. La comparación con la asistencia, la
 * tolerancia, quién aprueba y el costo los decide la API; aquí solo se arma la grilla y se formatea.
 */

export type TimesheetStatus = 'open' | 'submitted' | 'approved' | 'rejected' | 'locked'
export const TIMESHEET_TONE: Record<TimesheetStatus, string> = { open: 'ne', submitted: 'in', approved: 'ok', rejected: 'wa', locked: 'ne' }

export type TimesheetEntry = { id?: string; project_id: string; project_code?: string; project_name?: string; project_task_id: string | null; task_name?: string | null; work_date: string; hours: string; notes?: string | null }
export type ComparisonDay = { date: string; imputed_minutes: number; worked_minutes: number | null; attendance_status: string | null; difference_minutes: number | null; exceeds: boolean }
export type Timesheet = {
  id: string
  employment_id: string
  person_name?: string | null
  period_start: string
  period_end: string
  status: TimesheetStatus
  total_hours: string
  justification?: string | null
  decision_reason?: string | null
  editable: boolean
  allowed_actions: string[]
  entries: TimesheetEntry[]
  comparison?: { tolerance_minutes: number; attendance_active: boolean; days: ComparisonDay[]; requires_justification: boolean }
  requires_justification?: boolean
}
export type ChargeableProject = { id: string; code: string; name: string; tasks: Array<{ id: string; code: string; name: string }> }
export type Money = { amount: string; currency: string }
export type ProjectCostRow = { id: string; group_by: string; group_key: string; group_name: string; hours: string; uncosted_lines: number; total_cost?: Money; person_name?: string | null; person_cost?: Money; hourly_cost?: Money }

/** Fila de la grilla: un proyecto (y tarea) con sus horas por día de la semana. */
export type GridRow = { key: string; project_id: string; project_task_id: string | null; label: string; hours: Record<string, string> }

export function weekDays(start: string): string[] {
  const base = new Date(`${start}T12:00:00Z`)
  return Array.from({ length: 7 }, (_, i) => new Date(base.getTime() + i * 86400000).toISOString().slice(0, 10))
}

export function mondayOf(date: string): string {
  const d = new Date(`${date}T12:00:00Z`)
  const shift = (d.getUTCDay() + 6) % 7
  return new Date(d.getTime() - shift * 86400000).toISOString().slice(0, 10)
}

export function toGrid(entries: TimesheetEntry[]): GridRow[] {
  const map = new Map<string, GridRow>()
  for (const e of entries) {
    const key = `${e.project_id}|${e.project_task_id ?? ''}`
    const row = map.get(key) ?? { key, project_id: e.project_id, project_task_id: e.project_task_id, label: `${e.project_code ?? ''} ${e.project_name ?? ''}${e.task_name ? ` · ${e.task_name}` : ''}`.trim(), hours: {} }
    row.hours[e.work_date] = e.hours
    map.set(key, row)
  }
  return [...map.values()]
}

export function fromGrid(rows: GridRow[]): Array<{ project_id: string; project_task_id: string | null; work_date: string; hours: string }> {
  return rows.flatMap((r) => Object.entries(r.hours)
    .filter(([, h]) => h !== '' && Number(h) > 0)
    .map(([date, h]) => ({ project_id: r.project_id, project_task_id: r.project_task_id, work_date: date, hours: h })))
}

export function money(m: Money | undefined | null, locale: string): string {
  if (!m) return '—'
  return `${m.currency} ${formatNumber(locale, m.amount)}`
}
