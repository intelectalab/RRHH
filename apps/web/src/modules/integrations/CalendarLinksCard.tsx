'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { StatusBadge } from '@/ui/components/Status'

type Link = { id: string; integration_id: string; integration_name: string | null; account_email: string | null; block_absences: boolean; sync_meetings: boolean; status: string }
type Available = { id: string; name: string; connector_name: string }

/** INT-6 · Calendario corporativo propio: sincronización opcional por usuario sobre una integración de la organización. */
export function CalendarLinksCard() {
  const { t } = useT()
  const [links, setLinks] = useState<Link[]>([])
  const [available, setAvailable] = useState<Available[]>([])
  const [form, setForm] = useState({ account_email: '', block_absences: true, sync_meetings: true })
  const [msg, setMsg] = useState<{ tone: 'ok' | 'error'; text: string } | null>(null)
  const load = useCallback(async () => {
    try {
      const r = await api.get<{ data: Link[]; meta: { available: Available[] } }>('/me/calendar-links')
      setLinks(r.data)
      setAvailable(r.meta.available)
    } catch (e) { setMsg({ tone: 'error', text: e instanceof Error ? e.message : t('intg.error') }) }
  }, [t])
  useEffect(() => { void load() }, [load])
  const run = async (fn: () => Promise<unknown>, ok: string) => {
    try { await fn(); setMsg({ tone: 'ok', text: t(ok) }); await load() } catch (e) { setMsg({ tone: 'error', text: e instanceof Error ? e.message : t('intg.error') }) }
  }

  return (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
      <h2>{t('intg.cal_title')}</h2>
      <p className="muted">{t('intg.cal_sub')}</p>
      {msg && <Notice tone={msg.tone} onDismiss={() => setMsg(null)}>{msg.text}</Notice>}
      {links.map((l) => (
        <div key={l.id} style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
          <span>{l.integration_name}{l.account_email ? ` · ${l.account_email}` : ''}</span>
          <StatusBadge tone={l.status === 'active' ? 'ok' : 'gr'}>{l.status === 'active' ? t('intg.cal_active') : t('intg.cal_inactive')}</StatusBadge>
          {l.status === 'active' && <button type="button" className="btn btn-tertiary btn-sm" onClick={() => void run(() => api.post(`/me/calendar-links/${l.id}/revoke`, {}), 'intg.cal_revoked')}>{t('intg.cal_revoke')}</button>}
        </div>
      ))}
      {available.length === 0 ? <p className="sub2">{t('intg.cal_none')}</p> : (
        <>
          <div><label className="form-label" htmlFor="cal-email">{t('intg.cal_account')}</label>
            <input id="cal-email" type="email" className="form-control" value={form.account_email} onChange={(e) => setForm({ ...form, account_email: e.target.value })} /></div>
          <label><input type="checkbox" checked={form.block_absences} onChange={(e) => setForm({ ...form, block_absences: e.target.checked })} /> {t('intg.cal_block')}</label>
          <label><input type="checkbox" checked={form.sync_meetings} onChange={(e) => setForm({ ...form, sync_meetings: e.target.checked })} /> {t('intg.cal_meetings')}</label>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>{available.map((a) => (
            <button key={a.id} type="button" className="btn btn-secondary" onClick={() => void run(() => api.post('/me/calendar-links', { integration_id: a.id, account_email: form.account_email || null,
              block_absences: form.block_absences, sync_meetings: form.sync_meetings }), 'intg.cal_connected')}>{t('intg.cal_connect')} · {a.name}</button>
          ))}</div>
        </>
      )}
    </section>
  )
}
