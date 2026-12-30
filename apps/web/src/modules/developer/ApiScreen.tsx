'use client'

import Link from 'next/link'
import { useEffect, useState, type FormEvent } from 'react'
import { api, type Schema } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn, type TableFilter } from '@/ui/components/DataTable'
import { Modal } from '@/ui/components/Modal'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type ApiToken = Schema<'ApiToken'>
type WebhookEndpoint = Schema<'WebhookEndpoint'>
type WebhookDelivery = Schema<'WebhookDelivery'>
type Scope = { code: string; module: string; kind: string; sensitive: boolean; description: string }
type CallRow = { id: string; token_name: string | null; method: string; path: string; status_code: number; duration_ms: number | null; occurred_at: string }
type CallSummary = { from: string; to: string; calls: number; errors: number; throttled: number; avg_duration_ms: number | null }
type PublicEvent = { name: string; description: string }

/** Muestra un secreto una sola vez con su aviso (token de API o secreto de firma de un webhook). */
function SecretModal({ title, secret, note, onClose }: { title: string; secret: string; note?: string; onClose: () => void }) {
  const { t } = useT()
  return (
    <Modal title={title} onClose={onClose} footer={<button type="button" className="btn btn-primary" onClick={onClose}>{t('dev.secret_done')}</button>}>
      <Notice tone="warn">{t('dev.secret_once')}</Notice>
      <code className="d-block p-2 mb-2" style={{ wordBreak: 'break-all' }}>{secret}</code>
      <button type="button" className="btn btn-sec btn-sm" onClick={() => { void navigator.clipboard?.writeText(secret) }}>{t('dev.copy')}</button>
      {note && <p className="sub2 mt-2 mb-0">{note}</p>}
    </Modal>
  )
}

/**
 * API-1 a API-4 · Configuración → API e integraciones: tokens de API con alcances (el secreto se ve una vez),
 * suscripciones de webhook con su registro de entregas y reenvío, y registro de llamadas por token.
 */
