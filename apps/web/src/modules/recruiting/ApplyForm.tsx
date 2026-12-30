'use client'

import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { askConfirm } from '@/ui/dialogs'
import { fileToBase64 } from '@/modules/onboarding/onboarding'
import { Notice } from '@/ui/components/Notice'

type Question = { id: string; text: string; type: 'yes_no' | 'choice' | 'number' | 'text'; options: string[]; required: boolean }
type Form = { fields: Record<string, 'required' | 'optional' | 'hidden'>; questions: Question[]; privacy: { version: string; text: string; retention_months: number }; form_token: string }
type Received = { reference: string; tracking_path: string; message: string }

const FIELDS: Array<{ key: string; field: string; type: string }> = [
  { key: 'phone', field: 'phone', type: 'tel' },
  { key: 'document_number', field: 'document', type: 'text' },
  { key: 'location', field: 'location', type: 'text' },
  { key: 'salary_expectation', field: 'salary_expectation', type: 'text' },
]

/**
 * ATS-4 · Formulario de postulación del portal (sin cuenta). Pide el formulario recién abierto (con su token), muestra el
 * aviso de privacidad que se acepta antes de enviar y un campo trampa invisible. Las reglas de las preguntas filtro y
 * todas las validaciones las aplica la API.
 */
export function ApplyForm({ slug }: { slug: string }) {
  const { t } = useT()
  const [form, setForm] = useState<Form | null>(null)
  const [values, setValues] = useState<Record<string, string>>({ first_name: '', last_name: '', email: '' })
  const [answers, setAnswers] = useState<Record<string, string>>({})
  const [cv, setCv] = useState<File | null>(null)
  const [consent, setConsent] = useState(false)
  const [talent, setTalent] = useState(false)
  const [trap, setTrap] = useState('')
  const [sending, setSending] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<Received | null>(null)

  useEffect(() => {
    void api.get<{ data: { application_form: Form } }>(`/public/careers/jobs/${slug}`).then((r) => setForm(r.data.application_form)).catch(() => setForm(null))
  }, [slug])

  if (done) return <Notice tone="ok" title={t('careers.apply_done_title')}>{done.message} <a href={done.tracking_path}>{t('careers.apply_tracking')}</a></Notice>
  if (!form) return null
  const mode = (f: string) => form.fields[f] ?? 'optional'

  const submit = async () => {
    setSending(true)
    try {
      const body: Record<string, unknown> = { ...values, answers, consent, consent_version: form.privacy.version, talent_pool_consent: talent, form_token: form.form_token, website: trap }
      if (cv) body.cv = { file_base64: await fileToBase64(cv), file_name: cv.name, mime: cv.type }
      setDone((await api.post<{ data: Received }>(`/public/careers/jobs/${slug}/applications`, body)).data)
      setError(null)
    } catch (e) {
      setError(e instanceof Error ? e.message : t('careers.apply_error'))
    } finally { setSending(false) }
  }

  return (
    <section className="careers-apply" aria-labelledby="apply-title">
      <h2 id="apply-title">{t('careers.apply_title')}</h2>
      {error && <Notice tone="error">{error}</Notice>}
      {(['first_name', 'last_name', 'email'] as const).map((k) => (
        <div key={k}><label className="form-label" htmlFor={`ap-${k}`}>{t(`careers.field_${k}`)} *</label>
          <input id={`ap-${k}`} className="form-control" type={k === 'email' ? 'email' : 'text'} required value={values[k] ?? ''} onChange={(e) => setValues({ ...values, [k]: e.target.value })} /></div>
      ))}
      {FIELDS.filter((f) => mode(f.field) !== 'hidden').map((f) => (
        <div key={f.key}><label className="form-label" htmlFor={`ap-${f.key}`}>{t(`careers.field_${f.key}`)}{mode(f.field) === 'required' ? ' *' : ''}</label>
          <input id={`ap-${f.key}`} className="form-control" type={f.type} value={values[f.key] ?? ''} onChange={(e) => setValues({ ...values, [f.key]: e.target.value })} /></div>
      ))}
      {mode('accommodation') !== 'hidden' && (
        <div><label className="form-label" htmlFor="ap-acc">{t('careers.field_accommodation')}</label>
          <textarea id="ap-acc" className="form-control" rows={2} value={values.accommodation_needs ?? ''} onChange={(e) => setValues({ ...values, accommodation_needs: e.target.value })} />
          <p className="sub2">{t('careers.accommodation_hint')}</p></div>
      )}
      {mode('cv') !== 'hidden' && (
        <div><label className="form-label" htmlFor="ap-cv">{t('careers.field_cv')}{mode('cv') === 'required' ? ' *' : ''}</label>
          <input id="ap-cv" type="file" accept=".pdf,.doc,.docx,application/pdf" onChange={(e) => setCv(e.target.files?.[0] ?? null)} /></div>
      )}
      {form.questions.map((q) => (
        <div key={q.id}><label className="form-label" htmlFor={`ap-q-${q.id}`}>{q.text}{q.required ? ' *' : ''}</label>
          {q.type === 'yes_no' || q.type === 'choice' ? (
            <select id={`ap-q-${q.id}`} className="form-control" value={answers[q.id] ?? ''} onChange={(e) => setAnswers({ ...answers, [q.id]: e.target.value })}>
              <option value="">{t('careers.choose')}</option>
              {(q.type === 'yes_no' ? ['yes', 'no'] : q.options).map((o) => <option key={o} value={o}>{q.type === 'yes_no' ? t(`careers.${o}`) : o}</option>)}
            </select>
          ) : (
            <input id={`ap-q-${q.id}`} className="form-control" inputMode={q.type === 'number' ? 'decimal' : undefined} value={answers[q.id] ?? ''} onChange={(e) => setAnswers({ ...answers, [q.id]: e.target.value })} />
          )}</div>
      ))}
      {/* Campo trampa: invisible para personas, lo llenan los envíos automáticos. */}
      <div aria-hidden="true" style={{ position: 'absolute', left: '-10000px' }}><label htmlFor="ap-website">{t('careers.trap_label')}</label><input id="ap-website" tabIndex={-1} autoComplete="off" value={trap} onChange={(e) => setTrap(e.target.value)} /></div>
      <p className="sub2 careers-privacy">{form.privacy.text}</p>
      <label style={{ display: 'flex', gap: 6 }}><input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} />{t('careers.consent')}</label>
      <label style={{ display: 'flex', gap: 6 }}><input type="checkbox" checked={talent} onChange={(e) => setTalent(e.target.checked)} />{t('careers.talent_consent', { months: form.privacy.retention_months })}</label>
      <div><button type="button" className="btn btn-primary" disabled={!consent || sending} onClick={() => void submit()}>{t('careers.apply_send')}</button></div>
    </section>
  )
}

