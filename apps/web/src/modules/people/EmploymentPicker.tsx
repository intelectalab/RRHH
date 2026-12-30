'use client'

import { useCallback, useEffect, useRef, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { useT } from '@/lib/useT'
import { Icon } from '@/ui/components/Icon'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'

type EmploymentRow = { id: string; person_name?: string | null; employee_code?: string | null }

const toPerson = (e: EmploymentRow): Person => ({ id: e.id, name: e.person_name ?? e.employee_code ?? '—', detail: e.employee_code ?? undefined })

async function find(q: string, perPage = 10): Promise<Person[]> {
  const params = new URLSearchParams({ 'filter[status]': 'active', sort: 'person_name', per_page: String(perPage) })
  if (q !== '') params.set('q', q)
  return (await api.get<{ data: EmploymentRow[] }>(`/employments?${params.toString()}`)).data.map(toPerson)
}

/**
 * COL · Elegir a un colaborador por nombre o código. Busca en el servidor, así que alcanza a toda la organización y no
 * solo a los primeros cien. Trabaja con el id, como un selector normal; `autoSelect` lo elige solo si es el único que
 * el usuario puede ver (por ejemplo, él mismo).
 */
export function EmploymentPicker({ label, value, onChange, exclude, autoSelect = false, disabled, required, error, hint }: {
  label: string
  value: string
  onChange: (id: string) => void
  exclude?: string
  autoSelect?: boolean
  disabled?: boolean
  required?: boolean
  error?: string
  hint?: string
}) {
  const [person, setPerson] = useState<Person | null>(null)
  const change = useRef(onChange)
  change.current = onChange
  const search = useCallback(async (q: string) => (await find(q)).filter((p) => p.id !== exclude), [exclude])

  useEffect(() => {
    if (value === '' || person?.id === value) return
    let live = true
    // Valor ya guardado: solo falta su nombre. Si no se puede leer, se muestra igual que hay alguien elegido.
    void api.get<{ data: EmploymentRow }>(`/employments/${value}`).then((r) => { if (live) setPerson(toPerson(r.data)) }).catch(() => { if (live) setPerson({ id: value, name: '—' }) })
    return () => { live = false }
  }, [value, person?.id])

  useEffect(() => {
    if (!autoSelect) return
    let live = true
    void find('', 2).then((rows) => {
      const only = rows.length === 1 ? rows[0] : undefined
      if (live && only) { setPerson(only); change.current(only.id) }
    }).catch(loadFailed())
    return () => { live = false }
  }, [autoSelect])

  return (
    <PersonPicker label={label} value={value === '' ? null : person?.id === value ? person : null} search={search}
      onChange={(p) => { setPerson(p); onChange(p?.id ?? '') }} disabled={disabled} required={required} error={error} hint={hint} />
  )
}

/** Varios colaboradores: se agregan de uno en uno con el mismo buscador y se quitan de la lista. */
export function EmploymentMultiPicker({ label, value, onChange, error }: { label: string; value: string[]; onChange: (ids: string[]) => void; error?: string }) {
  const { t } = useT()
  const [known, setKnown] = useState<Record<string, Person>>({})
  const search = useCallback(async (q: string) => (await find(q)).filter((p) => !value.includes(p.id)), [value])

  return (
    <div>
      <PersonPicker label={label} value={null} search={search} error={error}
        onChange={(p) => { if (p && !value.includes(p.id)) { setKnown((k) => ({ ...k, [p.id]: p })); onChange([...value, p.id]) } }} />
      {value.length > 0 && (
        <ul className="sec-lista mt-2" style={{ maxHeight: 200, overflowY: 'auto' }}>
          {value.map((id) => (
            <li key={id} className="d-flex gap-2 align-items-center">
              <span>{known[id]?.name ?? '—'}{known[id]?.detail && <span className="sub2"> · {known[id]?.detail}</span>}</span>
              <button type="button" className="btn btn-ter btn-sm" aria-label={t('ui.person_clear', { name: known[id]?.name ?? '' })} onClick={() => onChange(value.filter((x) => x !== id))}><Icon name="close" size={16} /></button>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
