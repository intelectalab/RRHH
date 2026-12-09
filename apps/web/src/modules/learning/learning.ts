import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'

/** Opciones de organización para asignar cursos y repartir el plan (la API decide qué puede ver quien pregunta). */
export type Option = { id: string; name: string }
export type OrgOptions = { org_unit: Option[]; job_profile: Option[]; site: Option[]; legal_entity: Option[] }

const EMPTY: OrgOptions = { org_unit: [], job_profile: [], site: [], legal_entity: [] }

async function options(path: string): Promise<Option[]> {
  try {
    const r = await api.get<{ data: Array<{ id: string; name?: string | null; legal_name?: string | null; title?: string | null }> }>(`${path}?per_page=200`)
    return r.data.map((x) => ({ id: x.id, name: x.name ?? x.legal_name ?? x.title ?? x.id }))
  } catch {
    // Sin permiso para ese catálogo: el selector queda vacío y la API valida igual.
    return []
  }
}

export function useOrgOptions(): OrgOptions {
  const [opts, setOpts] = useState<OrgOptions>(EMPTY)
  const load = useCallback(async () => {
    const [org_unit, job_profile, site, legal_entity] = await Promise.all([options('/org-units'), options('/job-profiles'), options('/sites'), options('/legal-entities')])
    setOpts({ org_unit, job_profile, site, legal_entity })
  }, [])
  useEffect(() => { void load() }, [load])
  return opts
}

/** Búsqueda de colaboradores activos para el selector; el alcance lo aplica la API. */
export async function searchEmployments(q: string): Promise<Array<{ id: string; name: string; detail?: string }>> {
  const params = new URLSearchParams({ 'filter[status]': 'active', sort: 'person_name', per_page: '10' })
  if (q !== '') params.set('q', q)
  const r = await api.get<{ data: Array<{ id: string; person_name?: string | null; employee_code: string }> }>(`/employments?${params.toString()}`)
  return r.data.map((e) => ({ id: e.id, name: e.person_name ?? e.employee_code, detail: e.employee_code }))
}

/** Campo de la API para el destino elegido (unidad, puesto, sede o empresa). */
export function targetField(kind: string): string | null {
  return ({ org_unit: 'org_unit_id', job_profile: 'job_profile_id', site: 'site_id', legal_entity: 'legal_entity_id' } as Record<string, string>)[kind] ?? null
}

/** Monto del formulario como {amount, currency}; vacío si no se indicó. */
export function money(amount: string, currency: string): { amount: string; currency: string } | undefined {
  const a = amount.trim()
  return a === '' ? undefined : { amount: a, currency }
}

export function numOrNull(v: string): number | null {
  return v.trim() === '' ? null : Number(v)
}
