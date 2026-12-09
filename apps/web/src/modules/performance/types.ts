/** OKR-1 a OKR-4 · CMP-1 a CMP-4 · Tipos de las respuestas de la API (el servidor calcula avances y brechas). */

export type GoalCycle = {
  id: string
  name: string
  starts_on: string
  ends_on: string
  definition_ends_on: string | null
  checkin_frequency_days: number | null
  effective_checkin_frequency_days: number
  requires_approval: boolean
  uses_weights: boolean
  status: 'draft' | 'active' | 'closed'
  objectives: number
  avg_progress_pct: string
}

export type Milestone = { title: string; done: boolean }

export type KeyResult = {
  id: string
  title: string
  metric_kind: 'number' | 'percent' | 'currency' | 'boolean' | 'milestone'
  start_value: string | null
  target_value: string | null
  current_value: string | null
  unit: string | null
  weight: string | null
  progress_pct: string
  status: string
  milestones: Milestone[] | null
}

export type ObjectiveStatus = 'draft' | 'pending_approval' | 'active' | 'at_risk' | 'closed' | 'cancelled'

export type Objective = {
  id: string
  goal_cycle_id: string | null
  cycle_name: string | null
  level: 'company' | 'org_unit' | 'individual'
  owner_employment_id: string | null
  owner_name: string | null
  org_unit_id: string | null
  org_unit_name: string | null
  parent_goal_id: string | null
  parent_title: string | null
  title: string
  description: string | null
  weight: string | null
  progress_pct: string
  status: ObjectiveStatus
  visibility: 'public' | 'team' | 'private'
  due_on: string | null
  confidence: 'low' | 'medium' | 'high' | null
  last_checkin_on: string | null
  stale: boolean
  return_reason: string | null
  final_score: string | null
  cancel_reason: string | null
  revision: number
  key_results: KeyResult[]
  revisions?: Array<{ revision: number; reason: string; created_at: string }>
  allowed_actions: string[]
}

export type CheckIn = {
  id: string
  key_result_title: string | null
  value: string | null
  progress_pct: string | null
  confidence: 'low' | 'medium' | 'high' | null
  comment: string | null
  checked_on: string
  evidence_url: string | null
  author_name: string | null
}

export type TreeNode = {
  id: string
  title: string
  level: Objective['level']
  status: ObjectiveStatus
  progress_pct: string
  owner_name: string | null
  org_unit_name: string | null
  stale: boolean
  children: TreeNode[]
}

export type DashboardUnit = {
  org_unit_id: string | null
  org_unit_name: string | null
  objectives: number
  at_risk: number
  stale: number
  pending_approval: number
  avg_progress_pct: string
}

export type Competency = {
  id: string
  code: string
  name: string
  description: string | null
  kind: 'core' | 'leadership' | 'functional' | 'technical'
  family: string | null
  scope: 'transversal' | 'specific'
  status: 'active' | 'archived'
  scale_version: number
  levels: Array<{ level: number; name: string; behaviors: string | null }>
  in_use: boolean
}

export type Requirement = { competency_id: string; code: string; name: string; family: string | null; required_level: number; weight: string | null }

export type CompetencyProfile = { job_profile_id: string; code: string; name: string; version: number | null; effective_on: string | null; requirements: Requirement[] }

export type Coverage = { job_profile_id: string; code: string; name: string; requirements: number; has_profile: boolean; version: number | null; occupants: number }

export type Skill = { id: string; code: string; name: string; category: string | null; kind: 'skill' | 'certification'; max_level: number; validity_months: number | null; status: 'active' | 'archived'; holders: number }

export type EmploymentSkill = {
  id: string
  employment_id: string
  person_name: string | null
  skill_id: string
  skill_name: string | null
  kind: 'skill' | 'certification' | null
  max_level: number | null
  declared_level: number | null
  level: number | null
  status: 'declared' | 'validated' | 'rejected' | 'expired'
  needs_revalidation: boolean
  expires_on: string | null
  revalidate_on: string | null
  certificate_number: string | null
  decision_comment: string | null
  can_validate?: boolean
  alert_on?: string | null
  days_left?: number | null
}

export type MatrixRow = {
  employment_id: string
  person_name: string | null
  org_unit_name: string | null
  skills: Record<string, { employment_skill_id: string; level: number | null; declared_level: number | null; status: EmploymentSkill['status']; expires_on: string | null; needs_revalidation: boolean }>
}

export type GapItem = {
  competency_id: string
  code: string
  name: string
  family: string | null
  required_level: number | null
  current_level: string | null
  source: string | null
  assessed_on: string | null
  gap: string | null
  state: 'met' | 'below' | 'not_assessed' | 'not_required'
}

export type Gaps = { job_profile_id: string | null; job_profile_name: string | null; items: GapItem[]; summary: { required: number; met: number; below: number; not_assessed: number } }

export type TeamGap = { competency_id: string; code: string; name: string; family: string | null; people: number; below: number; met: number; not_assessed: number; avg_gap: string | null }

export const OBJECTIVE_TONE: Record<ObjectiveStatus, 'ok' | 'wa' | 'er' | 'in' | 'gr'> = {
  draft: 'gr', pending_approval: 'in', active: 'ok', at_risk: 'wa', closed: 'gr', cancelled: 'er',
}

export const SKILL_TONE: Record<EmploymentSkill['status'], 'ok' | 'wa' | 'er' | 'in' | 'gr'> = {
  declared: 'in', validated: 'ok', rejected: 'er', expired: 'wa',
}
