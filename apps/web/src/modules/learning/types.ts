/**
 * LMS-1 a LMS-8 · Tipos de aprendizaje. El navegador no califica evaluaciones, no calcula avance, vencimientos ni
 * desvíos del plan: todo llega calculado de la API (regla 11). Aquí solo se formatea y se arma lo que se envía.
 */
import type { StatusTone } from '@/ui/components/Status'

export type Money = { amount: string; currency: string }
export type CourseStatus = 'draft' | 'published' | 'archived'
export type EnrollmentStatus = 'not_started' | 'in_progress' | 'completed' | 'overdue' | 'failed' | 'cancelled' | 'expired'
export type CertificateStatus = 'valid' | 'expiring' | 'expired' | 'revoked'
export type PlanStatus = 'draft' | 'approved' | 'in_progress' | 'closed'
export type LessonKind = 'video' | 'pdf' | 'text' | 'scorm' | 'link'
export type QuestionKind = 'single' | 'multiple' | 'true_false' | 'open'

export const MODALITIES = ['self_paced', 'live_online', 'onsite', 'blended', 'external'] as const
export const COMPLIANCE_TAGS = ['none', 'safety', 'harassment', 'privacy', 'induction', 'other'] as const
export const LESSON_KINDS: LessonKind[] = ['video', 'pdf', 'text', 'link', 'scorm']
export const FILE_KINDS: LessonKind[] = ['video', 'pdf', 'scorm']
export const QUESTION_KINDS: QuestionKind[] = ['single', 'multiple', 'true_false', 'open']
export const TARGET_KINDS = ['org_unit', 'job_profile', 'site', 'legal_entity', 'all'] as const
export const RULE_TARGET_KINDS = ['org_unit', 'job_profile', 'site', 'legal_entity', 'all', 'new_hires'] as const

export const COURSE_TONE: Record<CourseStatus, StatusTone> = { draft: 'gr', published: 'ok', archived: 'gr' }
export const ENROLLMENT_TONE: Record<EnrollmentStatus, StatusTone> = {
  not_started: 'gr', in_progress: 'in', completed: 'ok', overdue: 'er', failed: 'wa', cancelled: 'gr', expired: 'wa',
}
export const CERTIFICATE_TONE: Record<CertificateStatus, StatusTone> = { valid: 'ok', expiring: 'wa', expired: 'er', revoked: 'gr' }
export const PLAN_TONE: Record<PlanStatus, StatusTone> = { draft: 'gr', approved: 'in', in_progress: 'in', closed: 'ok' }

export type Category = { id: string; code: string; name: string; parent_id: string | null; courses_count: number }
export type Provider = { id: string; name: string; tax_id: string | null; contact: string | null }

export type Lesson = {
  id: string
  course_id: string
  title: string
  kind: LessonKind
  content: string | null
  stored_file_id: string | null
  external_url: string | null
  duration_minutes: number | null
  sort_order: number
  is_required: boolean
}

export type Question = {
  id?: string
  text: string
  kind: QuestionKind
  options: string[] | null
  correct_answer: unknown
  points: string
  explanation: string | null
}

export type Assessment = {
  id: string
  title: string
  passing_score: string | null
  max_attempts: number | null
  time_limit_minutes: number | null
  shuffle: boolean
  show_feedback: boolean
  question_count: number
  questions: Question[] | null
}

export type Course = {
  id: string
  code: string
  title: string
  course_category_id: string | null
  category_name: string | null
  description: string | null
  modality: string
  duration_minutes: number | null
  is_mandatory: boolean
  validity_months: number | null
  training_provider_id: string | null
  provider_name: string | null
  passing_score: string | null
  compliance_tag: string
  competency_id: string | null
  competency_level: number | null
  content_version: number
  status: CourseStatus
  published_at: string | null
  enrolled_count: number
  allowed_actions: string[]
  lessons?: Lesson[]
  assessment?: Assessment | null
}

export type Enrollment = {
  id: string
  course_id: string
  course_title: string
  course_code: string
  employment_id: string
  person_name: string
  employee_code: string | null
  org_unit_name: string | null
  source: string
  is_mandatory: boolean
  status: EnrollmentStatus
  progress_pct: number
  due_on: string | null
  started_at: string | null
  completed_at: string | null
  completed_late: boolean
  score: string | null
  expires_on: string | null
  course_version: number | null
  cancelled_reason: string | null
  certificate_id: string | null
  allowed_actions: string[]
}

export type PlayerLesson = { id: string; title: string; kind: LessonKind; duration_minutes: number | null; is_required: boolean; status: string; position_seconds: number | null }
export type PlayerAssessment = {
  id: string
  title: string
  passing_score: string | null
  max_attempts: number | null
  time_limit_minutes: number | null
  question_count: number
  attempts_used: number
  passed: boolean
  open_attempt_id: string | null
  attempts: Array<{ attempt_number: number; score: string | null; passed: boolean; submitted_at: string }>
}
export type EnrollmentDetail = Enrollment & {
  course: { title: string; description: string | null; modality: string; duration_minutes: number | null; content_version: number }
  last_course_lesson_id: string | null
  lessons: PlayerLesson[]
  assessment: PlayerAssessment | null
  my_actions: string[]
}

