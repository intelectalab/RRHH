'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askConfirm } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { StatusBadge } from '@/ui/components/Status'
import { useToast } from '@/ui/components/Toast'

type Field = { key: string; label: string; secret: boolean; required: boolean }
type Connector = { code: string; name: string; category: string; installed: number; fields: Field[]; reads: string[]; writes: string[]; resources: string[] }
type Run = { id: string; resource: string; status: string; started_at: string; records_total: number | null; records_failed: number | null; error: string | null }
type Integration = {
  id: string; connector_code: string; connector_name: string | null; category: string | null; name: string; config: Record<string, string>; credential_keys: string[]
  status: string; health: string; consecutive_failures: number; last_sync_at: string | null; last_error: string | null; last_test_ok: boolean | null
  reads: string[]; writes: string[]; resources: string[]; last_runs: Run[]; allowed_actions: string[]
}
type Device = { id: string; code: string; name: string; status: string; last_sync_at: string | null; enrolled_workers: number; pending_unmatched: number; connection: string }

const HEALTH_TONE: Record<string, 'ok' | 'wa' | 'er' | 'gr'> = { ok: 'ok', degraded: 'wa', down: 'er', unknown: 'gr' }
const RUN_TONE: Record<string, 'ok' | 'wa' | 'er' | 'gr'> = { succeeded: 'ok', partial: 'wa', failed: 'er', running: 'gr' }

/**
 * INT-1 a INT-4 · INT-7 · Catálogo de conectores e integraciones instaladas: instalar con configuración y credenciales
 * (cifradas en el servidor; aquí solo se ve qué claves están guardadas), probar, activar, pausar, sincronizar,
 * desconectar, ver ejecuciones con sus errores y los relojes vinculados. El servidor valida permisos y estados.
 */
