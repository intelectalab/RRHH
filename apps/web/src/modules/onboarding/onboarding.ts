/**
 * ONB-1 a ONB-4 · Tipos y ayudas de presentación del pre-ingreso y el onboarding. Fechas de tareas, responsables,
 * avance y reglas (RN-ONB-01 a 09) los decide la API; aquí solo se arma el cuerpo de los formularios y se formatea.
 */

export const PROCESS_STATUSES = ['preboarding', 'in_progress', 'paused', 'completed', 'cancelled'] as const
export type ProcessStatus = (typeof PROCESS_STATUSES)[number]
export const PROCESS_TONE: Record<ProcessStatus, string> = { preboarding: 'in', in_progress: 'ok', paused: 'wa', completed: 'ne', cancelled: 'gr' }

export const MILESTONES = ['pre_start', 'day_1', 'week_1', 'day_30', 'day_60', 'day_90'] as const
export const ASSIGNEE_KINDS = ['new_hire', 'manager', 'hr', 'it', 'buddy', 'role', 'user'] as const
export const TASK_KINDS = ['task', 'document_request', 'document_signature', 'course', 'form', 'asset_delivery', 'access_grant', 'meeting', 'survey', 'review'] as const
export const SECTIONS = ['personal', 'emergency_contact', 'bank_account'] as const
export type Section = (typeof SECTIONS)[number]

export type OnboardingTask = {
  id: string
  title: string
  description?: string | null
  task_kind: string
  assignee_kind?: string | null
  assignee_name?: string | null
  due_on?: string | null
  status: 'pending' | 'in_progress' | 'done' | 'skipped' | 'blocked'
  is_required: boolean
  is_compliance: boolean
  overdue: boolean
  mine: boolean
  skip_reason?: string | null
  completion_note?: string | null
}

export type PreboardingSummary = {
  status: 'invited' | 'in_progress' | 'submitted' | 'validated' | 'rejected'
  full_name: string
  completion: number
  expires_at?: string | null
  submitted_at?: string | null
  sections: Array<{ section: Section; filled: boolean; review: string | null }>
  documents: { requested: number; uploaded: number; approved: number; observed: number }
}

export type OnboardingProcess = {
  id: string
  status: ProcessStatus
  status_reason?: string | null
  reference_date: string
  person_name?: string | null
  employment_id?: string | null
  legal_entity_name?: string | null
  template_name?: string | null
  progress: number
  tasks_total: number
  tasks_done: number
  overdue_tasks: number
  required_total: number
  required_done: number
  // ONB-5 · Atraso con su causa e hitos de seguimiento (los calcula la API).
  delayed: boolean
  delay_causes: DelayCause[]
  checkpoints?: Checkpoint[]
  preboarding?: PreboardingSummary | null
  tasks?: OnboardingTask[]
  allowed_actions: string[]
}

export type DelayCause =
  | { kind: 'task'; task_id: string; title: string; due_on: string; days: number; assignee_name: string | null; assignee_kind: string | null }
  | { kind: 'checkpoint'; day_offset: number; due_on: string; days: number }

export type Checkpoint = { id: string; day_offset: number; due_on: string; status: 'pending' | 'held' | 'skipped'; overdue: boolean; held_at: string | null; held_by_name: string | null; notes: string | null }

export type OnboardingDashboard = {
  counts: Record<ProcessStatus, number>
  in_progress: OnboardingProcess[]
  delayed: OnboardingProcess[]
  average_progress: number | null
}

export type MyOnboarding = {
  id: string
  status: ProcessStatus
  reference_date: string
  progress: number
  tasks_total: number
  tasks_done: number
  my_tasks: Array<{ id: string; title: string; description: string | null; due_on: string | null; status: OnboardingTask['status']; is_required: boolean; overdue: boolean }>
  checkpoints: Array<{ day_offset: number; due_on: string; status: Checkpoint['status']; held_at: string | null }>
  completed_at: string | null
}

export type ReviewDocument = { id: string; code: string; title: string; status: 'requested' | 'uploaded' | 'approved' | 'observed'; observation?: string | null }
export type SectionReview = { status: 'approved' | 'observed' | 'corrected'; reason?: string | null; by?: string; at?: string }

export type PreboardingReview = {
  status: PreboardingSummary['status']
  identity?: Record<string, string | null> | null
  personal?: (Record<string, unknown> & { address?: { address?: string; district_code?: string | null } | null }) | null
  emergency_contact?: Record<string, string | null> | null
  bank_account?: Record<string, string | null> | null
  review: Partial<Record<Section, SectionReview>>
  documents: ReviewDocument[]
}

