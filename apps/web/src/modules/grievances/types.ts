import type { StatusTone } from '@/ui/components/Status'

export const CATEGORIES = ['sexual_harassment', 'workplace_harassment', 'discrimination', 'fraud', 'corruption', 'safety', 'ethics', 'retaliation', 'other'] as const

export type Deadline = { code: string; due_on: string; met_on: string | null; status: string; day_kind: string; days_remaining: number | null; days_late: number; parameter_value: number }
export type Communication = { id: string; kind: string; due_on: string | null; sent_on: string | null; status: string; has_receipt: boolean }
export type Measure = { id: string; measure: string; issued_on: string; implemented_on: string | null; status: string; detail: string | null }
export type CaseEvent = { event: string; on: string; by: string | null; detail: Record<string, unknown> | null }
export type Grievance = {
  id: string; number: string; channel_name: string; category: string; anonymous: boolean; received_by_third_party: boolean; status: string
  severity: string | null; procedure_stage: string | null; received_on: string; outcome: string | null; allowed_actions: string[]
  deadlines: Deadline[]; authority_communications: Communication[]; unread_messages?: number
  description?: string; incident_period?: string | null; location?: string | null; report?: string | null; decision?: string | null; resolution?: string | null
  reporter?: { name: string; contact: string | null } | null
  involved_people?: { reported_text: string | null; registered: { id: string; name: string; role: string }[] }
  investigators: { user_id: string; name?: string; role: string; active: boolean }[]
  protection_measures?: Measure[]; events?: CaseEvent[]; attachments?: { id: string; name: string }[]
}
export type Channel = { id: string; name: string; public_slug: string; public_path: string; allow_anonymous: boolean; is_active: boolean; categories: string[] | null
  receivers: { user_id: string; name: string }[]; receiver_candidates: { user_id: string; name: string }[] }

export type DisciplinaryCase = {
  id: string; number: string; employee_name: string; employment_id: string; kind: string; fault_type_name: string | null; severity: string | null
  internal_rule_reference: string | null; incident_on: string | null; opened_on: string; origin: string; status: string; defense_due_on: string | null
  charge_notified_on: string | null; defense_submitted_on: string | null; facts?: string; statement?: string | null; decision?: string | null
  measure?: { kind: string; effective_on: string; suspension_days: number | null; expires_on: string | null } | null; allowed_actions: string[]
}
export type FaultType = { id: string; code: string; name: string; severity: string; internal_rule_reference: string; defense_days: number | null; is_active: boolean }

export const GRIEVANCE_TONE: Record<string, StatusTone> = { received: 'in', admitted: 'in', under_investigation: 'wa', report_issued: 'wa', resolved: 'ok', closed: 'gr', dismissed: 'gr' }
export const DEADLINE_TONE: Record<string, StatusTone> = { running: 'in', met: 'ok', met_late: 'wa', overdue: 'er', cancelled: 'gr' }
export const DISCIPLINE_TONE: Record<string, StatusTone> = { open: 'in', charges_notified: 'in', awaiting_defense: 'wa', under_review: 'wa', decided: 'wa', sanctioned: 'ok', closed: 'gr', dismissed: 'gr' }
