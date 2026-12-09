import type { StatusTone } from '@/ui/components/Status'

/**
 * CAR-1 a CAR-7 · Tipos de desarrollo, carrera y sucesión. Brechas, avance, celdas de la 9-box y riesgo de sucesión los
 * calcula la API (regla 11): aquí solo se formatea.
 */

export type PlanStatus = 'draft' | 'active' | 'completed' | 'cancelled'
export type ActionKind = 'course' | 'mentoring' | 'project' | 'reading' | 'coaching' | 'rotation' | 'follow_up' | 'other'
export type Readiness = 'ready_now' | 'one_year' | 'two_years' | 'developing'
export type Level = 'low' | 'medium' | 'high'

export const PLAN_TONE: Record<PlanStatus, StatusTone> = { draft: 'gr', active: 'in', completed: 'ok', cancelled: 'gr' }
export const READINESS: Readiness[] = ['ready_now', 'one_year', 'two_years', 'developing']
export const READINESS_TONE: Record<Readiness, StatusTone> = { ready_now: 'ok', one_year: 'in', two_years: 'wa', developing: 'gr' }
export const ACTION_KINDS: ActionKind[] = ['course', 'mentoring', 'project', 'reading', 'coaching', 'rotation', 'follow_up', 'other']
export const LEVELS: Level[] = ['low', 'medium', 'high']

export type PlanAction = {
  id: string
  action_kind: ActionKind
  description: string
  source: 'gap' | 'suggested' | 'manual'
  competency_id: string | null
  competency_name: string | null
  current_level: number | null
  target_level: number | null
  course_title: string | null
  enrollment_status: string | null
  mentor_name: string | null
  owner_name: string | null
  due_on: string | null
  status: string
  progress_pct: number
  follow_up_notes: string | null
}

export type DevelopmentPlan = {
  id: string
  employment_id: string
  employee_name: string | null
  org_unit_name: string | null
  title: string
  origin: string
  target_job_profile_name: string | null
  starts_on: string | null
  due_on: string | null
  status: PlanStatus
  progress_pct: number
  employee_agreed_at: string | null
  employee_agreement_comment: string | null
  actions: PlanAction[]
  allowed_actions: string[]
}

export type Gap = {
  competency_id: string
  competency_name: string
  required_level: number
  current_level: string | null
  gap: string | null
  status: 'meets' | 'below' | 'not_assessed'
  suggested_actions?: Array<{ action_kind: ActionKind; description: string; competency_id: string; target_level: number }>
}

export type CareerGaps = { target_job_profile_name: string | null; competencies: Gap[]; summary: { required: number; meets: number; below: number; not_assessed: number }; notice: string }

export type PathStep = { id: string; from_job_profile_id: string | null; from_job_profile_name: string | null; job_profile_id: string; job_profile_name: string; step_order: number; typical_months: number | null; is_lateral: boolean; requirements: string | null }
export type CareerPath = { id: string; name: string; description: string | null; status: 'active' | 'archived'; steps: PathStep[]; allowed_actions: string[] }
export type MyPaths = { job_profile_name: string | null; employment_id: string | null; next_steps: Array<{ career_path_name: string; job_profile_id: string; job_profile_name: string; typical_months: number | null; is_lateral: boolean; requirements: string | null }>; notice: string }

export type Successor = { id: string; employment_id: string; name: string | null; readiness: Readiness; rank: number | null; notes: string | null; disclosed_at: string | null }
export type SuccessionPlan = {
  id: string
  position_code: string | null
  position_title: string | null
  org_unit_name: string | null
  incumbent_name: string | null
  criticality: Level
  vacancy_risk: Level | null
  status: 'active' | 'under_review' | 'archived'
  review_reason: string | null
  ready_now_count: number
  at_risk: boolean
  successors?: Successor[]
  allowed_actions: string[]
}
export type MatrixRow = {
  succession_plan_id: string
  position_code: string | null
  position_title: string | null
  org_unit_name: string | null
  incumbent_name: string | null
  criticality: Level
  status: string
  coverage: Record<Readiness, Array<{ employment_id: string; name: string | null; rank: number | null }>>
  at_risk: boolean
}
export type Matrix = { positions: MatrixRow[]; summary: { critical_positions: number; at_risk: number; without_successor: number; under_review: number } }
export type Nomination = { id: string; position_title: string; position_code: string | null; readiness: Readiness; disclosed_at: string | null }

export type Criterion = { key: string; label: string; weight: number }
export type Questionnaire = { id: string; name: string; description: string | null; criteria: Criterion[]; scale_max: number; low_cutoff: string; high_cutoff: string; status: 'active' | 'archived'; in_use: boolean }

export type Placement = {
  id: string
  employment_id: string
  name: string | null
  performance_score: number | null
  potential_score: number
  assessed_by_name: string | null
  assessed_at: string | null
  notes: string | null
  performance_explanation: Record<string, unknown> | null
  potential_explanation: Record<string, unknown> | null
  override_reason: string | null
}
export type NineBox = {
  cells: Array<{ cell: string; performance: number; potential: number; label: string; people: Placement[] }>
  no_performance_data: Placement[]
  pending?: Array<{ employment_id: string; name: string | null; proposed_performance_score: number | null }>
  distribution: Array<{ cell: string; count: number; pct: string }>
  total: number
  notice: string
  from_snapshot: boolean
}

export type Agreement = { id: string; description: string; owner_name: string | null; employee_name: string | null; due_on: string | null; hr_task_id: string | null; task_status: string | null }
export type TalentReview = {
  id: string
  name: string
  org_unit_id: string | null
  org_unit_name: string | null
  potential_questionnaire_id: string | null
  scheduled_on: string | null
  status: 'draft' | 'in_session' | 'closed'
  summary: string | null
  participants: Array<{ user_id: string; role: 'facilitator' | 'member'; name: string | null }>
  agreements: Agreement[]
  snapshot?: Record<string, unknown> | null
  allowed_actions: string[]
}
export const REVIEW_TONE: Record<TalentReview['status'], StatusTone> = { draft: 'gr', in_session: 'in', closed: 'ok' }
