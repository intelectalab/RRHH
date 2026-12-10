'use client'

import { useMemo, useState } from 'react'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import type { Form, Question } from './types'

type Value = number | string | string[] | Record<string, number>

/** La lógica de salto solo decide qué se muestra; la API vuelve a validar las respuestas y las obligatorias. */
function visible(q: Question, answers: Record<string, Value>): boolean {
  if (!q.logic) return true
  const ref = answers[q.logic.question_code]
  const values = Array.isArray(ref) ? ref.map(String) : ref === undefined ? [] : [String(ref)]
  return values.some((v) => q.logic?.in.includes(v))
}

function range(min: number, max: number): number[] {
  return Array.from({ length: max - min + 1 }, (_, i) => min + i)
}

/**
 * ENC-3 · ENC-4 · Formulario móvil para responder (portal, enlace o kiosko) con el aviso de anonimato de la encuesta.
 * Se envía una sola vez; si la encuesta es anónima la respuesta no se vincula con la persona.
 */
export function SurveyForm({ form, onSubmit, preview = false }: { form: Form; onSubmit?: (answers: Record<string, Value>) => Promise<void>; preview?: boolean }) {
  const { t, locale } = useT()
  const [answers, setAnswers] = useState<Record<string, Value>>({})
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [general, setGeneral] = useState<string | null>(null)
  const [sent, setSent] = useState(form.has_responded)
  const [busy, setBusy] = useState(false)
  const shown = useMemo(() => form.questions.filter((q) => visible(q, answers)), [form.questions, answers])
  const set = (code: string, v: Value) => setAnswers((a) => ({ ...a, [code]: v }))

  const submit = async () => {
    if (!onSubmit) return
    setBusy(true); setErrors({}); setGeneral(null)
    const payload: Record<string, Value> = {}
    for (const q of shown) if (answers[q.question_code] !== undefined) payload[q.question_code] = answers[q.question_code]
    try {
      await onSubmit(payload)
      setSent(true)
    } catch (e) {
      const f = formErrors(e, t)
      setErrors(Object.fromEntries(Object.entries(f.fields).map(([k, v]) => [k.replace(/^answers\./, ''), v])))
      setGeneral(f.general)
    } finally { setBusy(false) }
  }

  if (sent) return <Notice tone="ok" title={t('enc.thanks_title')}>{t('enc.thanks_text')}</Notice>

  let section: string | null | undefined = null
  return (
    <div style={{ display: 'grid', gap: 16, maxWidth: 640 }}>
      <header>
        <h2>{form.title}</h2>
        {form.description && <p className="sub2">{form.description}</p>}
        {form.closes_at && <p className="sub2">{t('enc.closes', { date: formatDate(locale, form.closes_at) })}</p>}
      </header>
      <Notice tone={form.is_anonymous ? 'info' : 'warn'}>{form.anonymity_notice}</Notice>
      {general && <Notice tone="error">{general}</Notice>}
      {shown.map((q) => {
        const header = q.section && q.section !== section ? <h3 key={`s-${q.question_code}`}>{q.section}</h3> : null
        section = q.section
        const id = `enc-q-${q.question_code}`
        const v = answers[q.question_code]
        const min = q.scale_min ?? 1
        const max = q.scale_max ?? 5
        return (
          <div key={q.question_code} style={{ display: 'grid', gap: 6 }}>
            {header}
            <fieldset className="card" style={{ padding: 12, border: 0, display: 'grid', gap: 8 }} aria-describedby={errors[q.question_code] ? `${id}-err` : undefined}>
              <legend className="form-label">{q.text}{q.is_required ? ' *' : ''}</legend>
              {(q.kind === 'scale' || q.kind === 'enps') && (
                <div role="radiogroup" style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                  {range(min, max).map((n) => (
                    <label key={n} className={`btn btn-sm${v === n ? ' btn-primary' : ''}`} style={{ minWidth: 40, justifyContent: 'center' }}>
                      <input type="radio" name={id} value={n} checked={v === n} onChange={() => set(q.question_code, n)} className="visually-hidden" />{n}
                    </label>
                  ))}
                </div>
              )}
              {q.kind === 'single_choice' && (q.options ?? []).map((o) => (
                <label key={o.value} style={{ display: 'flex', gap: 8 }}><input type="radio" name={id} checked={v === o.value} onChange={() => set(q.question_code, o.value)} />{o.label}</label>
              ))}
              {q.kind === 'multiple_choice' && (q.options ?? []).map((o) => {
                const list = Array.isArray(v) ? v : []
                return (
                  <label key={o.value} style={{ display: 'flex', gap: 8 }}>
                    <input type="checkbox" checked={list.includes(o.value)} onChange={(e) => set(q.question_code, e.target.checked ? [...list, o.value] : list.filter((x) => x !== o.value))} />{o.label}
                  </label>
                )
              })}
              {q.kind === 'matrix' && (q.options ?? []).map((o) => {
                const row = v && typeof v === 'object' && !Array.isArray(v) ? v : {}
                return (
                  <div key={o.value} style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                    <span style={{ minWidth: 140 }}>{o.label}</span>
                    {range(min, max).map((n) => (
                      <label key={n} className={`btn btn-sm${row[o.value] === n ? ' btn-primary' : ''}`}>
                        <input type="radio" name={`${id}-${o.value}`} checked={row[o.value] === n} onChange={() => set(q.question_code, { ...row, [o.value]: n })} className="visually-hidden" />{n}
                      </label>
                    ))}
                  </div>
                )
              })}
              {q.kind === 'text' && <textarea id={id} className="form-control" rows={3} maxLength={4000} value={typeof v === 'string' ? v : ''} onChange={(e) => set(q.question_code, e.target.value)} />}
              {errors[q.question_code] && <p id={`${id}-err`} className="form-error">{errors[q.question_code]}</p>}
            </fieldset>
          </div>
        )
      })}
      {!preview && <div><button type="button" className="btn btn-primary" disabled={busy} onClick={() => void submit()}>{t('enc.submit')}</button></div>}
    </div>
  )
}
