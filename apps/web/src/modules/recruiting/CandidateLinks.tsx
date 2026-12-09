'use client'

import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate, formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'

type InterviewView = { company: string | null; job_title: string | null; kind: string; mode: string; starts_at: string; ends_at: string; location: string | null; meeting_url: string | null; response: string; interviewers: string[] }
type OfferView = { company: string | null; job_title: string | null; status: string; document: string | null; expires_at: string | null; can_respond: boolean }

/**
 * ENT-1 · Enlace del candidato a su entrevista (sin cuenta): ve fecha, modalidad y lugar, confirma o pide otro
 * horario. El enlace deja de valer si la entrevista se reprograma o ya pasó.
 */
export function InterviewInvitation({ token }: { token: string }) {
  const { t, locale } = useT()
  const [data, setData] = useState<InterviewView | null>(null)
  const [invalid, setInvalid] = useState(false)
  const [note, setNote] = useState('')
  const [error, setError] = useState<string | null>(null)
  const base = `/public/interview-invitations/${encodeURIComponent(token)}`

  useEffect(() => { void api.get<{ data: InterviewView }>(base).then((r) => setData(r.data)).catch(() => setInvalid(true)) }, [base])

  const send = async (path: string, body: Record<string, unknown>) => {
    setError(null)
    try {
      setData((await api.post<{ data: InterviewView }>(`${base}/${path}`, body)).data)
    } catch (err) {
      const f = formErrors(err, t)
      setError(f.general ?? Object.values(f.fields)[0] ?? t('ent.error'))
    }
  }

  if (invalid) return <main className="main"><Notice tone="error">{t('ent.link_invalid')}</Notice></main>
  if (!data) return <main className="main"><p className="sub2">{t('common.loading')}</p></main>

  return (
    <main className="main" id="contenido" style={{ maxWidth: 640, margin: '0 auto', display: 'grid', gap: 12 }}>
      <h1>{t('ent.public_interview_title', { company: data.company ?? '' })}</h1>
      <section className="card" style={{ padding: 16, display: 'grid', gap: 6 }}>
        <div><b>{data.job_title}</b></div>
        <div>{formatDateTime(locale, data.starts_at)} – {formatDateTime(locale, data.ends_at)}</div>
        <div>{t(`ent.mode_${data.mode}`)}{data.meeting_url ? <> · <a href={data.meeting_url} target="_blank" rel="noreferrer">{data.meeting_url}</a></> : data.location ? ` · ${data.location}` : ''}</div>
        {data.interviewers.length > 0 && <div className="sub2">{t('ent.public_interviewers', { names: data.interviewers.join(', ') })}</div>}
      </section>
      {error && <Notice tone="error">{error}</Notice>}
      {data.response === 'confirmed' && <Notice tone="ok">{t('ent.public_confirmed')}</Notice>}
      {data.response === 'reschedule_requested' && <Notice tone="info">{t('ent.public_reschedule_sent')}</Notice>}
      {data.response === 'pending' && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <button type="button" className="btn btn-primary" onClick={() => void send('confirm', {})}>{t('ent.public_confirm')}</button>
          <label className="form-label" htmlFor="ent-note">{t('ent.public_reschedule_note')}</label>
          <textarea id="ent-note" className="form-control" rows={3} value={note} onChange={(e) => setNote(e.target.value)} />
          <button type="button" className="btn btn-sec" disabled={!note.trim()} onClick={() => void send('reschedule-request', { note })}>{t('ent.public_reschedule')}</button>
        </section>
      )}
    </main>
  )
}

/**
 * ENT-5 · Enlace seguro de la oferta (sin cuenta): el candidato lee la carta final y acepta firmando con su nombre o
 * rechaza con un motivo, dentro del plazo. Queda la evidencia de su respuesta.
 */
export function OfferResponse({ token }: { token: string }) {
  const { t, locale } = useT()
  const [data, setData] = useState<OfferView | null>(null)
  const [invalid, setInvalid] = useState(false)
  const [signedName, setSignedName] = useState('')
  const [terms, setTerms] = useState(false)
  const [reason, setReason] = useState('')
  const [done, setDone] = useState<'accepted' | 'declined' | null>(null)
  const [error, setError] = useState<string | null>(null)
  const base = `/public/offer-responses/${encodeURIComponent(token)}`

  useEffect(() => { void api.get<{ data: OfferView }>(base).then((r) => setData(r.data)).catch(() => setInvalid(true)) }, [base])

  const respond = async (path: 'accept' | 'decline', body: Record<string, unknown>) => {
    setError(null)
    try {
      setData((await api.post<{ data: OfferView }>(`${base}/${path}`, body)).data)
      setDone(path === 'accept' ? 'accepted' : 'declined')
    } catch (err) {
      const f = formErrors(err, t)
      setError(f.general ?? Object.values(f.fields)[0] ?? t('ent.error'))
    }
  }

  if (done) return <main className="main" style={{ maxWidth: 640, margin: '0 auto' }}><Notice tone="ok">{t(`ent.public_offer_${done}`)}</Notice></main>
  if (invalid) return <main className="main"><Notice tone="error">{t('ent.link_invalid')}</Notice></main>
  if (!data) return <main className="main"><p className="sub2">{t('common.loading')}</p></main>

  return (
    <main className="main" id="contenido" style={{ maxWidth: 720, margin: '0 auto', display: 'grid', gap: 12 }}>
      <h1>{t('ent.public_offer_title', { company: data.company ?? '' })}</h1>
      {data.expires_at && <p className="sub2">{t('ent.public_offer_expires', { date: formatDate(locale, data.expires_at) })}</p>}
      <section className="card" style={{ padding: 16, whiteSpace: 'pre-wrap' }}>{data.document}</section>
      {error && <Notice tone="error">{error}</Notice>}
      {!data.can_respond ? <Notice tone="info">{t('ent.public_offer_closed')}</Notice> : (
        <>
          <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
            <h2>{t('ent.public_accept_title')}</h2>
            <label className="form-label" htmlFor="ent-sign">{t('ent.public_signed_name')}</label>
            <input id="ent-sign" className="form-control" autoComplete="name" value={signedName} onChange={(e) => setSignedName(e.target.value)} />
            <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}><input type="checkbox" checked={terms} onChange={(e) => setTerms(e.target.checked)} />{t('ent.public_terms')}</label>
            <button type="button" className="btn btn-primary" disabled={!signedName.trim() || !terms} onClick={() => void respond('accept', { signed_name: signedName, accept_terms: terms })}>{t('ent.public_accept')}</button>
          </section>
          <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
            <h2>{t('ent.public_decline_title')}</h2>
            <label className="form-label" htmlFor="ent-reason">{t('ent.public_decline_reason')}</label>
            <textarea id="ent-reason" className="form-control" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
            <button type="button" className="btn btn-sec" disabled={!reason.trim()} onClick={() => void respond('decline', { reason })}>{t('ent.public_decline')}</button>
          </section>
        </>
      )}
    </main>
  )
}
