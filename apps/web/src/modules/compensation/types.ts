import type { StatusTone } from '@/ui/components/Status'

export type Money = { amount: string; currency: string }

export type SalaryBand = {
  id: string
  band_key: string
  name: string
  job_level_id: string | null
  job_family_id: string | null
  job_category_id: string | null
  job_profile_id: string | null
  legal_entity_id: string | null
  site_id: string | null
  country_code: string | null
  min?: Money
  mid?: Money
  max?: Money
  valid_from: string
  valid_to: string | null
  change_reason: string | null
}

export type BandOutlier = {
  employment_id: string
  full_name: string
  employee_code: string | null
  org_unit_name: string | null
  band_position: 'below' | 'above'
  band: { id: string; name: string; min?: Money; max?: Money } | null
  compa_ratio: string | null
  base_salary: Money | null
}

export type ReviewCycle = {
  id: string
  name: string
  fiscal_year: number
  legal_entity_id: string | null
  effective_on: string
  proposals_due_on: string | null
  budget?: Money
  status: string
  allowed_actions: string[]
  counts: Record<string, number>
}

export type Proposal = {
  id: string
  cycle_id: string
  employment_id: string
  full_name: string | null
  employee_code: string | null
  current: Money
  proposed: Money
  increase_pct: string | null
  justification: string | null
  status: string
  band_position: string | null
  compa_ratio?: string | null
  performance_score?: string | null
  guideline_pct: string | null
  exceeds_budget: boolean
  out_of_band: boolean
  allowed_actions: string[]
}

export type BudgetLine = {
  org_unit_id: string
  org_unit_name: string | null
  budget: Money | null
  proposed: Money
  available: Money | null
  exceeded: boolean
  proposals_over_budget: number
}

export type BudgetStatus = { units: BudgetLine[]; total: { budget: Money; proposed: Money; available: Money; exceeded: boolean } }

export type CategoryChart = {
  categories: Array<{ id: string; code: string; name: string; functions: string | null; responsibility_level: string | null; requirements: string | null; complete: boolean; job_profiles: Array<{ id: string; code: string; name: string }> }>
  profiles_without_category: Array<{ id: string; code: string; name: string }>
  issues: Array<{ code: string; message: string }>
  compliant: boolean
}

export type SalaryPolicy = { id: string; legal_entity_id: string; title: string; criteria: string | null; version: number; status: 'draft' | 'published' | 'archived'; valid_from: string; valid_to: string | null; published_at: string | null; communications: { total: number; acknowledged: number } }

export type PolicyCommunication = {
  id: string
  salary_policy_id: string
  policy_title?: string | null
  policy_version?: number | null
  policy_criteria?: string | null
  employment_id: string
  full_name?: string | null
  trigger_kind: string
  communicated_at: string
  acknowledged_at: string | null
  acknowledged_by_name: string | null
}

export type EquityLine = {
  id: string
  job_category_id: string
  job_category_name: string | null
  headcount_female: number
  headcount_male: number
  avg_salary_female: Money | null
  avg_salary_male: Money | null
  gap_pct: string | null
  previous_gap_pct: string | null
  is_suppressed: boolean
  requires_justification: boolean
  justification: string | null
  correction_plan: string | null
  correction_due_on: string | null
}

export type EquityReport = {
  id: string
  legal_entity_id: string
  reference_date: string
  status: 'draft' | 'final'
  min_group_size: number
  threshold_pct: string | null
  excluded: Record<string, number>
  lines?: EquityLine[]
  aggregated_line?: { headcount_female: number; headcount_male: number; gap_pct: string | null; is_suppressed: boolean } | null
}

export const CYCLE_TONE: Record<string, StatusTone> = {
  draft: 'gr', open: 'in', hr_review: 'wa', finance_review: 'wa', executive_review: 'wa', approved: 'ok', applied: 'ok', cancelled: 'er',
}

export const PROPOSAL_TONE: Record<string, StatusTone> = {
  draft: 'gr', submitted: 'in', hr_approved: 'wa', finance_approved: 'wa', approved: 'ok', applied: 'ok', rejected: 'er',
}

/** Acciones de la campaña en el orden en que se muestran; la API dice cuáles proceden (allowed_actions). */
export const CYCLE_ACTIONS: ReadonlyArray<{ action: string; path: string; permission: string }> = [
  { action: 'launch', path: 'launch', permission: 'compensation.cycles.open' },
  { action: 'close_proposals', path: 'close-proposals', permission: 'compensation.cycles.submit' },
  { action: 'send_to_finance', path: 'send-to-finance', permission: 'compensation.proposals.approve' },
  { action: 'approve', path: 'approve', permission: 'compensation.cycles.approve' },
  { action: 'return', path: 'return', permission: 'compensation.cycles.approve' },
  { action: 'apply', path: 'apply', permission: 'compensation.cycles.apply' },
  { action: 'cancel', path: 'cancel', permission: 'compensation.cycles.close' },
]