export function IntegrationsScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const [catalog, setCatalog] = useState<Connector[]>([])
  const [items, setItems] = useState<Integration[]>([])
  const [installing, setInstalling] = useState<Connector | null>(null)
  const [form, setForm] = useState<{ name: string; config: Record<string, string>; credentials: Record<string, string>; fake: boolean }>({ name: '', config: {}, credentials: {}, fake: false })
  const [open, setOpen] = useState<Integration | null>(null)
  const [devices, setDevices] = useState<Device[]>([])
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('intg.error')), [t])

  const load = useCallback(async () => {
    try {
      setCatalog((await api.get<{ data: Connector[] }>('/integration-connectors')).data)
      setItems((await api.get<{ data: Integration[] }>('/integrations')).data)
    } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])

  const detail = async (id: string) => {
    try {
      const i = (await api.get<{ data: Integration }>(`/integrations/${id}`)).data
      setOpen(i)
      setDevices(i.category === 'biometric' ? (await api.get<{ data: Device[] }>(`/integrations/${id}/devices`)).data : [])
    } catch (e) { onError(e) }
  }

  const act = async (i: Integration, action: string) => {
    if (action === 'disconnect' && !(await askConfirm(t('intg.confirm_disconnect'), { danger: true }))) return
    try {
      const r = (await api.post<{ data: Integration }>(`/integrations/${i.id}/${action}`, {})).data
      setError(null)
      toast(action === 'test' ? (r.last_test_ok ? t('intg.test_ok') : t('intg.test_failed')) : t(`intg.done_${action}`), action === 'test' && !r.last_test_ok ? 'error' : undefined)
      await load()
      if (action === 'disconnect') setOpen(null)
      else await detail(i.id)
    } catch (e) { onError(e) }
  }

  const install = async () => {
    if (!installing) return
    try {
      await api.post('/integrations', { connector_code: installing.code, name: form.name || installing.name, config: form.config, credentials: form.credentials, use_fake_adapter: form.fake })
      setInstalling(null)
      setError(null)
      toast(t('intg.installed_ok'))
      await load()
    } catch (e) { onError(e) }
  }

  const categories = [...new Set(catalog.map((c) => c.category))]

  return (
    <>
      <PageHeader title={t('intg.title')} sub={t('intg.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        <div style={{ display: 'grid', gap: 16 }}>
          <section className="card" style={{ padding: 16 }}>
            <h2>{t('intg.installed')}</h2>
            {items.length === 0 ? <p className="muted">{t('intg.none')}</p> : (
              <table className="table table-sm">
                <thead><tr><th>{t('intg.name')}</th><th>{t('intg.status')}</th><th>{t('intg.health')}</th><th>{t('intg.last_sync')}</th><th /></tr></thead>
                <tbody>{items.map((i) => (
                  <tr key={i.id}>
                    <td>{i.name}<div className="sub2">{i.connector_name}</div></td>
                    <td>{t(`intg.status_${i.status}`)}</td>
                    <td><StatusBadge tone={HEALTH_TONE[i.health] ?? 'gr'}>{t(`intg.health_${i.health}`)}</StatusBadge>{i.consecutive_failures > 0 && <div className="sub2">{t('intg.failures', { n: i.consecutive_failures })}</div>}</td>
                    <td>{i.last_sync_at ? formatDate(locale, i.last_sync_at) : t('intg.never')}</td>
                    <td><button type="button" className="btn btn-tertiary btn-sm" onClick={() => void detail(i.id)}>{t('intg.detail')}</button></td>
                  </tr>
                ))}</tbody>
              </table>
            )}
          </section>

          {open && (
            <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
              <h2>{open.name}</h2>
              <p className="sub2">{t('intg.reads')}: {open.reads.join(', ') || '—'} · {t('intg.writes')}: {open.writes.join(', ') || '—'}</p>
              {open.last_error && <Notice tone="warn">{t('intg.last_error')}: {open.last_error}</Notice>}
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                {open.allowed_actions.filter((a) => a !== 'update').map((a) => (
                  <button key={a} type="button" className={a === 'disconnect' ? 'btn btn-tertiary' : 'btn btn-secondary'} onClick={() => void act(open, a)}>{t(`intg.action_${a}`)}</button>
                ))}
                <button type="button" className="btn btn-tertiary" onClick={() => setOpen(null)}>{t('intg.close')}</button>
              </div>
              <h3>{t('intg.runs')}</h3>
              <ul>{open.last_runs.map((r) => (
                <li key={r.id}><StatusBadge tone={RUN_TONE[r.status] ?? 'gr'}>{t(`intg.run_${r.status}`)}</StatusBadge> {formatDate(locale, r.started_at)} · {r.resource}
                  {r.records_total !== null && <> · {t('intg.run_records', { total: r.records_total, failed: r.records_failed ?? 0 })}</>}
                  {r.error && <div className="sub2">{r.error}</div>}</li>
              ))}</ul>
              {devices.length > 0 && (<>
                <h3>{t('intg.devices')}</h3>
                <ul>{devices.map((d) => (
                  <li key={d.id}>{d.code} · {d.name} · {d.last_sync_at ? formatDate(locale, d.last_sync_at) : t('intg.never')} · {t('intg.enrolled', { n: d.enrolled_workers })}
                    {d.pending_unmatched > 0 && <> · {t('intg.unmatched', { n: d.pending_unmatched })}</>}</li>
                ))}</ul>
              </>)}
            </section>
          )}

          {installing && (
            <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
              <h2>{t('intg.install_title', { name: installing.name })}</h2>
              <div><label className="form-label" htmlFor="intg-name">{t('intg.name')}</label>
                <input id="intg-name" className="form-control" value={form.name} placeholder={installing.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
              {installing.fields.map((f) => (
                <div key={f.key}><label className="form-label" htmlFor={`intg-f-${f.key}`}>{f.label}{f.required ? ' *' : ''}</label>
                  <input id={`intg-f-${f.key}`} className="form-control" type={f.secret ? 'password' : 'text'} autoComplete="off"
                    value={(f.secret ? form.credentials[f.key] : form.config[f.key]) ?? ''}
                    onChange={(e) => setForm(f.secret ? { ...form, credentials: { ...form.credentials, [f.key]: e.target.value } } : { ...form, config: { ...form.config, [f.key]: e.target.value } })} />
                  {f.secret && <div className="sub2">{t('intg.secret_hint')}</div>}</div>
              ))}
              <label><input type="checkbox" checked={form.fake} onChange={(e) => setForm({ ...form, fake: e.target.checked })} /> {t('intg.fake')}</label>
              <div style={{ display: 'flex', gap: 8 }}>
                <button type="button" className="btn btn-primary" onClick={() => void install()}>{t('intg.save')}</button>
                <button type="button" className="btn btn-tertiary" onClick={() => setInstalling(null)}>{t('intg.cancel')}</button>
              </div>
            </section>
          )}

          <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }}>
            <h2>{t('intg.catalog')}</h2>
            {categories.map((cat) => (
              <div key={cat}>
                <h3>{t(`intg.cat_${cat}`)}</h3>
                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>{catalog.filter((c) => c.category === cat).map((c) => (
                  <div key={c.code} className="card" style={{ padding: 12, minWidth: 220 }}>
                    <strong>{c.name}</strong>
                    <div className="sub2">{t('intg.writes')}: {c.writes.join(', ')}</div>
                    {can('integrations.connections.create') && (
                      <button type="button" className="btn btn-secondary btn-sm" style={{ marginTop: 8 }} onClick={() => { setInstalling(c); setForm({ name: '', config: {}, credentials: {}, fake: false }) }}>{t('intg.install')}</button>
                    )}
                  </div>
                ))}</div>
              </div>
            ))}
          </section>
        </div>
        {toastNode}
      </main>
    </>
  )
}
