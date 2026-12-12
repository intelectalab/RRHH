'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Card } from '@/ui/components/Card'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import type { Assignment, PpeDelivery, Size } from './types'

/**
 * Portal → Mis activos y EPP (ACT-2, ACT-5, ACT-6): lo que tengo asignado, las actas de entrega y devolución por firmar
 * (firma electrónica simple con mi nombre), mis entregas de EPP con su vencimiento y mis tallas.
 */
export function MyAssetsScreen() {
  const { t, locale } = useT()
  const [assets, setAssets] = useState<Assignment[]>([])
  const [deliveries, setDeliveries] = useState<PpeDelivery[]>([])
  const [sizes, setSizes] = useState<Size[]>([])
  const [draft, setDraft] = useState({ size_scale: '', size_value: '' })
  const [name, setName] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)

  const fail = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('act.error')), [t])
  const load = useCallback(async () => {
    try {
      setAssets((await api.get<{ data: Assignment[] }>('/me/assets')).data)
      setDeliveries((await api.get<{ data: PpeDelivery[] }>('/me/ppe-deliveries')).data)
      setSizes((await api.get<{ data: Size[] }>('/me/sizes')).data)
      setError(null)
    } catch (e) { fail(e) }
  }, [fail])
  useEffect(() => { void load() }, [load])

  const signAsset = async (a: Assignment) => {
    try { await api.post(`/me/asset-assignments/${a.id}/sign`, { kind: a.pending_signature, full_name: name }); setDone(t('act.signed')); await load() } catch (e) { fail(e) }
  }
  const signDelivery = async (d: PpeDelivery) => {
    try { await api.post(`/ppe-deliveries/${d.id}/sign`, { channel: 'web', full_name: name }); setDone(t('act.signed')); await load() } catch (e) { fail(e) }
  }
  const saveSize = async () => {
    try {
      const next = [...sizes.filter((s) => s.size_scale !== draft.size_scale), draft]
      setSizes((await api.request<{ data: Size[] }>('/me/sizes', 'PUT', { sizes: next })).data); setDraft({ size_scale: '', size_value: '' }); setDone(t('act.sizes_saved'))
    } catch (e) { fail(e) }
  }

  const pending = assets.some((a) => a.pending_signature) || deliveries.some((d) => d.status !== 'signed')

  return (
    <>
      <PageHeader title={t('act.my_title')} sub={t('act.my_sub')} />
      <main className="main portal-main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {done && <Notice tone="ok" onDismiss={() => setDone(null)}>{done}</Notice>}
        {pending && (
          <div><label className="form-label" htmlFor="my-act-name">{t('act.sign_name')}</label>
            <input id="my-act-name" className="form-control" value={name} onChange={(e) => setName(e.target.value)} />
            <p className="sub2">{t('act.sign_note')}</p></div>
        )}
        <h2>{t('act.my_assets')}</h2>
        {assets.length === 0 ? <EmptyState title={t('act.my_assets_empty_title')} text={t('act.my_assets_empty_text')} /> : (
          <div className="portal-cards">
            {assets.map((a) => (
              <Card key={a.id} title={`${a.asset_code ?? ''} · ${a.asset_name ?? ''}`}>
                <p className="sub2">{t('act.since', { date: formatDate(locale, a.assigned_on) })}{a.returned_on && ` · ${t('act.returned_on', { date: formatDate(locale, a.returned_on) })}`}</p>
                {a.condition_out && <p>{a.condition_out}</p>}
                {a.pending_signature
                  ? <button type="button" className="btn btn-primary" disabled={!name.trim()} onClick={() => void signAsset(a)}>{t(`act.sign_${a.pending_signature}`)}</button>
                  : <StatusBadge tone="ok">{t('act.signed_badge')}</StatusBadge>}
              </Card>
            ))}
          </div>
        )}
        <h2>{t('act.my_ppe')}</h2>
        {deliveries.length === 0 ? <EmptyState title={t('act.my_ppe_empty_title')} text={t('act.my_ppe_empty_text')} /> : (
          <div className="portal-cards">
            {deliveries.map((d) => (
              <Card key={d.id} title={t('act.delivery_of', { date: formatDate(locale, d.delivered_on) })}>
                <ul>{d.items.map((i) => <li key={i.id}>{i.item_name}{i.size_value && ` (${i.size_value})`}{i.expires_on && ` · ${t('act.expires', { date: formatDate(locale, i.expires_on) })}`}</li>)}</ul>
                {d.status === 'signed'
                  ? <StatusBadge tone="ok">{t('act.signed_badge')}</StatusBadge>
                  : <button type="button" className="btn btn-primary" disabled={!name.trim()} onClick={() => void signDelivery(d)}>{t('act.sign_delivery')}</button>}
              </Card>
            ))}
          </div>
        )}
        <h2>{t('act.my_sizes')}</h2>
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          {sizes.map((s) => <p key={s.size_scale} style={{ width: '100%' }}>{s.size_scale}: <b>{s.size_value}</b></p>)}
          <div><label className="form-label" htmlFor="my-size-scale">{t('act.size_scale')}</label><input id="my-size-scale" className="form-control" value={draft.size_scale} onChange={(e) => setDraft({ ...draft, size_scale: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="my-size-value">{t('act.size')}</label><input id="my-size-value" className="form-control" value={draft.size_value} onChange={(e) => setDraft({ ...draft, size_value: e.target.value })} /></div>
          <button type="button" className="btn btn-secondary" disabled={!draft.size_scale || !draft.size_value} onClick={() => void saveSize()}>{t('act.save_size')}</button>
        </section>
      </main>
    </>
  )
}
