/**
 * ASI · Tipos y ayudas de presentación de asistencia. El navegador no calcula tiempos ni reglas (regla 11):
 * el tiempo trabajado, el tipo siguiente y la política de red los entrega la API; aquí solo se formatea.
 */

export const PUNCH_KINDS = ['in', 'out', 'break_start', 'break_end'] as const
export type PunchKind = (typeof PUNCH_KINDS)[number]

export const PUNCH_METHODS = ['web', 'app', 'qr', 'kiosk', 'pin', 'biometric', 'crew', 'api', 'import', 'manual'] as const
export const PUNCH_STATUSES = ['registered', 'with_incident', 'validated', 'replaced', 'duplicate'] as const
export type PunchStatus = (typeof PUNCH_STATUSES)[number]

export const DEVICE_KINDS = ['kiosk', 'biometric_clock', 'api', 'tablet', 'qr_station', 'mobile'] as const
export const DEVICE_CONNECTORS = ['api_json', 'generic_csv', 'zk_attlog'] as const

export type TimePunch = {
  id: string
  employment_id: string
  employee_name?: string | null
  employee_code?: string | null
  punched_at: string
  local_date: string
  local_time: string
  timezone: string
  kind: PunchKind
  method: string
  entry_type: 'original' | 'correction' | 'annulment'
  status: PunchStatus
  device_id?: string | null
  is_offline: boolean
  corrects_punch_id?: string | null
  correction_reason?: string | null
  registered_by_name?: string | null
  observations: string[]
  is_duplicate: boolean
  source_ref?: string | null
  employer_name?: string | null
  employer_tax_id?: string | null
  geofence_id?: string | null
  within_geofence?: boolean | null
  has_location?: boolean
  has_selfie?: boolean
  liveness_score?: number | null
  history?: TimePunch[]
}

/** ASI-3 · Condiciones de la marcación en la app que decide el servidor (geocerca, selfie y consentimiento). */
export type AppConditions = {
  app_allowed: boolean
  geofence_required: boolean
  geofence_mode: string
  zones: Array<{ name: string; radius_m: number }>
  selfie_required: boolean
  selfie_consent: boolean
  liveness_active: boolean
}

/** ASI-3 · Evidencia de una marca de la app; ubicación y foto solo llegan con el permiso biométrico. */
export type PunchEvidence = {
  id: string
  within_geofence: boolean | null
  geofence_name?: string | null
  liveness_score: number | null
  latitude?: number | null
  longitude?: number | null
  accuracy_m?: number | null
  selfie?: { mime: string; content_base64: string } | null
  selfie_available: boolean
}

/** ASI-5 · Cuadrilla de campo con su supervisor, punto de trabajo e integrantes con vigencia. */
export type CrewMember = { id: string; employment_id: string; employee_code?: string | null; employee_name: string; valid_from: string; valid_to: string | null; current: boolean }

export type AttendanceCrew = {
  id: string
  name: string
  supervisor_employment_id: string
  supervisor_name?: string | null
  site_id?: string | null
  site_name?: string | null
  geofence_id?: string | null
  geofence_name?: string | null
  status: 'active' | 'archived'
  member_count: number
  members?: CrewMember[]
  allowed_actions: string[]
}

export type MyCrew = Omit<AttendanceCrew, 'members'> & { date: string; members: Array<CrewMember & { last_kind: PunchKind | null; last_time: string | null }> }

export type Geofence = {
  id: string
  name: string
  site_id?: string | null
  site_name?: string | null
  latitude: number
  longitude: number
  radius_m: number
  status: 'active' | 'archived'
  allowed_actions: string[]
}

export type AttendanceToday = {
  employment_id: string
  date: string
  timezone: string
  server_time: string
  punches: TimePunch[]
  worked_minutes: number
  in_progress: boolean
  next_kind: PunchKind
  web_allowed: boolean
  network_restricted: boolean
  inside_network: boolean
  has_pin: boolean
  app?: AppConditions
}

