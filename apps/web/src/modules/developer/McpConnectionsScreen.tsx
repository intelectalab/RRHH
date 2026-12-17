'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api, type Schema } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Modal } from '@/ui/components/Modal'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'

type Connection = Schema<'ApiToken'>

/**
 * API-5 · Mi cuenta → Asistentes conectados: el usuario autoriza a un asistente de IA externo a consultar por MCP con
 * sus permisos (solo consultas), copia la clave una sola vez y revoca la conexión cuando quiera.
 */
export function McpConnectionsScreen() {
  const { t, locale } = useT()
  const { toast, node } = useToast()
  const [rows, setRows] = useState<Connection[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [creating, setCreating] = useState(false)
  const [created, setCreated] = useState<{ token: string; url: string } | null>(null)

  const load = useCallback(() => {
    setFailed(false)
    api.get<{ data: Connection[] }>('/mcp/authorizations').then((r) => setRows(r.data)).catch(() => setFailed(true))
  }, [])
  useEffect(load, [load])

  async function revoke(id: string) {
    try {
      await api.post(`/mcp/authorizations/${id}/revoke`, {})
      toast(t('mcp.revoked'))
      load()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('dev.error'), 'error')
    }
  }

  return (
    <>
      <PageHeader title={t('mcp.title')} sub={t('mcp.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Notice tone="info">{t('mcp.read_only')}</Notice>
        <p><button type="button" className="btn btn-primary" onClick={() => setCreating(true)}>{t('mcp.connect')}</button></p>
        {failed && <ErrorState text={t('mcp.load_error')} retryLabel={t('common.retry')} onRetry={load} />}
        {!failed && rows === null && <span className="esq" style={{ width: 320 }} />}
        {rows && rows.length === 0 && <EmptyState title={t('mcp.empty_title')} text={t('mcp.empty_text')} />}
        {rows && rows.length > 0 && (
          <section className="card">
            <ul className="lista">
              {rows.map((r) => (
                <li key={r.id} className="d-flex justify-content-between align-items-center">
                  <span>
                    <b>{r.name}</b>
                    <span className="sub2">
                      {t(`dev.token_status_${r.status}`)} · {t('mcp.last_used', { date: r.last_used_at ? formatDateTime(locale, r.last_used_at) : t('dev.never') })}
                      {r.expires_at && <> · {t('mcp.expires', { date: formatDateTime(locale, r.expires_at) })}</>}
                    </span>
                  </span>
                  {r.status === 'active' && <button type="button" className="btn btn-ter btn-sm" onClick={() => { void revoke(r.id) }}>{t('dev.revoke')}</button>}
                </li>
              ))}
            </ul>
          </section>
        )}
      </main>
      {creating && <ConnectForm onClose={() => setCreating(false)} onSaved={(c) => { setCreating(false); setCreated(c); load() }} toast={toast} />}
      {created && (
        <Modal title={t('mcp.created_title')} onClose={() => setCreated(null)} footer={<button type="button" className="btn btn-primary" onClick={() => setCreated(null)}>{t('dev.secret_done')}</button>}>
          <Notice tone="warn">{t('dev.secret_once')}</Notice>
          <p className="mb-1">{t('mcp.server_url')}</p>
          <code className="d-block p-2 mb-2" style={{ wordBreak: 'break-all' }}>{created.url}</code>
          <p className="mb-1">{t('mcp.key')}</p>
          <code className="d-block p-2 mb-2" style={{ wordBreak: 'break-all' }}>{created.token}</code>
          <button type="button" className="btn btn-sec btn-sm" onClick={() => { void navigator.clipboard?.writeText(created.token) }}>{t('dev.copy')}</button>
        </Modal>
      )}
      {node}
    </>
  )
}

function ConnectForm({ onClose, onSaved, toast }: { onClose: () => void; onSaved: (c: { token: string; url: string }) => void; toast: (text: string, kind?: 'ok' | 'error') => void }) {
  const { t } = useT()
  const [name, setName] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      const res = await api.post<{ data: Connection }>('/mcp/authorizations', { client_name: name })
      onSaved({ token: res.data.token ?? '', url: res.data.mcp_url ?? '' })
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setError(fields.client_name ?? null)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal title={t('mcp.connect')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="mcp-connect" className="btn btn-primary" disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t('mcp.authorize')}</button>
    </>}>
      <form id="mcp-connect" onSubmit={submit} noValidate>
        <p>{t('mcp.consent')}</p>
        <label className="form-label" htmlFor="mcp-name">{t('mcp.client_name')} *</label>
        <input id="mcp-name" className={`form-control${error ? ' is-invalid' : ''}`} value={name} onChange={(e) => setName(e.target.value)} />
        {error && <div className="invalid-feedback" role="alert">{error}</div>}
      </form>
    </Modal>
  )
}