export type TemplateTask = {
  title: string
  milestone: (typeof MILESTONES)[number]
  assignee_kind: (typeof ASSIGNEE_KINDS)[number]
  assignee_role_id?: string | null
  task_kind: (typeof TASK_KINDS)[number]
  is_required: boolean
  weight: number
  is_compliance?: boolean
  compliance_code?: string | null
}

export type OnboardingTemplate = {
  id: string
  name: string
  description?: string | null
  legal_entity_id?: string | null
  site_id?: string | null
  org_unit_id?: string | null
  job_profile_id?: string | null
  probation_review_template_id?: string | null
  probation_review_template_name?: string | null
  is_default: boolean
  version: number
  status: 'draft' | 'active' | 'inactive'
  tasks_count: number
  tasks?: TemplateTask[]
  allowed_actions: string[]
}

/** Cuerpo de las tareas de la plantilla: se envía lo que el editor muestra, en orden. */
export function templateTasksBody(tasks: TemplateTask[]): Array<Record<string, unknown>> {
  return tasks.map((t) => ({
    title: t.title.trim(),
    milestone: t.milestone,
    assignee_kind: t.assignee_kind,
    assignee_role_id: t.assignee_kind === 'it' || t.assignee_kind === 'role' ? t.assignee_role_id ?? null : null,
    task_kind: t.task_kind,
    is_required: t.is_required,
    weight: t.weight,
    compliance_code: t.compliance_code ?? null,
  }))
}

export type InviteForm = {
  first_names: string
  paternal_surname: string
  maternal_surname: string
  document_type: string
  document_number: string
  personal_email: string
  mobile_phone: string
  legal_entity_id: string
  hire_date: string
  contract_type_id: string
  job_profile_id: string
  org_unit_id: string
  site_id: string
  manager_employment_id: string
}

/** Cuerpo del pre-ingreso: datos básicos de la persona y propuesta de alta; los vacíos no viajan. */
export function inviteBody(f: InviteForm): Record<string, unknown> {
  const opt = (v: string) => (v.trim() === '' ? undefined : v.trim())
  return {
    person: {
      first_names: f.first_names.trim(), paternal_surname: f.paternal_surname.trim(), maternal_surname: opt(f.maternal_surname),
      document_type: f.document_type, document_number: f.document_number.trim(), personal_email: f.personal_email.trim(), mobile_phone: opt(f.mobile_phone),
    },
    hire: {
      legal_entity_id: f.legal_entity_id, hire_date: f.hire_date, contract_type_id: f.contract_type_id, job_profile_id: opt(f.job_profile_id),
      org_unit_id: opt(f.org_unit_id), site_id: opt(f.site_id), manager_employment_id: opt(f.manager_employment_id),
    },
  }
}

/** Lee un archivo del navegador como base64 (sin el prefijo data:). */
export function fileToBase64(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(String(reader.result).split(',')[1] ?? '')
    reader.onerror = () => reject(reader.error)
    reader.readAsDataURL(file)
  })
}

/** ONB-6 · Evaluación del periodo de prueba. */
export type ProbationStatus = 'pending' | 'submitted' | 'decided' | 'cancelled'
export const PROBATION_STATUSES: ProbationStatus[] = ['pending', 'submitted', 'decided', 'cancelled']
export const PROBATION_TONE: Record<ProbationStatus, string> = { pending: 'wa', submitted: 'in', decided: 'ok', cancelled: 'gr' }
export type ProbationQuestion = { id: string; text: string; kind: 'rating' | 'text' | 'choice'; is_required: boolean; help_text: string | null }
export type ProbationForm = {
  template_id: string | null
  template_name: string | null
  scale: { min_value: string; max_value: string; levels: Array<{ value: string; label: string; description: string | null }> } | null
  sections: Array<{ id: string; title: string; kind: string; questions: ProbationQuestion[] }>
}
export type ProbationReview = {
  id: string
  employment_id: string
  onboarding_process_id: string | null
  person_name: string | null
  hire_date: string | null
  manager_name: string | null
  probation_ends_on: string
  days_left: number | null
  status: ProbationStatus
  score: string | null
  recommendation: 'confirm' | 'terminate' | null
  recommendation_comment: string | null
  submitted_by_name: string | null
  submitted_at: string | null
  decision: 'confirm' | 'terminate' | null
  decision_reason: string | null
  decided_by_name: string | null
  decided_at: string | null
  cancellation_reason: string | null
  is_manager: boolean
  allowed_actions: Array<'submit' | 'decide' | 'cancel'>
  form?: ProbationForm
  answers?: Array<{ question_id: string; value: string | number }>
}