export type PunchDevice = {
  id: string
  code: string
  name: string
  kind: string
  site_id?: string | null
  site_name?: string | null
  serial_number?: string | null
  timezone?: string | null
  connector: string
  status: 'active' | 'inactive' | 'lost'
  last_sync_at?: string | null
  pending_unmatched?: number | null
  device_token?: string | null
  allowed_actions: string[]
}

export type AttendanceNetwork = { id: string; name: string; cidr: string; legal_entity_id?: string | null; site_id?: string | null; is_active: boolean }

export type UnmatchedPunch = {
  id: string
  device_id?: string | null
  device_name?: string | null
  device_user_id: string
  punched_at: string
  kind?: string | null
  source: string
  status: 'pending' | 'resolved' | 'discarded'
}

export type IngestSummary = { received: number; recorded: number; already_received: number; duplicates: number; unmatched: number; rejected: Array<{ line: number; error: string }> }

export const PUNCH_TONE: Record<PunchStatus, string> = { registered: 'ok', with_incident: 'wa', validated: 'ok', replaced: 'ne', duplicate: 'ne' }

/** Minutos a horas y minutos («5 h 30 min»), con las palabras del idioma. */
export function splitMinutes(total: number): { h: number; m: number } {
  const safe = Math.max(0, Math.floor(total))
  return { h: Math.floor(safe / 60), m: safe % 60 }
}

/** Acciones de un dispositivo que la interfaz ofrece, según lo que permite el servidor. */
export function deviceActions(d: Pick<PunchDevice, 'allowed_actions'>): Array<'disable' | 'enable' | 'rotate_token'> {
  return (['disable', 'enable', 'rotate_token'] as const).filter((a) => d.allowed_actions.includes(a))
}

/** Cuerpo de la corrección: anular o cambiar hora y tipo; la hora local del formulario viaja con su zona. */
export function correctionBody(values: { annul: boolean; kind: string; localDateTime: string; offset: string; reason: string }): Record<string, unknown> {
  if (values.annul) return { annul: true, reason: values.reason.trim() }
  return {
    reason: values.reason.trim(),
    ...(values.kind ? { kind: values.kind } : {}),
    ...(values.localDateTime ? { punched_at: `${values.localDateTime}:00${values.offset}` } : {}),
  }
}

/** Desfase «±HH:MM» de una zona horaria en una fecha, tal como lo informa el navegador (solo presentación). */
export function zoneOffset(timeZone: string, at: Date): string {
  const parts = new Intl.DateTimeFormat('en-US', { timeZone, timeZoneName: 'longOffset' }).formatToParts(at)
  const name = parts.find((p) => p.type === 'timeZoneName')?.value ?? 'GMT'
  const m = /GMT([+-]\d{2}):?(\d{2})?/.exec(name)
  return m ? `${m[1]}:${m[2] ?? '00'}` : '+00:00'
}

const DEVICE_TOKEN_KEY = 'gestia.kiosk.token.'

/** El kiosko guarda su credencial en la tableta (no es un dato de usuario); si el almacenamiento falla, se pide otra vez. */
export function readDeviceToken(deviceId: string): string | null {
  try {
    return window.localStorage.getItem(DEVICE_TOKEN_KEY + deviceId)
  } catch {
    return null
  }
}

export function saveDeviceToken(deviceId: string, token: string | null): void {
  try {
    if (token) window.localStorage.setItem(DEVICE_TOKEN_KEY + deviceId, token)
    else window.localStorage.removeItem(DEVICE_TOKEN_KEY + deviceId)
  } catch {
    /* sin almacenamiento: el kiosko pedirá la credencial al recargar */
  }
}

