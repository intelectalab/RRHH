import type { StatusTone } from '@/ui/components/Status'

/** CIN-1 a CIN-4 · Formas que devuelve la API de comunicación interna (las reglas y los cálculos viven en el servidor). */

export type AudienceRow = {
  legal_entity_id?: string | null
  site_id?: string | null
  org_unit_id?: string | null
  include_subunits?: boolean
  job_profile_id?: string | null
  manager_employment_id?: string | null
  employment_id?: string | null
}

export type CompanyEvent = {
  id: string
  title: string
  post_id: string | null
  starts_at: string | null
  ends_at: string | null
  all_day: boolean
  location_text: string | null
  status: 'scheduled' | 'cancelled'
  registration_required: boolean
  capacity: number | null
  registration_closes_at: string | null
  registered_count: number
  my_registration_status: 'registered' | 'cancelled' | 'attended' | 'no_show' | null
  can_register: boolean
}

export type ReadSummary = { recipients: number; read: number; confirmed: number; pending: number }

export type Announcement = {
  id: string
  title: string
  body: string | null
  kind: string
  status: 'draft' | 'in_review' | 'scheduled' | 'published' | 'archived'
  requires_read_confirmation: boolean
  is_pinned: boolean
  publish_at: string | null
  expires_at: string | null
  published_at: string | null
  version: number
  previous_post_id: string | null
  author_name: string | null
  team_only: boolean
  channels: string[]
  audience_all: boolean
  audience: AudienceRow[]
  audience_size: number | null
  review_comment: string | null
  is_automatic: boolean
  event: CompanyEvent | null
  my_read_at: string | null
  my_confirmed_at: string | null
  allowed_actions: string[]
  reads?: ReadSummary
}

export type ReadItem = {
  user_id: string
  employment_id: string | null
  employee_code: string | null
  name: string
  state: 'pending' | 'read' | 'read_unconfirmed' | 'confirmed'
  read_at: string | null
  confirmed_at: string | null
  via: 'web' | 'mobile' | 'kiosk' | 'paper' | null
  in_audience: boolean
}

export type Registration = { id: string; user_id: string; employment_id: string | null; employee_code: string | null; name: string; status: string; registered_at: string; cancelled_at: string | null }

export type Celebration = { kind: 'birthday' | 'anniversary'; date: string; day: string; employment_id: string; name: string; years: number | null; legal_entity_name: string | null }

export type CelebrationPreference = { show_birthday: boolean; chosen: boolean; organization_default: boolean; organization_hides_birthdays: boolean }

export type CelebrationTemplate = { id: string; kind: 'birthday' | 'anniversary'; title_template: string; body_template: string; is_active: boolean; variables: string[] }

export const POST_KINDS = ['news', 'notice', 'policy', 'event'] as const
export const POST_STATUSES = ['draft', 'in_review', 'scheduled', 'published', 'archived'] as const

export const STATUS_TONE: Record<Announcement['status'], StatusTone> = { draft: 'gr', in_review: 'wa', scheduled: 'in', published: 'ok', archived: 'gr' }
export const READ_TONE: Record<ReadItem['state'], StatusTone> = { pending: 'wa', read: 'ok', read_unconfirmed: 'in', confirmed: 'ok' }

/** Un datetime-local del navegador como ISO con la zona del navegador (el servidor guarda en UTC). */
export function localToIso(value: string): string | undefined {
  if (value === '') return undefined
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? undefined : d.toISOString()
}

/** ISO de la API a valor de un campo datetime-local. */
export function isoToLocal(iso: string | null | undefined): string {
  if (!iso) return ''
  const d = new Date(iso)
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}