export function ApiScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node } = useToast()
  const initial = typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('tab') : null
  const [tab, setTab] = useState(initial ?? (can('identity.api_tokens.view') ? 'tokens' : 'webhooks'))
  return (
    <>
      <PageHeader title={t('dev.title')} sub={t('dev.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <p className="mb-3"><Link href="/configuracion">{t('dev.back')}</Link> · <a href="/api/v1/public/developer/reference" target="_blank" rel="noreferrer">{t('dev.portal')}</a></p>
        <Tabs label={t('dev.title')} value={tab} onChange={setTab} items={[
          ...(can('identity.api_tokens.view') ? [{ id: 'tokens', label: t('dev.tab_tokens'), content: <TokensTab toast={toast} /> }] : []),
          ...(can('integrations.webhooks.view') ? [{ id: 'webhooks', label: t('dev.tab_webhooks'), content: <WebhooksTab toast={toast} /> }] : []),
          ...(can('integrations.webhook_deliveries.view') ? [{ id: 'deliveries', label: t('dev.tab_deliveries'), content: <DeliveriesTab toast={toast} /> }] : []),
          ...(can('identity.api_tokens.view') ? [{ id: 'calls', label: t('dev.tab_calls'), content: <CallsTab /> }] : []),
        ]} />
      </main>
      {node}
    </>
  )
}

function TokensTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [reload, setReload] = useState(0)
  const [creating, setCreating] = useState(false)
  const [secret, setSecret] = useState<string | null>(null)
  const [revoking, setRevoking] = useState<ApiToken | null>(null)

  async function revoke(token: ApiToken) {
    try {
      await api.post(`/api-tokens/${token.id}/revoke`, {})
      toast(t('dev.token_revoked'))
      setReload((k) => k + 1)
    } catch (err) {
      toast(formErrors(err, t).general ?? t('dev.error'), 'error')
    } finally {
      setRevoking(null)
    }
  }

  const columns: Array<TableColumn<ApiToken>> = [
    { key: 'name', label: t('dev.token_name'), hideable: false, render: (r) => <><b>{r.name}</b><span className="sub2">{r.token_prefix}…</span></> },
    { key: 'kind', label: t('dev.token_kind'), render: (r) => t(`dev.kind_${r.kind}`) },
    { key: 'scopes', label: t('dev.scopes'), render: (r) => <span className="sub2">{r.scopes.join(', ')}</span> },
    { key: 'owner', label: t('dev.owner'), render: (r) => r.owner_name ?? '—' },
    { key: 'last_used', label: t('dev.last_used'), render: (r) => r.last_used_at ? formatDateTime(locale, r.last_used_at) : t('dev.never') },
    { key: 'expires', label: t('dev.expires'), render: (r) => r.expires_at ? formatDateTime(locale, r.expires_at) : t('dev.no_expiry') },
    { key: 'status', label: t('dev.status'), render: (r) => <>
      <span className={`st ${r.status === 'active' ? 'ok' : 'ne'}`}>{t(`dev.token_status_${r.status}`)}</span>
      {r.needs_review && <span className="sub2">{(r.review_reasons ?? []).map((x) => t(`dev.review_${x}`)).join(' · ')}</span>}
    </> },
  ]
  const filters: TableFilter[] = [
    { key: 'status', label: t('dev.status'), options: ['active', 'revoked', 'expired'].map((s) => ({ value: s, label: t(`dev.token_status_${s}`) })) },
  ]
  return (
    <>
      <DataTable<ApiToken> resource="api-tokens" endpoint="/api-tokens" defaultSort="-created_at" searchLabel={t('dev.token_search')} reloadKey={reload}
        rowKey={(r) => r.id} columns={columns} filters={filters}
        toolbar={can('identity.api_tokens.create') ? () => <button type="button" className="btn btn-primary" onClick={() => setCreating(true)}>{t('dev.token_new')}</button> : undefined}
        empty={<EmptyState title={t('dev.tokens_empty_title')} text={t('dev.tokens_empty_text')} />}
        rowActions={(r) => can('identity.api_tokens.revoke') && r.status === 'active' ? <button type="button" className="btn btn-ter btn-sm" onClick={() => setRevoking(r)}>{t('dev.revoke')}</button> : null}
      />
      {creating && <TokenForm onClose={() => setCreating(false)} onSaved={(tk) => { setCreating(false); setReload((k) => k + 1); if (tk.token) setSecret(tk.token) }} toast={toast} />}
      {secret && <SecretModal title={t('dev.token_created')} secret={secret} note={t('dev.token_usage')} onClose={() => setSecret(null)} />}
      {revoking && (
        <Modal title={t('dev.revoke_title')} tone="danger" onClose={() => setRevoking(null)} footer={<>
          <button type="button" className="btn btn-sec" onClick={() => setRevoking(null)}>{t('common.cancel')}</button>
          <button type="button" className="btn btn-pel-sec" onClick={() => { void revoke(revoking) }}>{t('dev.revoke')}</button>
        </>}>
          <p className="mb-0">{t('dev.revoke_text', { name: revoking.name })}</p>
        </Modal>
      )}
    </>
  )
}

