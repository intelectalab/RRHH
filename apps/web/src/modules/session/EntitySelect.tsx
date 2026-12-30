'use client'

import { useCallback, useEffect, useRef, useState } from 'react'
import { api, type Schema } from '@/lib/api'
import { useT } from '@/lib/useT'
import { useOptionalCompany } from './CompanyProvider'
import { defaultEntity, type EntityFallback } from './entityDefault'

type Entity = Pick<Schema<'LegalEntity'>, 'id' | 'name'>

export type EntityChoice = {
  entities: Entity[]
  /** null mientras carga; así «sin empresas» no se confunde con «aún no llegan». */
  ready: boolean
  failed: boolean
  reload: () => void
  value: string
  setValue: (id: string) => void
  nameOf: (id: string) => string
}

/**
 * P-02 · P-16 · Empresa de una pantalla o de un formulario: parte de la empresa elegida en la barra superior y la
 * sigue cuando cambia; el usuario puede elegir otra sin cambiar la de arriba. `value` y `setValue` son del formulario.
 */
export function useEntityField(value: string, setValue: (id: string) => void, fallback: EntityFallback = 'single'): EntityChoice {
  const company = useOptionalCompany()
  const [entities, setEntities] = useState<Entity[] | null>(null)
  const [failed, setFailed] = useState(false)
  const setter = useRef(setValue)
  setter.current = setValue
  const current = useRef(value)
  current.current = value

  const reload = useCallback(() => {
    setFailed(false)
    api.get<{ data: Entity[] }>('/legal-entities?per_page=100').then((r) => setEntities(r.data)).catch(() => { setEntities([]); setFailed(true) })
  }, [])
  useEffect(reload, [reload])

  // Se espera a la empresa de la barra: elegir antes la primera cargaría dos veces la pantalla.
  const companyReady = company === null || company.ready
  const selectedId = company?.selectedId ?? null
  useEffect(() => {
    if (entities === null || !companyReady) return
    const next = defaultEntity(entities, selectedId, current.current, fallback)
    if (next !== current.current) setter.current(next)
  }, [entities, companyReady, selectedId, fallback])

  const list = entities ?? []
  return { entities: list, ready: entities !== null, failed, reload, value, setValue, nameOf: (id) => list.find((e) => e.id === id)?.name ?? '' }
}

/** Igual que useEntityField, con el estado incluido (pantallas que trabajan sobre una empresa). */
export function useEntityChoice(fallback: EntityFallback = 'first'): EntityChoice {
  const [value, setValue] = useState('')
  return useEntityField(value, setValue, fallback)
}

/** Selector único de empresa: mismo dato, misma forma y aviso con reintento si la lista no carga. */
export function EntitySelect({ id, label, choice, placeholder, required, onPick }: { id: string; label: string; choice: EntityChoice; placeholder?: string; required?: boolean; onPick?: () => void }) {
  const { t } = useT()
  return (
    <div>
      <label className="form-label" htmlFor={id}>{label}</label>
      <select id={id} className="form-select" required={required} value={choice.value} aria-describedby={choice.failed ? `${id}-err` : undefined}
        onChange={(e) => { choice.setValue(e.target.value); onPick?.() }}>
        {placeholder !== undefined && <option value="">{placeholder}</option>}
        {choice.entities.map((e) => <option key={e.id} value={e.id}>{e.name}</option>)}
      </select>
      {choice.failed && (
        <div id={`${id}-err`} role="alert" className="small text-danger">
          {t('company.load_error')} <button type="button" className="btn btn-link btn-sm" onClick={choice.reload}>{t('common.retry')}</button>
        </div>
      )}
    </div>
  )
}
