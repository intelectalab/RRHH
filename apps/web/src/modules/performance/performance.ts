/**
 * DES-1 a DES-6 · Tipos de la evaluación de desempeño. El navegador no calcula resultados ni pesos: los pide a la API
 * (regla 11); aquí solo se formatea y se arma lo que se envía.
 */

export type CycleStatus = 'draft' | 'nomination' | 'in_progress' | 'calibration' | 'results_published' | 'closed' | 'cancelled'
export type CycleKind = 'd90' | 'd180' | 'd270' | 'd360'
export type Relationship = 'self' | 'manager' | 'peer' | 'direct_report' | 'other'
export type ReviewStatus = 'pending' | 'in_progress' | 'submitted' | 'declined' | 'calibrated' | 'published' | 'acknowledged' | 'cancelled'

export const CYCLE_TONE: Record<CycleStatus, string> = { draft: 'ne', nomination: 'in', in_progress: 'in', calibration: 'wa', results_published: 'ok', closed: 'ne', cancelled: 'ne' }
export const REVIEW_TONE: Record<ReviewStatus, string> = { pending: 'wa', in_progress: 'in', submitted: 'ok', declined: 'ne', calibrated: 'ok', published: 'ok', acknowledged: 'ok', cancelled: 'ne' }
export const KINDS: CycleKind[] = ['d90', 'd180', 'd270', 'd360']
export const RELATIONSHIPS: Relationship[] = ['self', 'manager', 'peer', 'direct_report', 'other']

export type ReviewCycle = {
  id: string
  name: string
  description: string | null
  kind: CycleKind
  period_start: string
  period_end: string
  cutoff_date: string | null
  evaluation_due_on: string | null
  feedback_due_on: string | null
  legal_entity_id: string | null
  legal_entity_name: string | null
  review_template_id: string
  review_template_name: string | null
  goal_cycle_id?: string | null
  goal_cycle_name?: string | null
  self_weight: string | null
  manager_weight: string | null
  peer_weight: string | null
  report_weight: string | null
  other_weight: string | null
  min_anonymous_responses: number
  population_filters: { org_unit_ids?: string[]; site_ids?: string[]; job_profile_ids?: string[]; job_level_ids?: string[] } | null
  status: CycleStatus
  counts: { participants: number; excluded: number; acknowledged: number; reviews: number; reviews_submitted: number }
  allowed_actions: string[]
}

export type Participant = {
  id: string
  performance_cycle_id: string
  cycle_name: string | null
  employment_id: string
  employee_code: string | null
  person_name: string | null
  org_unit_name: string | null
  job_profile_name: string | null
  manager_name: string | null
  status: 'pending' | 'in_progress' | 'completed' | 'excluded'
  is_manual: boolean
  exclusion_reason: string | null
  progress: { reviews: number; submitted: number }
  final_score?: string | null
  final_rating_label?: string | null
  calibrated_score?: string | null
  calibrated_rating_label?: string | null
  acknowledged_at: string | null
  allowed_actions: string[]
}

export type Progress = {
  overdue: boolean
  evaluation_due_on: string | null
  grace_days: number
  by_org_unit: Array<{ org_unit_id: string | null; org_unit_name: string | null; participants: number; reviews: number; submitted: number; percent: string }>
  total: { reviews: number; submitted: number; percent: string }
}

export type ScaleLevel = { value: string; label: string; description: string | null }
export type RatingScale = { id: string; name: string; description: string | null; min_value: string; max_value: string; status: 'active' | 'archived'; levels: ScaleLevel[]; in_use: boolean }
export type Question = { id: string; text: string; kind: 'rating' | 'text' | 'choice'; is_required: boolean; competency_id: string | null; help_text: string | null; applies_to: Relationship[] | null }
export type Section = { id: string; title: string; kind: 'competencies' | 'goals' | 'questions' | 'summary'; weight: string | null; competencies_from_job_profile: boolean; questions: Question[] }
export type ReviewTemplate = {
  id: string
  name: string
  description: string | null
  rating_scale_id: string | null
  status: 'draft' | 'published' | 'archived'
  version: number
  sections: Section[]
  in_use: boolean
  allowed_actions: string[]
}

export type FormCompetency = { competency_id: string; name: string; description: string | null; required_level: number }
export type FormGoal = { goal_id: string; title: string; status: string; weight: string | null; progress_pct: string; final_score: string | null; attainment_pct: string; cycle_name: string | null }
export type FormSection = {
  id: string; title: string; kind: Section['kind']; weight: string | null; questions: Question[]; competencies: FormCompetency[]
  // OKR-5 · Sección de objetivos: viene del módulo de objetivos (solo lectura).
  goals?: FormGoal[]; attainment_pct?: string | null; goals_rating?: string | null; goals_frozen_at?: string | null
}
export type ReviewForm = { template_name: string | null; scale: { min_value: string; max_value: string; levels: ScaleLevel[] } | null; sections: FormSection[] }
export type Answer = { question_id?: string | null; section_id?: string | null; competency_id?: string | null; rating?: string | number | null; comment?: string | null }

