'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { StatusBadge } from '@/ui/components/Status'
import { useToast } from '@/ui/components/Toast'

type Branding = {
  product_name: string | null; primary_color: string | null; accent_color: string | null; login_message: string | null; email_footer: string | null
  email_sender_name: string | null; hide_product_brand: boolean; has_logo: boolean; has_logo_dark: boolean; has_favicon: boolean; published_at: string | null
  features: Record<string, boolean>; contrast: { minimum: number; ratio: number | null; ok: boolean }
}
type Domain = { id: string; domain: string; kind: string; is_primary: boolean; verified: boolean; active: boolean; verification: { type: string; name: string; value: string } | null; allowed_actions: string[] }

/**
 * Marca y dominio (WLB-1 a WLB-4): nombre, logotipos, colores con validación de contraste en el servidor, dominio propio
 * verificado por DNS. Solo se muestran las opciones que el plan incluye; el servidor también lo valida.
 */
export function BrandingScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const [b, setB] = useState<Branding | null>(null)
  const [form, setForm] = useState({ product_name: '', primary_color: '', accent_color: '', login_message: '', email_footer: '', email_sender_name: '', hide_product_brand: false })
  const [domains, setDomains] = useState<Domain[]>([])
  const [newDomain, setNewDomain] = useState('')
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('wlb.error')), [t])
  const edit = can('settings.branding.update')

  const load = useCallback(async () => {
    try {
      const data = (await api.get<{ data: Branding }>('/branding')).data
      setB(data)
      setForm({ product_name: data.product_name ?? '', primary_color: data.primary_color ?? '', accent_color: data.accent_color ?? '', login_message: data.login_message ?? '',
        email_footer: data.email_footer ?? '', email_sender_name: data.email_sender_name ?? '', hide_product_brand: data.hide_product_brand })
      setDomains((await api.get<{ data: Domain[] }>('/branding/domains')).data)
    } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])
  const run = async (fn: () => Promise<unknown>, msg: string) => { try { await fn(); setError(null); toast(msg); await load() } catch (e) { onError(e) } }
  const save = () => {
    const body: Record<string, unknown> = { product_name: form.product_name || null, login_message: form.login_message || null, email_footer: form.email_footer || null, email_sender_name: form.email_sender_name || null }
    if (b?.features['white_label.colors']) { body.primary_color = form.primary_color || null; body.accent_color = form.accent_color || null }
    if (b?.features['white_label.remove_product_brand']) body.hide_product_brand = form.hide_product_brand
    return run(() => api.request('/branding', 'PUT', body), t('wlb.saved'))
  }
  const upload = (kind: string, file: File) => {
    const data = new FormData()
    data.append('kind', kind)
    data.append('file', file, file.name)
    return run(() => api.postForm('/branding/assets', data), t('wlb.uploaded'))
  }

  return (
    <>
      <PageHeader title={t('wlb.title')} sub={t('wlb.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {b && (
          <div style={{ display: 'grid', gap: 16 }}>
            <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
              <h2>{t('wlb.brand')}</h2>
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
                <div><label className="form-label" htmlFor="wb-name">{t('wlb.product_name')}</label>
                  <input id="wb-name" className="form-control" disabled={!edit} value={form.product_name} onChange={(e) => setForm({ ...form, product_name: e.target.value })} /></div>
                {b.features['white_label.colors'] && (<>
                  <div><label className="form-label" htmlFor="wb-primary">{t('wlb.primary_color')}</label>
                    <input id="wb-primary" className="form-control" placeholder={t('wlb.color_placeholder')} disabled={!edit} value={form.primary_color} onChange={(e) => setForm({ ...form, primary_color: e.target.value })} /></div>
                  <div><label className="form-label" htmlFor="wb-accent">{t('wlb.accent_color')}</label>
                    <input id="wb-accent" className="form-control" placeholder={t('wlb.color_placeholder')} disabled={!edit} value={form.accent_color} onChange={(e) => setForm({ ...form, accent_color: e.target.value })} /></div>
                </>)}
              </div>
              {b.features['white_label.colors'] && b.contrast.ratio !== null && (
                <p className="muted">{t('wlb.contrast', { ratio: b.contrast.ratio, minimum: b.contrast.minimum })} <StatusBadge tone={b.contrast.ok ? 'ok' : 'er'}>{b.contrast.ok ? t('wlb.contrast_ok') : t('wlb.contrast_low')}</StatusBadge></p>
              )}
              <div><label className="form-label" htmlFor="wb-login">{t('wlb.login_message')}</label>
                <input id="wb-login" className="form-control" disabled={!edit} value={form.login_message} onChange={(e) => setForm({ ...form, login_message: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="wb-sender">{t('wlb.email_sender_name')}</label>
                <input id="wb-sender" className="form-control" disabled={!edit} value={form.email_sender_name} onChange={(e) => setForm({ ...form, email_sender_name: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="wb-footer">{t('wlb.email_footer')}</label>
                <textarea id="wb-footer" className="form-control" rows={2} disabled={!edit} value={form.email_footer} onChange={(e) => setForm({ ...form, email_footer: e.target.value })} /></div>
              {b.features['white_label.remove_product_brand'] && (
                <label><input type="checkbox" disabled={!edit} checked={form.hide_product_brand} onChange={(e) => setForm({ ...form, hide_product_brand: e.target.checked })} /> {t('wlb.hide_product_brand')}</label>
              )}
              {!b.features['white_label.email'] && <Notice tone="info">{t('wlb.email_not_in_plan')}</Notice>}
              {edit && <div><button type="button" className="btn btn-primary" onClick={() => void save()}>{t('wlb.save')}</button></div>}
            </section>
            {edit && (
              <section className="card" style={{ padding: 16, display: 'flex', gap: 16, flexWrap: 'wrap' }}>
                <h2 style={{ width: '100%' }}>{t('wlb.assets')}</h2>
                {(['logo', 'logo_dark', 'favicon'] as const).map((k) => (
                  <label key={k} className="btn btn-secondary">{t(`wlb.asset_${k}`)}{(k === 'logo' ? b.has_logo : k === 'logo_dark' ? b.has_logo_dark : b.has_favicon) && ` · ${t('wlb.loaded')}`}
                    <input type="file" accept="image/png,image/jpeg,image/webp,image/x-icon" hidden onChange={(e) => { const f = e.target.files?.[0]; if (f) void upload(k, f) }} /></label>
                ))}
              </section>
            )}
            {b.features['white_label.domain'] && (
              <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
                <h2>{t('wlb.domains')}</h2>
                {can('settings.branding.manage_domain') && (
                  <div style={{ display: 'flex', gap: 8, alignItems: 'end' }}>
                    <div><label className="form-label" htmlFor="wd-domain">{t('wlb.domain')}</label>
                      <input id="wd-domain" className="form-control" value={newDomain} onChange={(e) => setNewDomain(e.target.value)} /></div>
                    <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/branding/domains', { domain: newDomain }), t('wlb.domain_added'))}>{t('wlb.add_domain')}</button>
                  </div>
                )}
                <table className="table table-sm"><tbody>{domains.map((d) => (
                  <tr key={d.id}><td>{d.domain}{d.is_primary && <> <StatusBadge tone="ok">{t('wlb.primary')}</StatusBadge></>}</td>
                    <td>{d.verified ? <StatusBadge tone={d.active ? 'ok' : 'gr'}>{d.active ? t('wlb.verified') : t('wlb.inactive')}</StatusBadge> : <StatusBadge tone="wa">{t('wlb.pending')}</StatusBadge>}
                      {d.verification && <div className="muted">{t('wlb.txt_instructions', { name: d.verification.name, value: d.verification.value })}</div>}</td>
                    <td style={{ display: 'flex', gap: 4 }}>{can('settings.branding.manage_domain') && d.allowed_actions.map((a) => (
                      <button key={a} type="button" className="btn btn-tertiary" onClick={() => void run(() => (a === 'remove' ? api.request(`/branding/domains/${d.id}`, 'DELETE') : api.post(`/branding/domains/${d.id}/${a}`)), t('wlb.saved'))}>{t(`wlb.action_${a.replace('-', '_')}`)}</button>
                    ))}</td></tr>
                ))}</tbody></table>
              </section>
            )}
          </div>
        )}
        {toastNode}
      </main>
    </>
  )
}
