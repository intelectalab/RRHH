/** Tipos de la API de entrevistas y ofertas (ENT-1 a ENT-6). */

export type Money = { amount: string; currency: string }

export type InterviewKind = 'hr' | 'technical' | 'panel' | 'cultural' | 'final' | 'other'

export type Interview = {
  id: string
  application_id: string
  candidate_name: string | null
  requisition_title: string | null
  kind: InterviewKind
  mode: 'onsite' | 'video' | 'phone'
  starts_at: string
  ends_at: string
  location: string | null
  meeting_url: string | null
  scorecard_template_id: string | null
  interviewers: Array<{ user_id: string; name: string; role: string; scorecard_submitted: boolean }>
  status: 'scheduled' | 'completed' | 'cancelled' | 'no_show'
  candidate_response: 'pending' | 'confirmed' | 'reschedule_requested'
  candidate_response_note: string | null
  reschedule_count: number
  allowed_actions: string[]
}

export type Criterion = { id: string; name: string; weight: string | null; competency_name: string | null; questions: string[] }

export type ScorecardTemplate = {
  id: string
  name: string
  guide: string | null
  scale_min: number
  scale_max: number
  version: number
  status: 'draft' | 'active' | 'retired'
  criteria: Criterion[]
  allowed_actions: string[]
}

export type Consolidation = {
  complete: boolean
  interviewers: number
  submitted: number
  criteria: Array<{ criterion_id: string; name: string; count: number; average: string | null; std_dev: string | null; min: string | null; max: string | null }>
  overall: { average: string | null; std_dev: string | null } | null
  recommendations: Record<string, number>
}

export type Offer = {
  id: string
  application_id: string
  candidate_name: string | null
  requisition_title: string | null
  version: number
  salary?: Money | null
  over_band: boolean
  start_date: string
  status: 'draft' | 'in_review' | 'pending_approval' | 'approved' | 'sent' | 'accepted' | 'declined' | 'expired' | 'withdrawn'
  managed_by_flow: boolean
  expires_at: string | null
  return_reason: string | null
  decline_reason: string | null
  hired_at: string | null
  allowed_actions: string[]
}

export const KINDS: InterviewKind[] = ['hr', 'technical', 'panel', 'cultural', 'final', 'other']
export const RECOMMENDATIONS = ['strong_no', 'no', 'neutral', 'yes', 'strong_yes'] as const

/** Acciones que exigen motivo antes de llamarlas. */
export const NEEDS_REASON = new Set(['cancel', 'return', 'withdraw'])