function TokenForm({ onClose, onSaved, toast }: { onClose: () => void; onSaved: (t: ApiToken) => void; toast: Toast }) {
  const { t } = useT()
  const [scopes, setScopes] = useState<Scope[]>([])
  const [form, setForm] = useState({ name: '', expires_at: '', rate_limit_per_minute: '', ip_allowlist: '' })
  const [chosen, setChosen] = useState<Set<string>>(new Set())
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    void api.get<{ data: Scope[] }>('/api-scopes').then((r) => setScopes(r.data)).catch(loadFailed(() => setScopes([])))
  }, [])
  const toggle = (code: string) => setChosen((s) => { const n = new Set(s); if (n.has(code)) n.delete(code); else n.add(code); return n })

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    try {
      const res = await api.post<{ data: ApiToken }>('/api-tokens', {
        name: form.name, scopes: [...chosen],
        expires_at: form.expires_at || null,
        rate_limit_per_minute: form.rate_limit_per_minute ? Number(form.rate_limit_per_minute) : null,
        ip_allowlist: form.ip_allowlist.split(',').map((x) => x.trim()).filter(Boolean),
      })
      onSaved(res.data)
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }

  const modules = [...new Set(scopes.map((s) => s.module))]
  return (
    <Modal title={t('dev.token_new')} size="l" onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="dev-token" className="btn btn-primary" disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t('dev.token_create')}</button>
    </>}>
      <form id="dev-token" onSubmit={submit} noValidate>
        <div className="mb-3">
          <label className="form-label" htmlFor="tk-name">{t('dev.token_name')} *</label>
          <input id="tk-name" className={`form-control${errors.name ? ' is-invalid' : ''}`} value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} />
          {errors.name && <div className="invalid-feedback" role="alert">{errors.name}</div>}
        </div>
        <div className="row g-2 mb-3">
          <div className="col-6">
            <label className="form-label" htmlFor="tk-exp">{t('dev.expires')}</label>
            <input id="tk-exp" type="date" className={`form-control${errors.expires_at ? ' is-invalid' : ''}`} value={form.expires_at} onChange={(e) => setForm((f) => ({ ...f, expires_at: e.target.value }))} />
            {errors.expires_at && <div className="invalid-feedback" role="alert">{errors.expires_at}</div>}
          </div>
          <div className="col-6">
            <label className="form-label" htmlFor="tk-rate">{t('dev.rate_limit')}</label>
            <input id="tk-rate" type="number" min={1} className="form-control" value={form.rate_limit_per_minute} onChange={(e) => setForm((f) => ({ ...f, rate_limit_per_minute: e.target.value }))} />
            <div className="form-text">{t('dev.rate_limit_help')}</div>
          </div>
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="tk-ips">{t('dev.ip_allowlist')}</label>
          <input id="tk-ips" className={`form-control${errors.ip_allowlist ? ' is-invalid' : ''}`} placeholder="203.0.113.0/24" value={form.ip_allowlist} onChange={(e) => setForm((f) => ({ ...f, ip_allowlist: e.target.value }))} />
          {errors.ip_allowlist && <div className="invalid-feedback" role="alert">{errors.ip_allowlist}</div>}
        </div>
        <fieldset>
          <legend className="form-label">{t('dev.scopes')} *</legend>
          <p className="form-text mt-0">{t('dev.scopes_help')}</p>
          {errors.scopes && <div className="text-danger small mb-2" role="alert">{errors.scopes}</div>}
          <div style={{ maxHeight: 280, overflowY: 'auto' }}>
            {modules.map((m) => (
              <div key={m} className="mb-2">
                <b className="small">{m}</b>
                {scopes.filter((s) => s.module === m).map((s) => (
                  <div key={s.code} className="form-check">
                    <input id={`sc-${s.code}`} type="checkbox" className="form-check-input" checked={chosen.has(s.code)} onChange={() => toggle(s.code)} />
                    <label className="form-check-label" htmlFor={`sc-${s.code}`}>
                      <code>{s.code}</code>{s.sensitive && <> · <b>{t('dev.sensitive')}</b></>} <span className="sub2">{s.description}</span>
                    </label>
                  </div>
                ))}
              </div>
            ))}
          </div>
        </fieldset>
      </form>
    </Modal>
  )
}

function WebhooksTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [reload, setReload] = useState(0)
  const [editing, setEditing] = useState<WebhookEndpoint | 'new' | null>(null)
  const [secret, setSecret] = useState<string | null>(null)
  const [deleting, setDeleting] = useState<WebhookEndpoint | null>(null)

  async function act(r: WebhookEndpoint, action: 'pause' | 'resume' | 'test' | 'rotate-secret') {
    try {
      const res = await api.post<{ data: WebhookEndpoint & { last_test?: { status?: string } | null } }>(`/webhook-endpoints/${r.id}/${action}`, {})
      if (action === 'rotate-secret' && res.data.secret) setSecret(res.data.secret)
      else if (action === 'test') toast(t(res.data.last_test?.status === 'delivered' ? 'dev.test_ok' : 'dev.test_failed'), res.data.last_test?.status === 'delivered' ? 'ok' : 'error')
      else toast(t(`dev.webhook_done_${action}`))
      setReload((k) => k + 1)
    } catch (err) {
      toast(formErrors(err, t).general ?? t('dev.error'), 'error')
    }
  }

  async function remove(r: WebhookEndpoint) {
    try {
      await api.request(`/webhook-endpoints/${r.id}`, 'DELETE')
      toast(t('dev.webhook_deleted'))
      setReload((k) => k + 1)
    } catch (err) {
      toast(formErrors(err, t).general ?? t('dev.error'), 'error')
    } finally {
      setDeleting(null)
    }
  }

  const columns: Array<TableColumn<WebhookEndpoint>> = [
    { key: 'name', label: t('dev.webhook_name'), hideable: false, render: (r) => <><b>{r.name}</b><span className="sub2">{r.url}</span></> },
    { key: 'events', label: t('dev.events'), render: (r) => <span className="sub2">{r.events.join(', ')}</span> },
    { key: 'last', label: t('dev.last_success'), render: (r) => r.last_success_at ? formatDateTime(locale, r.last_success_at) : '—' },
    { key: 'status', label: t('dev.status'), render: (r) => <span className={`st ${r.status === 'active' ? 'ok' : r.status === 'failing' ? 'er' : 'ne'}`}>{t(`dev.webhook_status_${r.status}`)}</span> },
  ]
  return (
    <>
      <DataTable<WebhookEndpoint> resource="webhook-endpoints" endpoint="/webhook-endpoints" defaultSort="-created_at" searchLabel={t('dev.webhook_search')} reloadKey={reload}
        rowKey={(r) => r.id} columns={columns}
        toolbar={can('integrations.webhooks.create') ? () => <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>{t('dev.webhook_new')}</button> : undefined}
        empty={<EmptyState title={t('dev.webhooks_empty_title')} text={t('dev.webhooks_empty_text')} />}
        rowActions={(r) => <>
          {can('integrations.webhooks.update') && <button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing(r)}>{t('dev.edit')}</button>}
          {can('integrations.webhooks.test') && <button type="button" className="btn btn-ter btn-sm" onClick={() => { void act(r, 'test') }}>{t('dev.test')}</button>}
          {(r.allowed_actions ?? []).includes('pause') && can('integrations.webhooks.pause') && <button type="button" className="btn btn-ter btn-sm" onClick={() => { void act(r, 'pause') }}>{t('dev.pause')}</button>}
          {(r.allowed_actions ?? []).includes('resume') && can('integrations.webhooks.resume') && <button type="button" className="btn btn-ter btn-sm" onClick={() => { void act(r, 'resume') }}>{t('dev.resume')}</button>}
          {can('integrations.webhooks.rotate_secret') && <button type="button" className="btn btn-ter btn-sm" onClick={() => { void act(r, 'rotate-secret') }}>{t('dev.rotate')}</button>}
          {can('integrations.webhooks.delete') && <button type="button" className="btn btn-ter btn-sm" onClick={() => setDeleting(r)}>{t('dev.delete')}</button>}
        </>}
      />
      {editing && <WebhookForm endpoint={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={(w) => { setEditing(null); setReload((k) => k + 1); if (w.secret) setSecret(w.secret) }} toast={toast} />}
      {secret && <SecretModal title={t('dev.webhook_secret')} secret={secret} note={t('dev.webhook_secret_usage')} onClose={() => setSecret(null)} />}
      {deleting && (
        <Modal title={t('dev.delete_title')} tone="danger" onClose={() => setDeleting(null)} footer={<>
          <button type="button" className="btn btn-sec" onClick={() => setDeleting(null)}>{t('common.cancel')}</button>
          <button type="button" className="btn btn-pel-sec" onClick={() => { void remove(deleting) }}>{t('dev.delete')}</button>
        </>}>
          <p className="mb-0">{t('dev.delete_text', { name: deleting.name })}</p>
        </Modal>
      )}
    </>
  )
}

