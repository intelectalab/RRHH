'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SkeletonBlock } from '@/ui/components/Skeleton'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'

type Money = { amount: string; currency: string }
type Availability = {
  employment_id: string
  period_code: string
  earned_to_date: Money
  available: Money
  percentage: string | null
  max_amount: Money | null
  earned_days: number
  elapsed_days: number
  unjustified_absences: number
  requests_used: number
  requests_limit: number | null
  auto_approval: boolean
  channels: Array<'bank' | 'wallet'>
}
type MyAdvance = {
  id: string
  amount: Money
  period_code: string
  status: 'requested' | 'approved' | 'rejected' | 'paid' | 'deducted' | 'cancelled'
  channel: 'bank' | 'wallet'
  payout?: { status: 'pending' | 'confirmed' | 'rejected' } | null
}

/**
 * Portal → Adelanto de sueldo (PRE-4). Muestra lo que la API calcula como disponible (días devengados, tope y
 * frecuencia de la política) y permite pedirlo; dentro de la política queda aprobado al instante. El navegador no
 * calcula nada: solo formatea lo que devuelve /me/salary-advances/available.
 */
export function MyAdvanceScreen() {
  const { t, locale } = useT()
  const { toast, node: toastNode } = useToast()
  const [avail, setAvail] = useState<Availability | null>(null)
  const [rows, setRows] = useState<MyAdvance[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [amount, setAmount] = useState('')
  const [channel, setChannel] = useState<'bank' | 'wallet'>('bank')
  const [sending, setSending] = useState(false)

  const load = useCallback(async () => {
    try {
      const [a, r] = await Promise.all([
        api.get<{ data: Availability }>('/me/salary-advances/available'),
        api.get<{ data: MyAdvance[] }>('/me/salary-advances'),
      ])
      setAvail(a.data)
      setRows(r.data)
      if (!a.data.channels.includes(channel)) setChannel(a.data.channels[0] ?? 'bank')
      setFailed(false)
    } catch {
      setFailed(true)
    }
  }, [channel])

  useEffect(() => { void load() }, [load])

  const money = (m?: Money | null) => (m ? `${m.currency} ${formatNumber(locale, m.amount)}` : '—')

  const request = async () => {
    setSending(true)
    try {
      const res = await api.post<{ data: MyAdvance }>('/me/salary-advances', { amount, channel })
      toast(res.data.status === 'approved' ? t('myadv.ok_auto', { period: res.data.period_code }) : t('myadv.ok_manual'))
      setAmount('')
      await load()
    } catch (e) {
      toast(e instanceof Error ? e.message : t('myadv.error'), 'error')
    } finally {
      setSending(false)
    }
  }

  const hasAvailable = avail !== null && Number(avail.available.amount) > 0

  return (
    <>
      <PageHeader title={t('myadv.title')} sub={t('myadv.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {failed && <ErrorState text={t('myadv.error')} retryLabel={t('mybol.retry')} onRetry={() => void load()} />}
        {avail === null && !failed && <SkeletonBlock />}
        {avail && (
          <section className="card" style={{ padding: 16 }}>
            <p className="sub2">{t('myadv.available_title')}</p>
            <p style={{ fontSize: 28, fontWeight: 600, margin: '4px 0 8px' }}>{money(avail.available)}</p>
            <ul className="sub2" style={{ margin: 0, paddingLeft: 18 }}>
              <li>{t('myadv.earned', { earned: String(avail.earned_days), elapsed: String(avail.elapsed_days) })}</li>
              {avail.unjustified_absences > 0 && <li>{t('myadv.absences', { count: String(avail.unjustified_absences) })}</li>}
              {avail.percentage !== null && <li>{t('myadv.policy', { pct: formatNumber(locale, avail.percentage) })}</li>}
              {avail.max_amount && <li>{t('myadv.max_amount', { amount: money(avail.max_amount) })}</li>}
              {avail.requests_limit !== null && <li>{t('myadv.requests', { used: String(avail.requests_used), limit: String(avail.requests_limit) })}</li>}
              <li>{t(avail.auto_approval ? 'myadv.auto' : 'myadv.manual')}</li>
            </ul>
            {!hasAvailable && <Notice tone="info">{t('myadv.none_available')}</Notice>}
            {hasAvailable && (
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end', marginTop: 12 }}>
                <div>
                  <label className="form-label" htmlFor="adv-amount">{t('myadv.amount')}</label>
                  <input id="adv-amount" inputMode="decimal" className="form-control" value={amount} onChange={(e) => setAmount(e.target.value)} />
                </div>
                {avail.channels.length > 1 && (
                  <div>
                    <label className="form-label" htmlFor="adv-channel">{t('myadv.channel')}</label>
                    <select id="adv-channel" className="form-control" value={channel} onChange={(e) => setChannel(e.target.value as 'bank' | 'wallet')}>
                      {avail.channels.map((c) => <option key={c} value={c}>{t(`myadv.channel_${c}`)}</option>)}
                    </select>
                  </div>
                )}
                <button type="button" className="btn btn-primary" disabled={!amount || sending} onClick={() => void request()}>{t('myadv.request')}</button>
              </div>
            )}
          </section>
        )}

        {rows !== null && (
          <section className="card">
            <div className="card-header"><h2>{t('myadv.history')}</h2></div>
            {rows.length === 0 ? <EmptyState title={t('myadv.empty_title')} text={t('myadv.empty_text')} /> : (
              <div className="tabla-wrap">
                <table className="table">
                  <thead><tr><th>{t('myadv.col_period')}</th><th>{t('myadv.col_amount')}</th><th>{t('myadv.col_channel')}</th><th>{t('myadv.col_status')}</th></tr></thead>
                  <tbody>
                    {rows.map((r) => (
                      <tr key={r.id}>
                        <td>{r.period_code}</td>
                        <td className="nowrap">{money(r.amount)}</td>
                        <td>{t(`myadv.channel_${r.channel}`)}</td>
                        <td>{t(`myadv.status_${r.status}`)}{r.payout && <div className="sub2">{t(`myadv.payout_${r.payout.status}`)}</div>}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        )}
      </main>
      {toastNode}
    </>
  )
}