/** ATS-4 · Seguimiento de la postulación (estado general, sin notas ni etapas internas) y retiro por el candidato. */
export function ApplicationTracking({ token }: { token: string }) {
  const { t } = useT()
  const [data, setData] = useState<{ requisition_title: string; status: string; message: string | null; can_withdraw: boolean } | null>(null)
  const [invalid, setInvalid] = useState(false)
  useEffect(() => {
    void api.get<{ data: NonNullable<typeof data> }>(`/public/careers/applications/${token}`).then((r) => setData(r.data)).catch(() => setInvalid(true))
  }, [token])
  if (invalid) return <Notice tone="error">{t('careers.tracking_invalid')}</Notice>
  if (!data) return null
  const withdraw = async () => {
    if (!(await askConfirm(t('careers.withdraw_confirm'), { danger: true }))) return
    setData((await api.post<{ data: NonNullable<typeof data> }>(`/public/careers/applications/${token}/withdraw`, {})).data)
  }
  return (
    <section className="careers-job">
      <h1>{data.requisition_title}</h1>
      <p>{t(`careers.status_${data.status}`)}</p>
      {data.message && <p className="careers-text">{data.message}</p>}
      {data.can_withdraw && <button type="button" className="btn btn-ter" onClick={() => void withdraw()}>{t('careers.withdraw')}</button>}
    </section>
  )
}
