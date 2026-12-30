'use client'

import { useEffect, useId, useState } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { loadFailed } from '@/lib/loadErrors'
import { useT } from '@/lib/useT'
import type { DocumentFolder } from './documents'

/**
 * P-13 · Adjuntar un documento desde otro trámite: se elige el tipo y el archivo, se guarda en el legajo de la persona
 * o de la empresa y el trámite recibe su identificador. Sustituye a escribir el código del documento a mano.
 */
export function DocumentField({ label, owner, value, onChange }: { label: string; owner: { employment_id: string } | { legal_entity_id: string }; value: string; onChange: (id: string) => void }) {
  const { t } = useT()
  const id = useId()
  const [folders, setFolders] = useState<DocumentFolder[]>([])
  const [type, setType] = useState('')
  const [name, setName] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    void api.get<{ data: DocumentFolder[] }>('/document-categories').then((r) => setFolders(r.data)).catch(loadFailed(() => setFolders([])))
  }, [])

  async function upload(file: File | undefined) {
    if (!file) return
    setBusy(true)
    setError(null)
    const form = new FormData()
    form.append('file', file)
    form.append('category_id', type)
    form.append('title', `${label} · ${file.name}`.slice(0, 200))
    for (const [k, v] of Object.entries(owner)) form.append(k, v)
    try {
      const r = await api.postForm<{ data: { id: string } }>('/documents', form)
      setName(file.name)
      onChange(r.data.id)
    } catch (e) {
      const found = formErrors(e, t)
      setError(found.general ?? Object.values(found.fields)[0] ?? t('common.error_generic'))
    } finally {
      setBusy(false)
    }
  }

  if (value !== '') {
    return (
      <div>
        <span className="form-label">{label}</span>
        <div className="d-flex gap-2 align-items-center"><span>{name}</span><button type="button" className="btn btn-ter btn-sm" onClick={() => onChange('')}>{t('docfield.change')}</button></div>
      </div>
    )
  }
  return (
    <fieldset style={{ border: 0, padding: 0, margin: 0, minWidth: 0 }}>
      <legend className="form-label">{label}</legend>
      <div className="d-flex gap-2 flex-wrap align-items-end">
        <div>
          <label className="visually-hidden" htmlFor={`${id}-t`}>{t('docfield.type')}</label>
          <select id={`${id}-t`} className="form-select" value={type} onChange={(e) => setType(e.target.value)}>
            <option value="">{t('docfield.choose_type')}</option>
            {folders.filter((f) => f.types.some((x) => x.status === 'active')).map((f) => (
              <optgroup key={f.id} label={f.name}>{f.types.filter((x) => x.status === 'active').map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</optgroup>
            ))}
          </select>
        </div>
        <label className={`btn btn-sec btn-sm${type === '' || busy ? ' disabled' : ''}`} aria-disabled={type === '' || busy}>
          {t(busy ? 'ui.files_uploading' : 'ui.files_choose')}
          <input type="file" className="visually-hidden" disabled={type === '' || busy} onChange={(e) => { void upload(e.target.files?.[0]); e.target.value = '' }} />
        </label>
      </div>
      {error && <div className="invalid-feedback" role="alert" style={{ display: 'block' }}>{error}</div>}
    </fieldset>
  )
}
