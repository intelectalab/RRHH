import { formatNumber } from '@/lib/format'
import type { StatusTone } from '@/ui/components/Status'

/** BNF · Tipos de las respuestas de la API de beneficios (montos como {amount, currency}; los calcula el servidor). */
export type Money = { amount: string; currency: string }

export const CATEGORIES = ['insurance', 'health_plan', 'food', 'transport', 'education', 'discount', 'wellness', 'other'] as const

export type BenefitPlan = { id: string; code: string; name: string; description: string | null; cost_employer?: Money | null; cost_employee: Money | null; status: string }

export type BenefitRule = {
  id?: string
  legal_entity_id: string | null
  site_id: string | null
  org_unit_id: string | null
  include_subunits: boolean
  job_profile_id: string | null
  min_tenure_months: number | null
  employment_kind: string | null
  worker_category: string | null
}

export type Benefit = {
  id: string
  code: string
  name: string
  category: (typeof CATEGORIES)[number]
  description: string | null
  provider_name: string | null
  legal_entity_name?: string | null
  is_legal: boolean
  cost_employer?: Money | null
  cost_employee: Money | null
  payroll_concept_id: string | null
  payroll_concept_code?: string | null
  employer_payroll_concept_id: string | null
  employer_payroll_concept_code?: string | null
  requires_enrollment: boolean
  requires_approval: boolean
  allows_dependents: boolean
  max_dependents: number | null
  capacity: number | null
  show_value: boolean
  usage_instructions: string | null
  status: 'active' | 'archived'
  plans: BenefitPlan[]
  rules: BenefitRule[]
  enrolled_count: number
  allowed_actions: string[]
}

export type EnrollmentStatus = 'requested' | 'active' | 'rejected' | 'ended' | 'cancelled'

export const ENROLLMENT_TONE: Record<EnrollmentStatus, StatusTone> = { requested: 'wa', active: 'ok', rejected: 'er', ended: 'gr', cancelled: 'gr' }

export type Enrollment = {
  id: string
  benefit_id: string
  benefit_name: string
  benefit_category: string
  usage_instructions: string | null
  employment_id: string
  employee_code: string | null
  person_name: string | null
  plan_name: string | null
  status: EnrollmentStatus
  starts_on: string
  ends_on: string | null
  cost_employee: Money | null
  cost_employer?: Money | null
  outside_window: boolean
  exception_reason: string | null
  dependents: Array<{ id: string; relationship: string; full_name?: string | null }>
  decision_reason: string | null
  end_reason: string | null
  has_payroll_effect: boolean
  allowed_actions: string[]
}

export type EnrollmentWindow = { id: string; name: string; benefit_id: string | null; benefit_name: string | null; opens_on: string; closes_on: string; is_open: boolean; status: string; allowed_actions: string[] }

export type AvailableBenefit = Pick<Benefit, 'id' | 'code' | 'name' | 'category' | 'description' | 'provider_name' | 'is_legal' | 'requires_approval' | 'allows_dependents' | 'max_dependents' | 'usage_instructions' | 'cost_employee' | 'cost_employer'> & {
  plans: Array<{ id: string; code: string; name: string; description: string | null; cost_employee: Money | null; cost_employer?: Money | null }>
}

export type MyBenefits = {
  employments: Array<{
    employment_id: string
    legal_entity_name: string | null
    active: Enrollment[]
    requested: Enrollment[]
    history: Enrollment[]
    available: AvailableBenefit[]
    dependents: Array<{ id: string; full_name: string; relationship: string }>
    window_open: boolean
  }>
}

export type Eligibility = { benefit_id: string; benefit_name: string; eligible: boolean; reason: string | null; reason_text: string | null }

export type UnitCost = { as_of: string; units: Array<{ org_unit_id: string; org_unit_name: string; people: number; enrollments: number; employer_cost: Money; employee_cost: Money }>; totals: { employer_cost: Money[] } }

export function money(locale: string, m: Money | null | undefined): string {
  if (!m) return '—'
  return `${m.currency} ${formatNumber(locale, m.amount)}`
}
