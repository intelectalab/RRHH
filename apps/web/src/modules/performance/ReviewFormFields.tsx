'use client'

import { useT } from '@/lib/useT'
import { answerFor, type Answer, type ReviewForm } from './performance'

/**
 * DES-4 · Formulario de una evaluación: por sección, las competencias del perfil del puesto del evaluado y las
 * preguntas que aplican a la relación del evaluador, con los niveles de la escala como opciones.
 */
export function ReviewFormFields({ form, answers, onChange, disabled }: { form: ReviewForm; answers: Answer[]; onChange: (a: Answer) => void; disabled: boolean }) {
  const { t } = useT()
  const levels = form.scale?.levels ?? []

  const ratingSelect = (id: string, value: Answer['rating'], set: (v: string) => void, label: string) => (
    <select id={id} className="form-control" style={{ maxWidth: 260 }} disabled={disabled} aria-label={label} value={value === null || value === undefined ? '' : String(Number(value))}
      onChange={(e) => set(e.target.value)}>
      <option value="">{t('des.rating_choose')}</option>
      {levels.map((l) => <option key={l.value} value={String(Number(l.value))}>{`${Number(l.value)} · ${l.label}`}</option>)}
    </select>
  )

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {form.sections.map((s) => (
        <fieldset key={s.id} className="card" style={{ padding: 16 }}>
          <legend className="h6">{s.title}{s.weight !== null && <span className="sub2"> · {t('des.weight_pct', { weight: Number(s.weight) })}</span>}</legend>
          {s.competencies.map((c) => {
            const a = answerFor(answers, { section_id: s.id, competency_id: c.competency_id })
            const id = `c-${s.id}-${c.competency_id}`
            return (
              <div key={c.competency_id} style={{ marginBottom: 12 }}>
                <label className="form-label" htmlFor={id}>{c.name} <span className="sub2">{t('des.required_level', { level: c.required_level })}</span></label>
                {c.description && <div className="sub2">{c.description}</div>}
                {ratingSelect(id, a?.rating, (v) => onChange({ section_id: s.id, competency_id: c.competency_id, rating: v === '' ? null : v }), c.name)}
              </div>
            )
          })}
          {s.questions.map((q) => {
            const a = answerFor(answers, { question_id: q.id })
            const id = `q-${q.id}`
            return (
              <div key={q.id} style={{ marginBottom: 12 }}>
                <label className="form-label" htmlFor={id}>{q.text}{q.is_required && <span aria-hidden="true"> *</span>}</label>
                {q.help_text && <div className="sub2">{q.help_text}</div>}
                {q.kind === 'text'
                  ? <textarea id={id} className="form-control" rows={3} disabled={disabled} value={a?.comment ?? ''} onChange={(e) => onChange({ question_id: q.id, comment: e.target.value })} />
                  : ratingSelect(id, a?.rating, (v) => onChange({ question_id: q.id, rating: v === '' ? null : v, comment: a?.comment ?? null }), q.text)}
              </div>
            )
          })}
        </fieldset>
      ))}
    </div>
  )
}
