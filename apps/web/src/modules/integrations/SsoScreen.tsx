'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { StatusBadge } from '@/ui/components/Status'
import { useToast } from '@/ui/components/Toast'

type Sso = {
  id: string; name: string; protocol: 'saml' | 'oidc'; issuer: string | null; client_id: string | null; has_client_secret: boolean; domains: string[]
  enforced: boolean; auto_provision: boolean; status: 'draft' | 'active' | 'inactive'; users_count: number; allowed_actions: string[]
}

const EMPTY = { name: '', protocol: 'oidc', issuer: '', metadata_url: '', client_id: '', client_secret: '', domains: '', enforced: false, auto_provision: false }

/**
 * INT-5 · Conexiones de inicio de sesión único por dominio. El secreto se envía una vez y no vuelve; los roles se
 * administran en GestiaHR (el rol por defecto y el mapeo de grupos se aplican al aprovisionar).
 */
export function SsoScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const [items, setItems] = useState<Sso[]>([])
  const [form, setForm] = useState(EMPTY)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('intg.error')), [t])
  const load = useCallback(async () => {
    try { setItems((await api.get<{ data: Sso[] }>('/sso-connections')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])

  const create = async () => {
    try {
      await api.post('/sso-connections', { ...form, domains: form.domains.split(',').map((d) => d.trim()).filter(Boolean), client_secret: form.client_secret || null, metadata_url: form.metadata_url || null })
      setForm(EMPTY)
      setError(null)
      toast(t('intg.saved'))
      await load()
    } catch (e) { onError(e) }
  }
  const act = async (c: Sso, action: string) => {
    try {
      const r = await api.post<{ meta?: { deactivated?: number } }>(`/sso-connections/${c.id}/${action.replace('_', '-')}`, {})
      setError(null)
      toast(action === 'sync_directory' ? t('intg.sso_synced', { n: r.meta?.deactivated ?? 0 }) : t('intg.saved'))
      await load()
    } catch (e) { onError(e) }
  }

  return (
    <>
      <PageHeader title={t('intg.sso_title')} sub={t('intg.sso_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        <div style={{ display: 'grid', gap: 16 }}>
          <section className="card" style={{ padding: 16 }}>
            {items.length === 0 ? <p className="muted">{t('intg.sso_none')}</p> : (
              <table className="table table-sm"><tbody>{items.map((c) => (
                <tr key={c.id}>
                  <td>{c.name}<div className="sub2">{c.protocol.toUpperCase()} · {c.domains.join(', ')}</div></td>
                  <td><StatusBadge tone={c.status === 'active' ? 'ok' : 'gr'}>{t(`intg.sso_status_${c.status}`)}</StatusBadge>{c.enforced && <div className="sub2">{t('intg.sso_enforced')}</div>}</td>
                  <td>{t('intg.sso_users', { n: c.users_count })}</td>
                  <td style={{ display: 'flex', gap: 4 }}>{c.allowed_actions.filter((a) => a !== 'update').map((a) => (
                    <button key={a} type="button" className="btn btn-tertiary btn-sm" onClick={() => void act(c, a)}>{t(`intg.sso_action_${a}`)}</button>
                  ))}</td>
                </tr>
              ))}</tbody></table>
            )}
          </section>
          {can('integrations.sso.create') && (
            <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
              <h2>{t('intg.sso_new')}</h2>
              <div><label className="form-label" htmlFor="sso-name">{t('intg.name')}</label>
                <input id="sso-name" className="form-control" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="sso-protocol">{t('intg.sso_protocol')}</label>
                <select id="sso-protocol" className="form-control" value={form.protocol} onChange={(e) => setForm({ ...form, protocol: e.target.value })}>
                  <option value="oidc">{t('intg.sso_oidc')}</option><option value="saml">{t('intg.sso_saml')}</option></select></div>
              {(['issuer', 'metadata_url', 'client_id'] as const).map((k) => (
                <div key={k}><label className="form-label" htmlFor={`sso-${k}`}>{t(k === 'metadata_url' ? 'intg.sso_metadata' : `intg.sso_${k}`)}</label>
                  <input id={`sso-${k}`} className="form-control" value={form[k]} onChange={(e) => setForm({ ...form, [k]: e.target.value })} /></div>
              ))}
              <div><label className="form-label" htmlFor="sso-secret">{t('intg.sso_client_secret')}</label>
                <input id="sso-secret" type="password" autoComplete="off" className="form-control" value={form.client_secret} onChange={(e) => setForm({ ...form, client_secret: e.target.value })} />
                <div className="sub2">{t('intg.secret_hint')}</div></div>
              <div><label className="form-label" htmlFor="sso-domains">{t('intg.sso_domains')}</label>
                <input id="sso-domains" className="form-control" value={form.domains} onChange={(e) => setForm({ ...form, domains: e.target.value })} /></div>
              <label><input type="checkbox" checked={form.enforced} onChange={(e) => setForm({ ...form, enforced: e.target.checked })} /> {t('intg.sso_enforced')}</label>
              <label><input type="checkbox" checked={form.auto_provision} onChange={(e) => setForm({ ...form, auto_provision: e.target.checked })} /> {t('intg.sso_provision')}</label>
              <div><button type="button" className="btn btn-primary" onClick={() => void create()}>{t('intg.save')}</button></div>
            </section>
          )}
        </div>
        {toastNode}
      </main>
    </>
  )
}
