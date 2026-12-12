'use client'

import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { StatusBadge } from '@/ui/components/Status'
import { GRIEVANCE_TONE } from './types'

type Form = { name: string; intro_text: string | null; allow_anonymous: boolean; categories: string[]; password_min_length: number }
type Tracking = { status: string; received_on: string; outcome: string | null; resolution: string | null; dismissal_reason: string | null; can_reply: boolean
  messages: { author: string; body: string; sent_on: string }[] }

/**
 * DEN-1 · DEN-2 · DEN-3 · Canal público sin sesión: denuncia identificada o anónima y seguimiento con código y clave. La
 * página no guarda nada en el navegador: el código se muestra una sola vez y la persona lo anota.
 */
export function PublicGrievanceScreen({ slug }: { slug: string }) {
  const { t, locale } = useT()
  const base = `/public/grievance-channels/${encodeURIComponent(slug)}`
  const [form, setForm] = useState<Form | null>(null)
  const [missing, setMissing] = useState(false)
  const [mode, setMode] = useState<'report' | 'track'>('report')
  const [error, setError] = useState<string | null>(null)
  const [data, setData] = useState({ category: '', description: '', involved_people: '', incident_period: '', location: '', anonymous: true, reporter_name: '', reporter_contact: '', password: '' })
  const [files, setFiles] = useState<FileList | null>(null)
  const [code, setCode] = useState<string | null>(null)
  const [access, setAccess] = useState({ code: '', password: '' })
  const [tracking, setTracking] = useState<Tracking | null>(null)
  const [reply, setReply] = useState('')

  useEffect(() => {
    void api.get<{ data: Form }>(base).then((r) => { setForm(r.data); setData((d) => ({ ...d, category: r.data.categories[0] ?? '', anonymous: r.data.allow_anonymous })) }).catch(() => setMissing(true))
  }, [base])

  const fail = (e: unknown) => setError(e instanceof Error ? e.message : t('den.error'))
  const submit = async () => {
    setError(null)
    const body = new FormData()
    Object.entries(data).forEach(([k, v]) => body.append(k, typeof v === 'boolean' ? (v ? '1' : '0') : v))
    Array.from(files ?? []).forEach((f) => body.append('files[]', f))
    try { setCode((await api.postForm<{ data: { tracking_code: string } }>(`${base}/complaints`, body)).data.tracking_code) } catch (e) { fail(e) }
  }
  const track = async () => {
    setError(null)
    try { setTracking((await api.post<{ data: Tracking }>(`${base}/track`, access)).data) } catch (e) { fail(e) }
  }
  const send = async () => {
    const body = new FormData()
    body.append('code', access.code); body.append('password', access.password); body.append('body', reply)
    try { await api.postForm(`${base}/messages`, body); setReply(''); await track() } catch (e) { fail(e) }
  }

  if (missing) return <main className="main" id="contenido" style={{ maxWidth: 720, margin: '0 auto', padding: 16 }}><Notice tone="error" title={t('den.public_missing_title')}>{t('den.public_missing_text')}</Notice></main>
  if (!form) return null
  return (
    <main className="main" id="contenido" tabIndex={-1} style={{ maxWidth: 720, margin: '0 auto', padding: 16, display: 'grid', gap: 16 }}>
      <header><h1>{form.name}</h1>{form.intro_text && <p>{form.intro_text}</p>}<p className="sub2">{t('den.public_privacy')}</p></header>
      <div style={{ display: 'flex', gap: 8 }}>
        <button type="button" className={`btn ${mode === 'report' ? 'btn-primary' : ''}`} onClick={() => setMode('report')}>{t('den.public_report')}</button>
        <button type="button" className={`btn ${mode === 'track' ? 'btn-primary' : ''}`} onClick={() => setMode('track')}>{t('den.public_track')}</button>
      </div>
      {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
      {mode === 'report' && (code ? (
        <Notice tone="ok" title={t('den.code_title')}><p><strong style={{ fontSize: 20, letterSpacing: 1 }}>{code}</strong></p><p>{t('den.code_text')}</p></Notice>
      ) : (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 10 }}>
          <div><label className="form-label" htmlFor="den-cat">{t('den.category')}</label>
            <select id="den-cat" className="form-control" value={data.category} onChange={(e) => setData({ ...data, category: e.target.value })}>
              {form.categories.map((c) => <option key={c} value={c}>{t(`den.cat_${c}`)}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="den-desc">{t('den.description')}</label><textarea id="den-desc" className="form-control" rows={6} value={data.description} onChange={(e) => setData({ ...data, description: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="den-inv">{t('den.involved')}</label><input id="den-inv" className="form-control" value={data.involved_people} onChange={(e) => setData({ ...data, involved_people: e.target.value })} /></div>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <div><label className="form-label" htmlFor="den-when">{t('den.when')}</label><input id="den-when" className="form-control" value={data.incident_period} onChange={(e) => setData({ ...data, incident_period: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="den-where">{t('den.where')}</label><input id="den-where" className="form-control" value={data.location} onChange={(e) => setData({ ...data, location: e.target.value })} /></div>
          </div>
          {form.allow_anonymous && <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}><input type="checkbox" checked={data.anonymous} onChange={(e) => setData({ ...data, anonymous: e.target.checked })} />{t('den.anonymous')}</label>}
          {!data.anonymous && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <div><label className="form-label" htmlFor="den-name">{t('den.reporter_name')}</label><input id="den-name" className="form-control" value={data.reporter_name} onChange={(e) => setData({ ...data, reporter_name: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="den-contact">{t('den.reporter_contact')}</label><input id="den-contact" className="form-control" value={data.reporter_contact} onChange={(e) => setData({ ...data, reporter_contact: e.target.value })} /></div>
            </div>
          )}
          <div><label className="form-label" htmlFor="den-files">{t('den.files')}</label><input id="den-files" type="file" multiple accept=".pdf,.jpg,.jpeg,.png,.txt" onChange={(e) => setFiles(e.target.files)} /><div className="sub2">{t('den.files_hint')}</div></div>
          <div><label className="form-label" htmlFor="den-pass">{t('den.password')}</label><input id="den-pass" type="password" autoComplete="new-password" className="form-control" value={data.password} onChange={(e) => setData({ ...data, password: e.target.value })} /><div className="sub2">{t('den.password_hint', { n: form.password_min_length })}</div></div>
          <div><button type="button" className="btn btn-primary" disabled={!data.description || data.password.length < form.password_min_length} onClick={() => void submit()}>{t('den.send')}</button></div>
        </section>
      ))}
      {mode === 'track' && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 10 }}>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <div><label className="form-label" htmlFor="den-code">{t('den.code')}</label><input id="den-code" className="form-control" value={access.code} onChange={(e) => setAccess({ ...access, code: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="den-tpass">{t('den.password')}</label><input id="den-tpass" type="password" autoComplete="current-password" className="form-control" value={access.password} onChange={(e) => setAccess({ ...access, password: e.target.value })} /></div>
            <button type="button" className="btn btn-primary" disabled={!access.code || !access.password} onClick={() => void track()}>{t('den.check')}</button>
          </div>
          {tracking && (
            <div style={{ display: 'grid', gap: 8 }}>
              <div><StatusBadge tone={GRIEVANCE_TONE[tracking.status] ?? 'gr'}>{t(`den.status_${tracking.status}`)}</StatusBadge> <span className="sub2">{t('den.received_on', { date: formatDate(locale, tracking.received_on) })}</span></div>
              {tracking.resolution && <Notice tone="info" title={tracking.outcome ? t(`den.outcome_${tracking.outcome}`) : undefined}>{tracking.resolution}</Notice>}
              {tracking.dismissal_reason && <Notice tone="info">{tracking.dismissal_reason}</Notice>}
              <ul style={{ listStyle: 'none', padding: 0, display: 'grid', gap: 6 }}>
                {tracking.messages.map((m, i) => <li key={i} className="card" style={{ padding: 10 }}><div className="sub2">{t(`den.author_${m.author}`)} · {formatDate(locale, m.sent_on)}</div>{m.body}</li>)}
              </ul>
              {tracking.can_reply && (
                <div style={{ display: 'grid', gap: 6 }}>
                  <label className="form-label" htmlFor="den-reply">{t('den.reply')}</label><textarea id="den-reply" className="form-control" rows={3} value={reply} onChange={(e) => setReply(e.target.value)} />
                  <div><button type="button" className="btn" disabled={!reply} onClick={() => void send()}>{t('den.send_reply')}</button></div>
                </div>
              )}
            </div>
          )}
        </section>
      )}
    </main>
  )
}
