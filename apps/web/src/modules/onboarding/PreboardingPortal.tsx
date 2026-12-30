'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { fileToBase64, type ReviewDocument, type Section } from './onboarding'

type Intro = { first_name?: string | null; company_name?: string | null; hire_date?: string | null; status: string }
type Personal = { birth_date?: string; nationality_code?: string; marital_status?: string; mobile_phone?: string; address?: { address?: string; district_code?: string } }
type Dossier = Intro & {
  personal?: Personal | null
  emergency_contact?: { full_name?: string; relationship?: string; phone?: string } | null
  currency?: string | null
  bank_account?: { bank_code?: string; account_type?: string; account_number?: string; interbank_code?: string; currency?: string } | null
  review?: Partial<Record<Section, { status: string | null; reason: string | null }>>
  documents?: ReviewDocument[]
}

const MIMES = ['application/pdf', 'image/png', 'image/jpeg']

/**
 * Pre-ingreso (ONB-1): el futuro colaborador entra con su enlace personal, sin cuenta ni correo corporativo.
 * Verifica su documento, recibe un código en su correo y con esa sesión temporal completa solo su expediente
 * (RN-ONB-06). Lo aprobado ya no se cambia; lo observado muestra el motivo de RRHH.
 */
export function PreboardingPortal({ token }: { token: string }) {
  const { t, locale } = useT()
  const [intro, setIntro] = useState<Intro | null>(null)
  const [invalid, setInvalid] = useState(false)
  const [step, setStep] = useState<'document' | 'code' | 'form'>('document')
  const [docType, setDocType] = useState('dni')
  const [docNumber, setDocNumber] = useState('')
  const [code, setCode] = useState('')
  const [session, setSession] = useState<string | null>(null)
  const [dossier, setDossier] = useState<Dossier | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [info, setInfo] = useState<string | null>(null)
  const base = `/preboarding/${encodeURIComponent(token)}`

  useEffect(() => {
    void api.get<{ data: Intro }>(base).then((r) => setIntro(r.data)).catch(() => setInvalid(true))
  }, [base])

  const headers = useCallback((): Record<string, string> => (session ? { 'X-Preboarding-Session': session } : {}), [session])
  const loadDossier = useCallback(async () => {
    setDossier((await api.get<{ data: Dossier }>(`${base}/form`, { headers: headers() })).data)
  }, [base, headers])
  useEffect(() => { if (session) void loadDossier() }, [session, loadDossier])

  const fail = (err: unknown) => setError(formErrors(err, t).general ?? Object.values(formErrors(err, t).fields)[0] ?? t('common.error_generic'))

  async function sendCode(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setError(null)
    try {
      await api.post(`${base}/verification-code`, { document_type: docType, document_number: docNumber.trim() })
      setStep('code')
    } catch (err) { fail(err) }
  }
  async function verify(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setError(null)
    try {
      const r = await api.post<{ data: { session_token: string } }>(`${base}/session`, { code: code.trim() })
      setSession(r.data.session_token)
      setStep('form')
    } catch (err) { fail(err) }
  }

  if (invalid) return <main className="container py-5" id="contenido"><Notice tone="error" title={t('pre.invalid_title')}>{t('pre.invalid_text')}</Notice></main>
  if (!intro) return null

  return (
    <main className="container py-4" id="contenido" style={{ maxWidth: 760 }}>
      <h1 className="h4">{t('pre.hello', { name: intro.first_name ?? '' })}</h1>
      <p>{t('pre.intro', { company: intro.company_name ?? '', date: intro.hire_date ? formatDate(locale, intro.hire_date) : '' })}</p>
      {error && <Notice tone="error">{error}</Notice>}
      {info && <Notice tone="ok">{info}</Notice>}

      {step === 'document' && (
        <form onSubmit={sendCode} noValidate className="card p-3">
          <p>{t('pre.verify_help')}</p>
          <div className="row g-2">
            <div className="col-sm-4">
              <label className="form-label" htmlFor="pre-doc-type">{t('pre.document_type')}</label>
              <select id="pre-doc-type" className="form-select" value={docType} onChange={(e) => setDocType(e.target.value)}>
                {['dni', 'ce', 'passport', 'ptp'].map((d) => <option key={d} value={d}>{t(`pre.doc_${d}`)}</option>)}
              </select>
            </div>
            <div className="col-sm-8">
              <label className="form-label" htmlFor="pre-doc-number">{t('pre.document_number')}</label>
              <input id="pre-doc-number" className="form-control" inputMode="numeric" autoComplete="off" value={docNumber} onChange={(e) => setDocNumber(e.target.value)} />
            </div>
          </div>
          <button type="submit" className="btn btn-primary mt-3">{t('pre.send_code')}</button>
        </form>
      )}

      {step === 'code' && (
        <form onSubmit={verify} noValidate className="card p-3">
          <label className="form-label" htmlFor="pre-code">{t('pre.code_label')}</label>
          <input id="pre-code" className="form-control" inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={code} onChange={(e) => setCode(e.target.value)} />
          <button type="submit" className="btn btn-primary mt-3">{t('pre.enter')}</button>
        </form>
      )}

      {step === 'form' && dossier && <DossierForm base={base} dossier={dossier} headers={headers} onSaved={async (msg) => { setError(null); setInfo(msg); await loadDossier() }} onError={fail} />}
    </main>
  )
}

