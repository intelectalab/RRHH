'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { StatusBadge } from '@/ui/components/Status'
import { useToast } from '@/ui/components/Toast'

type Purpose = { id: string; name: string; description: string | null; version: string; body: string; granted: boolean; consent_id: string | null; accepted_version: string | null }
type Request = { id: string; kind: string; received_on: string; due_on: string; days_left: number | null; status: string }

/**
 * Mis datos (PRI-1 · PRI-2 · PRI-7): consentimientos que doy o revoco, mis solicitudes de derechos con su plazo y la
 * descarga de mis datos en formato estructurado. El plazo lo calcula la API.
 */
export function MyPrivacyScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const [purposes, setPurposes] = useState<Purpose[]>([])
  const [requests, setRequests] = useState<Request[]>([])
  const [kind, setKind] = useState('access')
  const [description, setDescription] = useState('')
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('pri.error')), [t])

  const load = useCallback(async () => {
    try {
      if (can('privacy.consents.view')) setPurposes((await api.get<{ data: { purposes: Purpose[] } }>('/me/privacy/consents')).data.purposes)
      if (can('privacy.subject_requests.create')) setRequests((await api.get<{ data: Request[] }>('/me/privacy/requests')).data)
    } catch (e) { onError(e) }
  }, [can, onError])
  useEffect(() => { void load() }, [load])
  const run = async (fn: () => Promise<unknown>, msg: string) => { try { await fn(); setError(null); toast(msg); await load() } catch (e) { onError(e) } }
  const download = async () => {
    try {
      const data = (await api.get<{ data: unknown }>('/me/privacy/data')).data
      const url = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }))
      const a = document.createElement('a')
      a.href = url
      a.download = 'mis-datos.json'
      a.click()
      URL.revokeObjectURL(url)
    } catch (e) { onError(e) }
  }

  return (
    <>
      <PageHeader title={t('pri.my_title')} sub={t('pri.my_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        <div style={{ display: 'grid', gap: 16 }}>
          {can('privacy.consents.view') && (
            <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }}>
              <h2>{t('pri.my_consents')}</h2>
              {purposes.length === 0 ? <p className="muted">{t('pri.my_no_consents')}</p> : purposes.map((p) => (
                <article key={p.id} style={{ display: 'grid', gap: 6 }}>
                  <strong>{p.name} <StatusBadge tone={p.granted ? 'ok' : 'gr'}>{p.granted ? t('pri.consent_granted') : t('pri.my_not_given')}</StatusBadge></strong>
                  <p className="muted" style={{ whiteSpace: 'pre-wrap' }}>{p.body}</p>
                  <div className="muted">{t('pri.version_n', { v: p.version })}</div>
                  <div>
                    {!p.granted && can('privacy.consents.create') && <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/me/privacy/consents', { processing_purpose_id: p.id }), t('pri.my_granted'))}>{t('pri.my_accept')}</button>}
                    {p.granted && p.consent_id && can('privacy.consents.revoke') && <button type="button" className="btn btn-secondary" onClick={() => void run(() => api.post(`/me/privacy/consents/${p.consent_id}/revoke`), t('pri.revoked'))}>{t('pri.revoke')}</button>}
                  </div>
                </article>
              ))}
            </section>
          )}
          {can('privacy.subject_requests.create') && (
            <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
              <h2>{t('pri.my_requests')}</h2>
              <p className="muted">{t('pri.my_requests_help')}</p>
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
                <div><label className="form-label" htmlFor="mr-kind">{t('pri.kind')}</label>
                  <select id="mr-kind" className="form-control" value={kind} onChange={(e) => setKind(e.target.value)}>
                    {['access', 'rectification', 'cancellation', 'opposition', 'portability', 'information'].map((k) => <option key={k} value={k}>{t(`pri.kind_${k}`)}</option>)}
                  </select></div>
                <div style={{ flex: 1 }}><label className="form-label" htmlFor="mr-desc">{t('pri.description')}</label>
                  <input id="mr-desc" className="form-control" value={description} onChange={(e) => setDescription(e.target.value)} /></div>
                <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/me/privacy/requests', { kind, description: description || null }), t('pri.my_request_sent'))}>{t('pri.my_send')}</button>
                <button type="button" className="btn btn-secondary" onClick={() => void download()}>{t('pri.my_download')}</button>
              </div>
              {requests.length > 0 && (
                <table className="table table-sm"><thead><tr><th>{t('pri.kind')}</th><th>{t('pri.received_on')}</th><th>{t('pri.due_on')}</th><th>{t('pri.status')}</th></tr></thead>
                  <tbody>{requests.map((r) => (
                    <tr key={r.id}><td>{t(`pri.kind_${r.kind}`)}</td><td>{r.received_on}</td><td>{r.due_on}</td><td>{t(`pri.request_${r.status}`)}</td></tr>
                  ))}</tbody></table>
              )}
            </section>
          )}
        </div>
        {toastNode}
      </main>
    </>
  )
}