export function newIdempotencyKey(): string {
  return typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`
}

/** ASI-8 · Día calculado por la API (estado, minutos y explicación); el navegador solo lo muestra. */
export type AttendanceDay = {
  id: string
  employment_id: string
  person_name?: string | null
  employee_code?: string | null
  date: string
  status: 'open' | 'complete' | 'incomplete' | 'absent' | 'justified' | 'holiday' | 'rest' | 'leave'
  scheduled_minutes?: number
  worked_minutes: number
  late_minutes: number
  early_leave_minutes?: number
  overtime_minutes: number
  night_minutes: number
  first_in?: string | null
  last_out?: string | null
  is_locked: boolean
  notes?: string[]
}

export const DAY_STATUSES = ['open', 'complete', 'incomplete', 'absent', 'justified', 'holiday', 'rest', 'leave'] as const

export const DAY_TONE: Record<AttendanceDay['status'], string> = {
  open: 'ne', complete: 'ok', incomplete: 'wa', absent: 'er', justified: 'in', holiday: 'ne', rest: 'ne', leave: 'in',
}

export type AttendanceIncident = {
  id: string
  employment_id: string
  person_name?: string | null
  attendance_day_id?: string | null
  date: string
  kind: string
  minutes?: number | null
  status: string
}

export type AttendanceCorrection = {
  id: string
  employment_id: string
  person_name?: string | null
  date: string
  kind: 'missing_punch' | 'wrong_time' | 'wrong_kind' | 'annul'
  proposed_punched_at?: string | null
  proposed_kind?: string | null
  reason: string
  status: 'pending' | 'approved' | 'rejected' | 'cancelled'
  decision_reason?: string | null
  approval_request_id?: string | null
  allowed_actions: string[]
}

export type DashboardPerson = { employment_id: string; person_name?: string | null; site_name?: string | null; status: string; first_in?: string | null; late_minutes: number }
export type AttendanceDashboard = {
  date: string
  totals: Record<'expected' | 'present' | 'absent' | 'late' | 'on_leave' | 'not_arrived' | 'off', number>
  sites: Array<{ site_id: string | null; site_name: string | null } & Record<string, number | string | null>>
  people: DashboardPerson[]
}

export type LegalRegisterRow = {
  legal_name: string
  tax_id: string
  employment_id: string
  person_name: string
  document_type?: string | null
  document_number?: string | null
  date: string
  time_in?: string | null
  time_out?: string | null
  worked_minutes: number
  overtime_minutes: number
  status: string
  corrections: Array<{ type: string; original?: string | null; corrected?: string | null; reason: string }>
}

/** BHO-1 · BHO-2 · Horas extra. */
export type OvertimeRequestRow = {
  id: string
  employment_id: string
  person_name?: string | null
  date: string
  minutes: number
  compensation: 'pay' | 'time_bank'
  reason: string
  status: 'pending' | 'approved' | 'rejected' | 'cancelled'
  is_after_the_fact: boolean
  detected_minutes?: number | null
  decision_reason?: string | null
  allowed_actions: string[]
}

export type OvertimeRecordRow = {
  id: string
  employment_id: string
  person_name?: string | null
  date: string
  tier: 'tier1' | 'tier2' | 'holiday' | 'rest_day' | 'night'
  minutes: number
  compensation: 'pay' | 'time_bank'
  status: string
}

/** Agrupa el sobretiempo pendiente por persona y día (la decisión es por día). */
export function groupPending(rows: OvertimeRecordRow[]): Array<{ key: string; employment_id: string; person_name: string; date: string; minutes: number; tiers: OvertimeRecordRow[] }> {
  const map = new Map<string, { key: string; employment_id: string; person_name: string; date: string; minutes: number; tiers: OvertimeRecordRow[] }>()
  for (const r of rows) {
    const key = `${r.employment_id}|${r.date}`
    const item = map.get(key) ?? { key, employment_id: r.employment_id, person_name: r.person_name ?? '—', date: r.date, minutes: 0, tiers: [] }
    item.minutes += r.minutes
    item.tiers.push(r)
    map.set(key, item)
  }
  return [...map.values()].sort((a, b) => (a.date === b.date ? a.person_name.localeCompare(b.person_name) : b.date.localeCompare(a.date)))
}

/** Minutos a «h:mm» (solo formato; los minutos los calcula la API). */
export function hm(total: number | null | undefined): string {
  const { h, m } = splitMinutes(total ?? 0)
  return `${h}:${String(m).padStart(2, '0')}`
}