export type LessonContent = { lesson_id: string; kind: LessonKind; title: string; content?: string | null; url?: string | null; expires_at?: string }
export type AttemptQuestion = { id: string; text: string; kind: QuestionKind; options: string[] | null; points: string }
export type Attempt = { id: string; enrollment_id: string; attempt_number: number; started_at: string; time_limit_minutes: number | null; max_attempts: number | null; questions: AttemptQuestion[] }
export type AttemptResult = {
  attempt_id: string
  score: string
  passed: boolean
  late: boolean
  passing_score: string | null
  attempts_left: number | null
  enrollment_status: EnrollmentStatus
  feedback: Array<{ question_id: string; correct: boolean | null; explanation: string | null }> | null
}

export type AvailableCourse = { id: string; code: string; title: string; description: string | null; modality: string; duration_minutes: number | null; is_mandatory: boolean; category_name: string | null }
export type MyLearning = { assigned: Enrollment[]; available: AvailableCourse[]; certificates: number }

export type Certificate = {
  id: string
  employment_id: string
  person_name: string | null
  enrollment_id: string | null
  course_id: string | null
  title: string
  issued_on: string
  expires_on: string | null
  verification_code: string
  is_external: boolean
  issuer_name: string | null
  status: CertificateStatus
  revoked_at: string | null
  revocation_reason: string | null
  has_file: boolean
}

export type CertificateCheck = { verification_code: string; status: CertificateStatus; title: string; holder_name: string | null; issued_on: string; expires_on: string | null; issuer: string | null; is_external: boolean }

export type AssignmentRule = {
  id: string
  course_id: string
  course_title?: string | null
  target_kind: string
  target_name?: string | null
  due_days: number | null
  recurrence_months: number | null
  is_mandatory: boolean
  is_active: boolean
}

export type DashboardGroup = { key: string | null; name: string | null; total: number; not_started: number; in_progress: number; completed: number; overdue: number; failed: number; completion_pct: number }
export type OverdueRow = { enrollment_id: string; course_id: string; course_title: string; employment_id: string; person_name: string; employee_code: string | null; org_unit_name: string | null; manager_name: string | null; due_on: string | null; is_mandatory: boolean }
export type Dashboard = { group_by: string; groups: DashboardGroup[]; overdue: OverdueRow[]; totals: { total: number; completed: number; overdue: number; in_progress: number; not_started: number } }

export type BudgetLine = { key: string | null; name: string | null; planned_cost: string; items: number }
export type PlanItem = {
  id: string
  training_plan_id: string
  title: string
  course_id: string | null
  course_title: string | null
  org_unit_id: string | null
  org_unit_name: string | null
  planned_participants: number | null
  planned_hours: string | null
  planned_cost: Money | null
  training_provider_id: string | null
  planned_month: number | null
  status: string
  result_notes: string | null
}
export type TrainingPlan = {
  id: string
  name: string
  fiscal_year: number
  legal_entity_id: string | null
  legal_entity_name: string | null
  budget_amount: Money | null
  notes: string | null
  status: PlanStatus
  approved_at: string | null
  closed_at: string | null
  totals: { items: number; planned_participants: number; planned_hours: string; planned_cost: Money; available_budget: Money | null; by_org_unit: BudgetLine[]; by_course: BudgetLine[] }
  allowed_actions: string[]
  items?: PlanItem[]
}

export type Figures = { participants: number; hours: string; cost: string }
export type Deviation = { participants: number; participants_pct: string | null; hours: string; hours_pct: string | null; cost: string; cost_pct: string | null }
export type ComparisonRow = { item_id?: string; key?: string | null; title?: string; name?: string | null; course_title?: string | null; org_unit_name?: string | null; status?: string; planned: Figures; executed: Figures; deviation: Deviation }
export type Comparison = { training_plan_id: string; fiscal_year: number; currency: string; budget: string | null; totals: { planned: Figures; executed: Figures; deviation: Deviation }; items: ComparisonRow[]; by_course: ComparisonRow[]; by_org_unit: ComparisonRow[] }
export type Suggestions = {
  training_plan_id: string
  population: number
  mandatory: Array<{ course_id: string; course_title: string; compliance_tag: string; pending_people: number; suggested_hours: string | null }>
  competency_gaps: Array<{ course_id: string; course_title: string; competency_id: string; competency_name: string | null; target_level: number; people_below: number }>
}

export type Session = {
  id: string
  course_id: string
  course_title: string | null
  training_plan_item_id: string | null
  title: string | null
  starts_at: string
  ends_at: string
  location_text: string | null
  meeting_url: string | null
  instructor_name: string | null
  capacity: number | null
  cost: Money | null
  evidence_file_id: string | null
  status: 'scheduled' | 'held' | 'cancelled'
  attended_count: number
  allowed_actions: string[]
  attendees?: Array<{ employment_id: string; person_name: string | null; attended: boolean; hours: string | null }>
}

/** Respuesta a enviar según el tipo de pregunta (lo que se marca, no la calificación). */
export function answerValue(kind: QuestionKind, raw: string | string[] | undefined): unknown {
  if (kind === 'multiple') return Array.isArray(raw) ? raw : []
  if (kind === 'true_false') return raw === 'true' ? true : raw === 'false' ? false : null
  return typeof raw === 'string' ? raw : null
}

/** Mueve un elemento de la lista (arrastrar y soltar, o con flechas del teclado). */
export function moveItem<T>(list: readonly T[], from: number, to: number): T[] {
  if (from === to || from < 0 || to < 0 || from >= list.length || to >= list.length) return [...list]
  const next = [...list]
  const [x] = next.splice(from, 1)
  next.splice(to, 0, x as T)
  return next
}
