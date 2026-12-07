/** OFF-1 a OFF-5 · Tipos del proceso de salida (esquema OffboardingProcess). El servidor decide todo; aquí solo se muestra. */

export const OFFBOARDING_STATUSES = ['not_started', 'in_progress', 'pending_settlement', 'completed', 'cancelled'] as const
export type OffboardingStatus = (typeof OFFBOARDING_STATUSES)[number]

export const OFFBOARDING_TONE: Record<OffboardingStatus, string> = {
  not_started: 'ne',
  in_progress: 'wa',
  pending_settlement: 'wa',
  completed: 'ok',
  cancelled: 'ne',
}

export const OFFBOARDING_ACTIONS = ['start', 'complete', 'cancel'] as const

export const TERMINATION_CATEGORIES = ['resignation', 'dismissal', 'contract_end', 'mutual_agreement', 'retirement', 'death', 'probation_failure', 'other'] as const

export const TEMPLATE_TASK_KINDS = ['task', 'letter', 'settlement', 'asset_return', 'access_revoke', 'termination_documents', 'exit_interview', 'survey', 'handover', 'document_request', 'meeting'] as const

export const TEMPLATE_ASSIGNEES = ['hr', 'manager', 'it', 'new_hire', 'buddy'] as const

export type OffboardingTask = {
  id: string
  title: string
  task_kind: string
  assignee_name: string | null
  due_on: string | null
  overdue: boolean
  is_required: boolean
  automatic: boolean
  status: 'pending' | 'in_progress' | 'done' | 'skipped' | 'blocked'
  notes: string | null
  mine: boolean
}

export type OffboardingProcess = {
  id: string
  employment_id: string
  employee_name: string | null
  employee_code: string | null
  termination_category: string
  reason_name?: string | null
  reason_detail?: string | null
  is_rehire_eligible?: boolean | null
  dismissal_justification?: string | null
  last_working_day: string
  termination_date: string
  template_name: string | null
  successor_employment_id: string | null
  successor_name: string | null
  letter_document_id: string | null
  charge_letter_document_id: string | null
  progress: number
  status: OffboardingStatus
  allowed_actions: string[]
  access_revoked_at: string | null
  tasks?: OffboardingTask[]
  settlement?: { id: string; status: string; paid_on: string | null } | null
  termination_documents?: Array<{ id: string; title: string; status: string; delivered_at: string | null }>
  pending_assets?: number
  direct_reports?: number
  pending_approvals?: number
  requirements?: Array<{ code: string; message: string }>
}

export type TemplateTask = { task_kind: string; assignee_kind: string; offset_days: number; is_required: boolean; title: string | null }

export type OffboardingTemplate = {
  id: string
  name: string
  termination_category: string | null
  is_default: boolean
  tasks: TemplateTask[]
  status: 'draft' | 'active' | 'inactive'
  allowed_actions: string[]
}

export type FormerDocument = { id: string; kind: string; title: string; issued_at: string | null }