export type Review = {
  id: string
  performance_cycle_id: string
  cycle_name: string
  cycle_status: CycleStatus
  participant_id: string
  employment_id: string
  person_name: string | null
  reviewer_name: string | null
  relationship: Relationship
  status: ReviewStatus
  nomination_status: 'approved' | 'proposed' | 'rejected'
  due_on: string | null
  overdue: boolean
  overall_score?: string | null
  overall_comment?: string | null
  form?: ReviewForm
  answers?: Answer[]
  /** FBK-4 · Feedback y compromisos de 1:1 del periodo, de solo lectura y según su visibilidad. */
  period_feedback?: PeriodFeedback | null
  reopen_reason: string | null
  allowed_actions: string[]
}

export type PeriodFeedback = {
  period_start: string
  period_end: string
  feedback: Array<{ id: string; kind: 'praise' | 'constructive' | 'note'; content: string; author_name: string | null; created_at: string; competency_name: string | null; goal_title: string | null }>
  commitments: Array<{ id: string; content: string; due_on: string | null; status: 'open' | 'done' | 'dropped' }>
}

export type MyReviews = {
  reviews: Review[]
  participations: Array<{ id: string; cycle_id: string; cycle_name: string; cycle_status: CycleStatus; kind: CycleKind; results_available: boolean; acknowledged: boolean; can_nominate_peers: boolean }>
  nominations: Array<{ id: string; relationship: Relationship; cycle_name: string; person_name: string | null; reviewer_name: string | null; note: string | null }>
}

export type Network = {
  participant_id: string
  cycle_status: CycleStatus
  min_anonymous_responses: number
  warnings: Array<{ code: string; message: string }>
  reviewers: Array<{ id: string; relationship: Relationship; status: ReviewStatus; nomination_status: 'approved' | 'proposed' | 'rejected'; reviewer_name: string | null; nomination_note: string | null }>
}

export type Results = {
  participant_id: string
  cycle_name: string | null
  person_name: string | null
  score: string | null
  rating_label: string | null
  final_score: string | null
  calibrated_score: string | null
  by_relationship: Array<{ relationship: Relationship; responses: number; score: string | null; weight: string }>
  hidden_relationships: Relationship[]
  by_competency: Array<{ competency_id: string; name: string | null; score: string | null; responses: number }>
  comments: Array<{ relationship: Relationship; comments: string[] }>
  feedback_held_at: string | null
  feedback_notes: string | null
  acknowledged_at: string | null
  acknowledgement_comment: string | null
  explanation: string
}

export type CalibrationSession = {
  id: string
  name: string
  org_unit_name: string | null
  status: 'planned' | 'in_progress' | 'closed'
  adjustments_count: number
  allowed_actions: string[]
  participants?: Array<{ participant_id: string; person_name: string; org_unit_name: string | null; manager_name: string | null; final_score: string | null; final_rating_label: string | null; calibrated_score: string | null; calibrated_rating_label: string | null }>
  distribution?: Array<{ label: string; count: number }>
  adjustments?: Array<{ id: string; participant_id: string; previous_score: string | null; new_score: string; justification: string; created_at: string | null }>
}

export type Distribution = {
  group_by: 'org_unit' | 'manager'
  overall: Array<{ label: string; count: number }>
  participants: number
  groups: Array<{ key: string | null; name: string | null; participants: number; average: string | null; distribution: Array<{ label: string; count: number }> }>
}

/** Respuesta guardada de una pregunta o de una competencia del perfil. */
export function answerFor(answers: Answer[], key: { question_id?: string; section_id?: string; competency_id?: string }): Answer | undefined {
  if (key.question_id) return answers.find((a) => a.question_id === key.question_id)
  return answers.find((a) => !a.question_id && a.section_id === key.section_id && a.competency_id === key.competency_id)
}

/** Reemplaza (o agrega) una respuesta en la lista local antes de guardarla. */
export function upsertAnswer(answers: Answer[], next: Answer): Answer[] {
  const same = (a: Answer) => (next.question_id ? a.question_id === next.question_id : !a.question_id && a.section_id === next.section_id && a.competency_id === next.competency_id)
  const current = answers.find(same)
  return current ? answers.map((a) => (same(a) ? { ...a, ...next } : a)) : [...answers, next]
}

/** Lo que se envía al guardar: solo respuestas con contenido. */
export function answersPayload(answers: Answer[]): Answer[] {
  return answers
    .filter((a) => (a.rating !== null && a.rating !== undefined && a.rating !== '') || (a.comment ?? '').trim() !== '')
    .map((a) => ({ question_id: a.question_id ?? null, section_id: a.section_id ?? null, competency_id: a.competency_id ?? null, rating: a.rating === '' ? null : (a.rating ?? null), comment: a.comment ?? null }))
}
