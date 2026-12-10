import type { StatusTone } from '@/ui/components/Status'

/**
 * ENC-1 a ENC-8 · Tipos de encuestas, resultados y planes de acción. Puntajes, eNPS, umbrales y agrupaciones los
 * calcula la API (reglas 11 y 14): aquí solo se formatea lo que llega.
 */

export type SurveyStatus = 'draft' | 'scheduled' | 'open' | 'closed' | 'results_published' | 'archived'
export type QuestionKind = 'scale' | 'single_choice' | 'multiple_choice' | 'text' | 'enps' | 'matrix'
export type PlanStatus = 'draft' | 'active' | 'completed' | 'cancelled'

export const SURVEY_TONE: Record<SurveyStatus, StatusTone> = { draft: 'gr', scheduled: 'in', open: 'ok', closed: 'wa', results_published: 'in', archived: 'gr' }
export const PLAN_TONE: Record<PlanStatus, StatusTone> = { draft: 'gr', active: 'in', completed: 'ok', cancelled: 'gr' }
export const QUESTION_KINDS: QuestionKind[] = ['scale', 'single_choice', 'multiple_choice', 'text', 'enps', 'matrix']
export const SURVEY_KINDS = ['climate', 'engagement', 'onboarding', 'exit', 'pulse', 'enps', 'custom'] as const

export type Option = { value: string; label: string }

export type Question = {
  id?: string
  question_code: string
  section?: string | null
  text: string
  kind: QuestionKind
  dimension?: string | null
  options?: Option[] | null
  scale_min?: number | null
  scale_max?: number | null
  is_required?: boolean
  translations?: Record<string, { text: string }> | null
  logic?: { question_code: string; in: string[] } | null
}

export type Audience = { legal_entity_id?: string | null; site_id?: string | null; org_unit_id?: string | null; job_level_id?: string | null; include_all?: boolean }

export type Survey = {
  id: string
  title: string
  kind: string
  description: string | null
  is_anonymous: boolean
  min_responses_per_segment: number
  version: number
  previous_version_id: string | null
  template_code: string | null
  dimensions: string[]
  languages: string[]
  opens_at: string | null
  closes_at: string | null
  delivery: 'manual' | 'automatic'
  trigger: 'none' | 'hire_milestone' | 'exit'
  trigger_day_offset: number | null
  recurrence: 'none' | 'weekly' | 'monthly' | 'quarterly'
  status: SurveyStatus
  allowed_actions: string[]
  participation: { invited: number; responded: number; participation_pct: number }
  questions?: Question[]
  audiences?: Audience[]
}

export type Template = { id: string | null; template_code: string | null; is_system: boolean; name: string; description: string | null; kind: string; dimensions: string[]; questions: Question[] }

export type Form = { survey_id: string; title: string; description: string | null; is_anonymous: boolean; anonymity_notice: string; closes_at: string | null; languages: string[]; language: string; questions: Question[]; has_responded: boolean }

export type MySurvey = { id: string; title: string; kind: string; is_anonymous: boolean; closes_at: string | null; has_responded: boolean }

export type Segment = { org_unit_id: string | null; name: string; grouped: boolean; invited: number | null; responded: number | null; participation_pct: number | null; insufficient: boolean }
export type Participation = { invited: number; responded: number; participation_pct: number; is_anonymous: boolean; segments: Segment[] }

export type EnpsValue = { responses: number; promoters: number; passives: number; detractors: number; promoters_pct: string; passives_pct: string; detractors_pct: string; score: string | null }

export type Results = {
  threshold: number
  responses: number | null
  insufficient: boolean
  participation: number
  dimensions: Array<{ dimension: string; name: string; score: string | null; responses: number | null; insufficient: boolean; previous_score: string | null; delta: string | null }>
  questions: Array<{ question_id: string; text: string; kind: string; responses: number | null; insufficient: boolean; average?: string; distribution?: Record<string, number> }>
  enps: (EnpsValue & { insufficient?: boolean }) | null
  previous: { survey_id: string; title: string; responses: number | null } | null
}

export type Heatmap = {
  threshold: number
  insufficient: boolean
  dimensions: Array<{ dimension: string; name: string }>
  organization: Record<string, string | null>
  rows: Array<{ org_unit_id: string | null; name: string; grouped: boolean; responses: number | null; insufficient: boolean; cells: Array<{ dimension: string; score: string | null; delta: string | null; insufficient: boolean }> }>
}

export type Comments = { threshold: number; insufficient: boolean; questions: Array<{ question_id: string; text: string; comments: string[]; insufficient: boolean }> }

export type EnpsBreakdown = { threshold: number; insufficient: boolean; enps: EnpsValue | null; by: string; segments: Array<{ segment: string | null; name: string; insufficient: boolean; enps: EnpsValue | null }> }

export type TrendPoint = { survey_id: string; title: string; kind: string; closed_at: string | null; responses: number | null; score: string | null; insufficient: boolean; change: string | null }

export type PlanItem = { id: string; description: string; owner_name: string | null; due_on: string | null; status: 'pending' | 'in_progress' | 'done' | 'dropped'; progress_note: string | null }

export type ActionPlan = {
  id: string
  survey_id: string
  survey_title: string | null
  org_unit_id: string | null
  org_unit_name: string | null
  title: string
  description: string | null
  dimension: string
  baseline_score: string | null
  current_score: string | null
  owner_name: string | null
  due_on: string | null
  progress: number
  status: PlanStatus
  overdue: boolean
  cancelled_reason: string | null
  allowed_actions: string[]
  items?: PlanItem[]
}

export type DashboardRow = { org_unit_id: string | null; name: string; plans: number; draft: number; active: number; completed: number; overdue: number; improved: number; compared: number; average_progress: number }
