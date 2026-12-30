import { api } from '@/lib/api'
import type { Person } from '@/ui/components/PersonPicker'

/** Búsqueda de colaboradores activos para los selectores (el servidor aplica permiso y alcance). */
export async function searchEmployments(q: string): Promise<Person[]> {
  const p = new URLSearchParams({ per_page: '10', 'filter[status]': 'active' })
  if (q !== '') p.set('q', q)
  const r = await api.get<{ data: Array<{ id: string; person_name?: string | null; employee_code: string }> }>(`/employments?${p.toString()}`)
  return r.data.map((e) => ({ id: e.id, name: e.person_name ?? e.employee_code, detail: e.employee_code }))
}

/** Igual que searchEmployments, con el identificador de la persona (no el de su relación laboral). */
export async function searchPeople(q: string): Promise<Person[]> {
  const p = new URLSearchParams({ per_page: '10' })
  if (q !== '') p.set('q', q)
  const r = await api.get<{ data: Array<{ person_id: string; person_name?: string | null; employee_code: string }> }>(`/employments?${p.toString()}`)
  return [...new Map(r.data.map((e) => [e.person_id, { id: e.person_id, name: e.person_name ?? e.employee_code, detail: e.employee_code }])).values()]
}

/** Postulaciones en proceso con el nombre del candidato y su vacante, para elegirlas al agendar u ofertar. */
export async function openApplications(): Promise<Person[]> {
  const r = await api.get<{ data: Array<{ id: string; candidate_name?: string | null; requisition_title?: string | null; status: string }> }>('/applications')
  return r.data.filter((a) => ['new', 'active', 'offer'].includes(a.status)).map((a) => ({ id: a.id, name: a.candidate_name ?? '—', detail: a.requisition_title ?? undefined }))
}

/** ENT-1 · Usuarios activos que pueden entrevistar (nombre y código; no exige administrar usuarios). */
export async function searchInterviewers(q: string): Promise<Person[]> {
  const r = await api.get<{ data: Array<{ id: string; name: string; employee_code: string | null }> }>(`/interviewers${q === '' ? '' : `?q=${encodeURIComponent(q)}`}`)
  return r.data.map((u) => ({ id: u.id, name: u.name, detail: u.employee_code ?? undefined }))
}

export type Option = { id: string; name: string }

/** Catálogo simple (id y nombre) de un listado de la API. */
export async function loadOptions(path: string, label: 'name' | 'title' = 'name'): Promise<Option[]> {
  const r = await api.get<{ data: Array<Record<string, unknown>> }>(`${path}${path.includes('?') ? '&' : '?'}per_page=100`)
  return r.data.map((x) => ({ id: String(x.id), name: String(x[label] ?? x.code ?? x.id) }))
}
