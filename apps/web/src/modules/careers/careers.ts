import { api } from '@/lib/api'
import type { Person } from '@/ui/components/PersonPicker'

/** Búsqueda de colaboradores activos para los selectores (el servidor aplica permiso y alcance). */
export async function searchEmployments(q: string): Promise<Person[]> {
  const p = new URLSearchParams({ per_page: '10', 'filter[status]': 'active' })
  if (q !== '') p.set('q', q)
  const r = await api.get<{ data: Array<{ id: string; person_name?: string | null; employee_code: string }> }>(`/employments?${p.toString()}`)
  return r.data.map((e) => ({ id: e.id, name: e.person_name ?? e.employee_code, detail: e.employee_code }))
}

export type Option = { id: string; name: string }

/** Catálogo simple (id y nombre) de un listado de la API. */
export async function loadOptions(path: string, label: 'name' | 'title' = 'name'): Promise<Option[]> {
  const r = await api.get<{ data: Array<Record<string, unknown>> }>(`${path}${path.includes('?') ? '&' : '?'}per_page=100`)
  return r.data.map((x) => ({ id: String(x.id), name: String(x[label] ?? x.code ?? x.id) }))
}
