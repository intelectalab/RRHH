/**
 * TUR-1 a TUR-6 · Tipos y ayudas de presentación de horarios y turnos. Aquí no se calcula nada legal ni de
 * asistencia (regla 11): jornadas, conflictos, horas planificadas y cobertura los entrega la API; la web solo
 * formatea minutos, arma rangos de fechas para pedirlos y ubica cada celda del planificador.
 */

export type ScheduleDay = { day_index: number; is_working: boolean; start_time: string | null; end_time: string | null; break_start: string | null; break_end: string | null; crosses_midnight: boolean; expected_minutes: number }
export type WorkSchedule = {
  id: string; code: string; name: string; kind: 'fixed' | 'flexible' | 'rotating' | 'shift_based' | 'atypical'
  weekly_hours: string; tolerance_minutes: number; break_minutes: number; break_is_paid: boolean; flex_window_minutes: number | null
  is_night: boolean; cycle_days: number | null; days: ScheduleDay[]; working_days?: number; status: 'active' | 'archived'; in_use?: boolean; allowed_actions: string[]
}
export type Shift = {
  id: string; code: string; name: string; kind: 'morning' | 'afternoon' | 'night' | 'split' | 'rotating' | 'custom'; site_id: string | null; site_name: string | null
  start_time: string; end_time: string; second_start_time: string | null; second_end_time: string | null; crosses_midnight: boolean; break_minutes: number
  duration_minutes: number; generates_night_hours: boolean; color: string | null; status: 'active' | 'archived'; allowed_actions: string[]
}
export type ShiftPattern = { id: string; code: string; name: string; cycle_length: number; days: Array<{ day: number; shift_id: string | null; shift_name: string | null; color: string | null; is_rest_day: boolean }>; status: 'active' | 'archived'; allowed_actions: string[] }
export type Segment = { starts_at: string; ends_at: string }
export type ShiftAssignment = {
  id: string; employment_id: string; date: string; shift_id: string | null; shift_name: string | null; shift_code: string | null; color: string | null
  segments: Segment[]; minutes: number; is_rest_day: boolean; status: 'planned' | 'published' | 'changed' | 'cancelled'; notes: string | null; allowed_actions: string[]
}
export type Issue = { code: string; employment_id?: string; date?: string; message: string }
export type BoardDay = { date: string; assignment: ShiftAssignment | null; absence: 'absence' | 'vacation' | null; holiday: string | null; issues: Issue[] }
export type BoardRow = { employment_id: string; person_name: string; employee_code: string | null; planned_minutes: number; expected_minutes: number; days: BoardDay[] }
export type Coverage = { date: string; scheduled: number; min_coverage: number | null; below: boolean }
export type PlanResult = { people: number; days: number; assignments: number; created: number; replaced: number; skipped_published: number; blocked: Issue[]; warnings: Issue[]; confirmed: boolean }
export type TimePolicy = {
  id: string; name: string; scope_level: 'organization' | 'legal_entity' | 'site' | 'org_unit'; legal_entity_id: string | null; legal_entity_name: string | null
  site_id: string | null; site_name: string | null; org_unit_id: string | null; org_unit_name: string | null; tolerance_minutes: number | null; rounding_minutes: number | null
  overtime_requires_approval: boolean; overtime_compensation: 'pay' | 'time_bank' | 'choice'; night_start: string | null; night_end: string | null
  work_schedule_id: string | null; work_schedule_name: string | null; limits_mode: 'warn' | 'block'; min_coverage: number | null; valid_from: string; valid_to: string | null; status: 'active' | 'archived'
}
export type MyDay = { employment_id: string; date: string; source: 'shift' | 'schedule' | 'policy' | 'none'; shift_assignment_id: string | null; shift_name: string | null; color: string | null; segments: Segment[]; expected_minutes: number; is_rest_day: boolean; is_holiday: boolean; holiday_name: string | null }
export type SwapRequest = {
  id: string; requester_employment_id: string; requester_name: string | null; counterpart_employment_id: string; counterpart_name: string | null; date: string | null
  requester_shift: ShiftAssignment | null; counterpart_shift: ShiftAssignment | null; status: 'pending' | 'accepted' | 'approved' | 'rejected' | 'cancelled'; reason: string | null; allowed_actions: string[]
}

