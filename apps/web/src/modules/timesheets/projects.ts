/**
 * TSH-1 · Tipos y ayudas de presentación de proyectos. Quién puede imputar y en qué fechas lo decide la API
 * (RN-TSH-02); aquí solo se arma el cuerpo del formulario y se formatea.
 */

export const PROJECT_STATUSES = ['planned', 'active', 'on_hold', 'closed'] as const
export type ProjectStatus = (typeof PROJECT_STATUSES)[number]
export const PROJECT_ACTIONS = ['activate', 'hold', 'close'] as const
export const PROJECT_TONE: Record<ProjectStatus, string> = { planned: 'ne', active: 'ok', on_hold: 'wa', closed: 'ne' }

export type ProjectTask = { id: string; code: string; name: string; billable: boolean; status: 'active' | 'inactive' }
export type ProjectMember = { id: string; employment_id: string; employee_name: string; employee_code?: string | null; role?: string | null; starts_on?: string | null; ends_on?: string | null }

export type Project = {
  id: string
  code: string
  name: string
  client_name?: string | null
  legal_entity_id?: string | null
  cost_center_id?: string | null
  cost_center_name?: string | null
  manager_employment_id?: string | null
  manager_name?: string | null
  starts_on?: string | null
  ends_on?: string | null
  budget_hours?: string | null
  billable: boolean
  status: ProjectStatus
  member_count: number
  task_count: number
  tasks?: ProjectTask[]
  members?: ProjectMember[]
  allowed_actions: string[]
}

export type ProjectForm = {
  code: string
  name: string
  client_name: string
  cost_center_id: string
  manager_employment_id: string
  starts_on: string
  ends_on: string
  budget_hours: string
  billable: boolean
}

/** Cuerpo del alta o edición: los vacíos viajan como null; las horas presupuestadas, como texto decimal. */
export function projectBody(f: ProjectForm): Record<string, unknown> {
  const opt = (v: string) => (v.trim() === '' ? null : v.trim())
  return {
    code: f.code.trim(),
    name: f.name.trim(),
    client_name: opt(f.client_name),
    cost_center_id: opt(f.cost_center_id),
    manager_employment_id: opt(f.manager_employment_id),
    starts_on: opt(f.starts_on),
    ends_on: opt(f.ends_on),
    budget_hours: opt(f.budget_hours.replace(',', '.')),
    billable: f.billable,
  }
}
