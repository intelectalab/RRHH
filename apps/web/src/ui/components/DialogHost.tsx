'use client'

import { usePathname } from 'next/navigation'
import { useEffect, useId, useRef, useState, useSyncExternalStore, type FormEvent } from 'react'
import { useT } from '@/lib/useT'
import { answerDialog, cancelDialogs, checkField, currentDialog, subscribeDialogs, type AskField, type Pending } from '../dialogs'
import { Modal } from './Modal'

/** P-13 · Dibuja la pregunta en curso. Va una sola vez, en la raíz de la aplicación. */
export function DialogHost() {
  const pending = useSyncExternalStore(subscribeDialogs, currentDialog, () => null)
  const pathname = usePathname()
  const last = useRef(pathname)
  useEffect(() => {
    if (last.current !== pathname) cancelDialogs()
    last.current = pathname
  }, [pathname])
  // Por encima de un panel o diálogo ya abierto, que también queda velado.
  return pending ? <div className="dialogos"><Question key={pending.id} request={pending} /></div> : null
}

function Question({ request }: { request: Pending }) {
  const { t } = useT()
  const formId = useId()
  const [values, setValues] = useState<Record<string, string>>(() => Object.fromEntries(request.fields.map((f) => [f.name, f.value ?? (f.type === 'select' ? (f.options?.[0]?.value ?? '') : '')])))
  const [errors, setErrors] = useState<Record<string, string>>({})
  const shown = request.fields.filter((f) => !f.when || values[f.when.field] === f.when.is)

  function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    e.stopPropagation()
    const out: Record<string, string> = Object.fromEntries(request.fields.map((f) => [f.name, '']))
    const found: Record<string, string> = {}
    for (const f of shown) {
      const { value, problem } = checkField(f, values[f.name] ?? '')
      out[f.name] = value
      if (problem) found[f.name] = t(`ask.error_${problem}`, { min: f.min ?? '', max: f.max ?? '' })
    }
    setErrors(found)
    const first = shown.find((f) => found[f.name])
    if (first) document.getElementById(`${formId}-${first.name}`)?.focus()
    else answerDialog(request.id, out)
  }

  const input = (f: AskField) => {
    const id = `${formId}-${f.name}`
    const error = errors[f.name]
    const common = {
      id, value: values[f.name] ?? '', required: !f.optional, 'aria-invalid': error ? true : undefined, 'aria-describedby': error ? `${id}-e` : undefined,
      onChange: (e: { target: { value: string } }) => { setValues((v) => ({ ...v, [f.name]: e.target.value })); setErrors(({ [f.name]: _, ...rest }) => rest) },
    }
    const cls = `form-control${error ? ' is-invalid' : ''}`
    if (f.type === 'textarea') return <textarea {...common} className={cls} rows={3} />
    if (f.type === 'select') return <select {...common} className="form-select">{(f.options ?? []).map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}</select>
    const type = f.type === 'date' ? 'date' : f.type === 'period' ? 'month' : 'text'
    return <input {...common} className={cls} type={type} autoComplete="off" inputMode={f.type === 'money' ? 'decimal' : f.type === 'number' ? (f.integer ? 'numeric' : 'decimal') : undefined} placeholder={f.type === 'period' ? t('ask.period_format') : undefined} />
  }

  // Con un solo dato, el título ya lo nombra: la etiqueta queda para el lector de pantalla.
  const only = request.fields.length === 1 && request.fields[0]?.label === request.title
  return (
    <Modal title={request.title || t('ask.confirm_title')} size="s" tone={request.danger ? 'danger' : 'normal'} onClose={() => answerDialog(request.id, null)}
      footer={<>
        <button type="button" className="btn btn-sec" onClick={() => answerDialog(request.id, null)}>{request.cancel ?? t('common.cancel')}</button>
        <button type="submit" form={formId} className={`btn ${request.danger ? 'btn-danger' : 'btn-primary'}`} data-autofocus={request.fields.length === 0 && !request.danger ? true : undefined}>{request.confirm ?? t(request.fields.length > 0 ? 'ask.continue' : 'common.confirm')}</button>
      </>}>
      <form id={formId} onSubmit={submit} noValidate style={{ display: 'grid', gap: 12 }}>
        {request.text && <p className="mb-0" style={{ whiteSpace: 'pre-line' }}>{request.text}</p>}
        {shown.map((f) => (
          <div key={f.name}>
            <label className={only ? 'visually-hidden' : 'form-label'} htmlFor={`${formId}-${f.name}`}>{f.label}</label>
            {input(f)}
            {errors[f.name] && <div id={`${formId}-${f.name}-e`} className="invalid-feedback" role="alert" style={{ display: 'block' }}>{errors[f.name]}</div>}
          </div>
        ))}
      </form>
    </Modal>
  )
}