export const SCHEDULE_KINDS = ['fixed', 'flexible', 'rotating', 'shift_based', 'atypical'] as const
export const SHIFT_KINDS = ['morning', 'afternoon', 'night', 'split', 'rotating', 'custom'] as const
export const WEEK = [1, 2, 3, 4, 5, 6, 7] as const

export const ASSIGNMENT_TONE: Record<ShiftAssignment['status'], string> = { planned: 'wa', published: 'ok', changed: 'in', cancelled: 'ne' }
export const SWAP_TONE: Record<SwapRequest['status'], string> = { pending: 'wa', accepted: 'in', approved: 'ok', rejected: 'er', cancelled: 'ne' }

/** 450 → «7:30»; 480 → «8:00». */
export function hoursLabel(minutes: number): string {
  const sign = minutes < 0 ? '-' : ''
  const m = Math.abs(Math.round(minutes))
  return `${sign}${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}`
}

/** «2026-12-10T22:00» → «22:00». */
export function clock(iso: string): string {
  return iso.slice(11, 16)
}

/** Tramos de un turno como «22:00–06:00 · 08:00–12:00». */
export function segmentsLabel(segments: Segment[]): string {
  return segments.map((s) => `${clock(s.starts_at)}–${clock(s.ends_at)}`).join(' · ')
}

/** Suma días a una fecha AAAA-MM-DD sin zona horaria. */
export function addDays(date: string, days: number): string {
  const d = new Date(`${date}T00:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}

/** Lunes de la semana de la fecha (las semanas del planificador empiezan en lunes). */
export function mondayOf(date: string): string {
  const d = new Date(`${date}T00:00:00Z`)
  const iso = d.getUTCDay() === 0 ? 7 : d.getUTCDay()
  return addDays(date, 1 - iso)
}

/** Fechas del rango, ambos extremos incluidos. */
export function rangeDates(from: string, to: string): string[] {
  const out: string[] = []
  for (let d = from; d <= to && out.length < 93; d = addDays(d, 1)) out.push(d)
  return out
}

/** Día de la semana 1 (lunes) … 7 (domingo). */
export function isoWeekday(date: string): number {
  const day = new Date(`${date}T00:00:00Z`).getUTCDay()
  return day === 0 ? 7 : day
}

/** Destino de una celda del planificador: «empleo|fecha». */
export function cellId(employmentId: string, date: string): string {
  return `${employmentId}|${date}`
}

export function parseCell(id: string): { employmentId: string; date: string } | null {
  const [employmentId, date] = id.split('|')
  return employmentId && date && /^\d{4}-\d{2}-\d{2}$/.test(date) ? { employmentId, date } : null
}

/** Días de un horario semanal para el formulario: los 7, con los que faltan como descanso. */
export function weekForm(days: ScheduleDay[] | undefined, cycle = 7): Array<{ day_index: number; is_working: boolean; start_time: string; end_time: string }> {
  return Array.from({ length: cycle }, (_, i) => {
    const d = days?.find((x) => x.day_index === i + 1)
    return { day_index: i + 1, is_working: d?.is_working ?? false, start_time: d?.start_time ?? '', end_time: d?.end_time ?? '' }
  })
}

/** Cuerpo de días para la API: solo los laborables con horas. */
export function daysBody(rows: Array<{ day_index: number; is_working: boolean; start_time: string; end_time: string }>): Array<{ day_index: number; is_working: boolean; start_time?: string; end_time?: string }> {
  return rows.map((r) => (r.is_working && r.start_time && r.end_time ? { day_index: r.day_index, is_working: true, start_time: r.start_time, end_time: r.end_time } : { day_index: r.day_index, is_working: false }))
}

/** Conflictos que bloquean frente a los que solo advierten, para el resumen de la vista previa. */
export function planSummary(r: PlanResult): { writes: number; blocked: number; warnings: number } {
  return { writes: r.created + r.replaced, blocked: r.blocked.length, warnings: r.warnings.length }
}