function WebhookForm({ endpoint, onClose, onSaved, toast }: { endpoint: WebhookEndpoint | null; onClose: () => void; onSaved: (w: WebhookEndpoint) => void; toast: Toast }) {
  const { t } = useT()
  const [events, setEvents] = useState<PublicEvent[]>([])
  const [form, setForm] = useState({ name: endpoint?.name ?? '', url: endpoint?.url ?? '' })
  const [chosen, setChosen] = useState<Set<string>>(new Set(endpoint?.events ?? []))
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    void api.get<{ data: PublicEvent[] }>('/events').then((r) => setEvents(r.data)).catch(loadFailed(() => setEvents([])))
  }, [])

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    const body = { name: form.name || null, url: form.url, events: [...chosen] }
    try {
      const res = endpoint
        ? await api.request<{ data: WebhookEndpoint }>(`/webhook-endpoints/${endpoint.id}`, 'PATCH', body)
        : await api.post<{ data: WebhookEndpoint }>('/webhook-endpoints', body)
      toast(t('dev.webhook_saved'))
      onSaved(res.data)
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Modal title={t(endpoint ? 'dev.webhook_edit' : 'dev.webhook_new')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="dev-webhook" className="btn btn-primary" disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t('common.save')}</button>
    </>}>
      <form id="dev-webhook" onSubmit={submit} noValidate>
        <div className="mb-3">
          <label className="form-label" htmlFor="wh-name">{t('dev.webhook_name')}</label>
          <input id="wh-name" className="form-control" value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} />
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="wh-url">{t('dev.webhook_url')} *</label>
          <input id="wh-url" type="url" className={`form-control${errors.url ? ' is-invalid' : ''}`} placeholder="https://" value={form.url} onChange={(e) => setForm((f) => ({ ...f, url: e.target.value }))} />
          {errors.url && <div className="invalid-feedback" role="alert">{errors.url}</div>}
        </div>
        <fieldset>
          <legend className="form-label">{t('dev.events')} *</legend>
          {errors.events && <div className="text-danger small mb-2" role="alert">{errors.events}</div>}
          {events.map((ev) => (
            <div key={ev.name} className="form-check">
              <input id={`ev-${ev.name}`} type="checkbox" className="form-check-input" checked={chosen.has(ev.name)}
                onChange={() => setChosen((s) => { const n = new Set(s); if (n.has(ev.name)) n.delete(ev.name); else n.add(ev.name); return n })} />
              <label className="form-check-label" htmlFor={`ev-${ev.name}`}><code>{ev.name}</code> <span className="sub2">{ev.description}</span></label>
            </div>
          ))}
          <p className="form-text">{t('dev.events_help')}</p>
        </fieldset>
      </form>
    </Modal>
  )
}

function DeliveriesTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [reload, setReload] = useState(0)

  async function retry(r: WebhookDelivery) {
    try {
      const res = await api.post<{ data: WebhookDelivery }>(`/webhook-deliveries/${r.id}/retry`, {})
      toast(t(res.data.status === 'delivered' ? 'dev.retry_ok' : 'dev.retry_failed'), res.data.status === 'delivered' ? 'ok' : 'error')
      setReload((k) => k + 1)
    } catch (err) {
      toast(formErrors(err, t).general ?? t('dev.error'), 'error')
    }
  }

  const columns: Array<TableColumn<WebhookDelivery>> = [
    { key: 'event', label: t('dev.event'), hideable: false, render: (r) => <><b>{r.event}</b><span className="sub2">{r.event_id ?? ''}</span></> },
    { key: 'created', label: t('dev.date'), render: (r) => r.created_at ? formatDateTime(locale, r.created_at) : '—' },
    { key: 'attempts', label: t('dev.attempts'), render: (r) => String(r.attempts) },
    { key: 'response', label: t('dev.response'), render: (r) => r.response_code ? String(r.response_code) : (r.response_body ?? '—') },
    { key: 'next', label: t('dev.next_attempt'), render: (r) => r.next_attempt_at ? formatDateTime(locale, r.next_attempt_at) : '—' },
    { key: 'status', label: t('dev.status'), render: (r) => <span className={`st ${r.status === 'delivered' ? 'ok' : r.status === 'pending' ? 'ne' : 'er'}`}>{t(`dev.delivery_status_${r.status}`)}</span> },
  ]
  const filters: TableFilter[] = [
    { key: 'status', label: t('dev.status'), options: ['pending', 'delivered', 'failed', 'exhausted'].map((s) => ({ value: s, label: t(`dev.delivery_status_${s}`) })) },
  ]
  return (
    <DataTable<WebhookDelivery> resource="webhook-deliveries" endpoint="/webhook-deliveries" defaultSort="-created_at" searchLabel={t('dev.delivery_search')} reloadKey={reload}
      rowKey={(r) => r.id} columns={columns} filters={filters}
      empty={<EmptyState title={t('dev.deliveries_empty_title')} text={t('dev.deliveries_empty_text')} />}
      rowActions={(r) => can('integrations.webhook_deliveries.retry') && r.status !== 'pending' ? <button type="button" className="btn btn-ter btn-sm" onClick={() => { void retry(r) }}>{t('dev.retry')}</button> : null}
    />
  )
}

function CallsTab() {
  const { t, locale } = useT()
  const [summary, setSummary] = useState<CallSummary | null>(null)
  useEffect(() => {
    void api.get<{ meta: { summary: CallSummary } }>('/api-request-logs?per_page=1').then((r) => setSummary(r.meta.summary)).catch(loadFailed(() => setSummary(null)))
  }, [])
  const columns: Array<TableColumn<CallRow>> = [
    { key: 'date', label: t('dev.date'), hideable: false, render: (r) => formatDateTime(locale, r.occurred_at) },
    { key: 'token', label: t('dev.token_name'), render: (r) => r.token_name ?? '—' },
    { key: 'call', label: t('dev.call'), render: (r) => <code>{r.method} {r.path}</code> },
    { key: 'status', label: t('dev.status'), render: (r) => <span className={`st ${r.status_code < 400 ? 'ok' : 'er'}`}>{r.status_code}</span> },
    { key: 'ms', label: t('dev.latency'), render: (r) => r.duration_ms === null ? '—' : `${r.duration_ms} ms` },
  ]
  const filters: TableFilter[] = [
    { key: 'status', label: t('dev.status'), options: [{ value: 'success', label: t('dev.calls_success') }, { value: 'error', label: t('dev.calls_error') }] },
  ]
  return (
    <>
      {summary && <p className="sub2">{t('dev.calls_summary', { calls: summary.calls, errors: summary.errors, throttled: summary.throttled, ms: summary.avg_duration_ms ?? '—', from: summary.from, to: summary.to })}</p>}
      <DataTable<CallRow> resource="api-request-logs" endpoint="/api-request-logs" defaultSort="-occurred_at" searchLabel={t('dev.calls_search')}
        rowKey={(r) => r.id} columns={columns} filters={filters}
        empty={<EmptyState title={t('dev.calls_empty_title')} text={t('dev.calls_empty_text')} />}
      />
    </>
  )
}