function DossierForm({ base, dossier, headers, onSaved, onError }: { base: string; dossier: Dossier; headers: () => Record<string, string>; onSaved: (msg: string) => Promise<void>; onError: (err: unknown) => void }) {
  const { t } = useT()
  const [personal, setPersonal] = useState<Personal>(dossier.personal ?? {})
  const [contact, setContact] = useState(dossier.emergency_contact ?? {})
  const [bank, setBank] = useState(dossier.bank_account ?? {})
  const editable = ['invited', 'in_progress', 'rejected'].includes(dossier.status)
  const locked = (s: Section) => !editable || dossier.review?.[s]?.status === 'approved' || (dossier.status === 'rejected' && dossier.review?.[s]?.status !== 'observed')

  async function save(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const body: Record<string, unknown> = {}
    if (!locked('personal')) body.personal = { ...personal, address: personal.address?.address ? personal.address : null }
    if (!locked('emergency_contact') && contact.full_name) body.emergency_contact = contact
    if (!locked('bank_account') && bank.account_number) body.bank_account = { currency: dossier.currency, account_type: 'savings', ...bank }
    try {
      await api.request(`${base}/form`, 'PUT', body, headers())
      await onSaved(t('pre.saved'))
    } catch (err) { onError(err) }
  }
  async function upload(doc: ReviewDocument, file: File | undefined) {
    if (!file) return
    if (!MIMES.includes(file.type)) { onError(new Error(t('pre.file_type'))); return }
    try {
      await api.post(`${base}/documents/${doc.code}`, { file_base64: await fileToBase64(file), file_name: file.name, mime: file.type }, { headers: headers() })
      await onSaved(t('pre.uploaded'))
    } catch (err) { onError(err) }
  }
  async function submit() {
    try {
      await api.post(`${base}/submit`, {}, { headers: headers() })
      await onSaved(t('pre.submitted'))
    } catch (err) { onError(err) }
  }
  const observed = (s: Section) => dossier.review?.[s]?.status === 'observed' ? <Notice tone="warn">{dossier.review?.[s]?.reason}</Notice> : null
  const field = (id: string, label: string, value: string | undefined, onChange: (v: string) => void, disabled: boolean, type = 'text') => (
    <div className="mb-2">
      <label className="form-label" htmlFor={id}>{label}</label>
      <input id={id} type={type} className="form-control" value={value ?? ''} disabled={disabled} onChange={(e) => onChange(e.target.value)} />
    </div>
  )

  return (
    <>
      <p><span className="st in">{t(`pre.status_${dossier.status}`)}</span></p>
      <form onSubmit={save} noValidate>
        <fieldset className="card p-3 mb-3" disabled={locked('personal')}>
          <legend className="h6">{t('pre.section_personal')}</legend>
          {observed('personal')}
          {field('pre-birth', t('pre.birth_date'), personal.birth_date, (v) => setPersonal((p) => ({ ...p, birth_date: v })), locked('personal'), 'date')}
          {field('pre-phone', t('pre.mobile_phone'), personal.mobile_phone, (v) => setPersonal((p) => ({ ...p, mobile_phone: v })), locked('personal'), 'tel')}
          {field('pre-address', t('pre.address'), personal.address?.address, (v) => setPersonal((p) => ({ ...p, address: { ...p.address, address: v } })), locked('personal'))}
        </fieldset>
        <fieldset className="card p-3 mb-3" disabled={locked('emergency_contact')}>
          <legend className="h6">{t('pre.section_emergency_contact')}</legend>
          {observed('emergency_contact')}
          {field('pre-ec-name', t('pre.contact_name'), contact.full_name, (v) => setContact((c) => ({ ...c, full_name: v })), locked('emergency_contact'))}
          {field('pre-ec-rel', t('pre.contact_relationship'), contact.relationship, (v) => setContact((c) => ({ ...c, relationship: v })), locked('emergency_contact'))}
          {field('pre-ec-phone', t('pre.contact_phone'), contact.phone, (v) => setContact((c) => ({ ...c, phone: v })), locked('emergency_contact'), 'tel')}
        </fieldset>
        <fieldset className="card p-3 mb-3" disabled={locked('bank_account')}>
          <legend className="h6">{t('pre.section_bank_account')}</legend>
          {observed('bank_account')}
          <p className="small text-muted">{t('pre.bank_help')}</p>
          {field('pre-bank', t('pre.bank_code'), bank.bank_code, (v) => setBank((b) => ({ ...b, bank_code: v })), locked('bank_account'))}
          {field('pre-account', t('pre.account_number'), bank.account_number, (v) => setBank((b) => ({ ...b, account_number: v })), locked('bank_account'))}
          {field('pre-cci', t('pre.interbank_code'), bank.interbank_code, (v) => setBank((b) => ({ ...b, interbank_code: v })), locked('bank_account'))}
        </fieldset>
        {editable && <button type="submit" className="btn btn-sec mb-3">{t('pre.save')}</button>}
      </form>

      <section className="card p-3 mb-3" aria-labelledby="pre-docs">
        <h2 id="pre-docs" className="h6">{t('pre.documents')}</h2>
        {(dossier.documents ?? []).map((d) => (
          <div key={d.code} className="border-bottom py-2">
            <b>{d.title}</b> <small className="text-muted">{t(`pre.doc_status_${d.status}`)}</small>
            {d.observation && <div className="small text-danger">{d.observation}</div>}
            {editable && (d.status === 'requested' || d.status === 'observed' || (d.status === 'uploaded' && dossier.status !== 'rejected')) && (
              <input type="file" className="form-control form-control-sm mt-1" accept={MIMES.join(',')} aria-label={t('pre.upload', { title: d.title })} onChange={(e) => void upload(d, e.target.files?.[0])} />
            )}
          </div>
        ))}
      </section>
      {editable && <button type="button" className="btn btn-primary" onClick={() => void submit()}>{t('pre.submit')}</button>}
    </>
  )
}
