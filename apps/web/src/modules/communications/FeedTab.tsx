'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge, Tag } from '@/ui/components/Status'
import type { Announcement, CompanyEvent } from './types'

/**
 * CIN-1 · CIN-3 · CIN-4 · Novedades: lo publicado para el segmento de la persona (el servidor lo resuelve con sus
 * datos vigentes). Abrir una publicación registra la lectura; un comunicado obligatorio pide confirmar y queda en
 * pendientes hasta hacerlo. Los eventos con inscripción muestran el cupo que calcula la API.
 */
export function FeedTab({ focusId, onError, onDone }: { focusId?: string | null; onError: (e: unknown) => void; onDone: (msg: string) => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [items, setItems] = useState<Announcement[] | null>(null)
  const [pendingOnly, setPendingOnly] = useState(false)
  const [open, setOpen] = useState<string | null>(focusId ?? null)

  const load = useCallback(async () => {
    try {
      const q = pendingOnly ? '?filter[pending]=1' : ''
      setItems((await api.get<{ data: Announcement[] }>(`/me/announcements${q}`)).data)
    } catch (e) { onError(e) }
  }, [pendingOnly, onError])

  useEffect(() => { void load() }, [load])

  const replace = (a: Announcement) => setItems((prev) => (prev ?? []).map((x) => (x.id === a.id ? a : x)))

  const toggle = async (a: Announcement) => {
    if (open === a.id) { setOpen(null); return }
    setOpen(a.id)
    if (a.allowed_actions.includes('read')) {
      try { replace((await api.post<{ data: Announcement }>(`/announcements/${a.id}/read`)).data) } catch (e) { onError(e) }
    }
  }

  const acknowledge = async (a: Announcement) => {
    try {
      replace((await api.post<{ data: Announcement }>(`/announcements/${a.id}/acknowledge`, { via: 'web' })).data)
      onDone(t('cin.ack_done'))
    } catch (e) { onError(e) }
  }

  const registration = async (a: Announcement, ev: CompanyEvent, action: 'register' | 'cancel-registration') => {
    try {
      const r = await api.post<{ data: CompanyEvent }>(`/company-events/${ev.id}/${action}`)
      replace({ ...a, event: r.data })
      onDone(t(action === 'register' ? 'cin.event_registered' : 'cin.event_unregistered'))
    } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 12 }}>
      <label style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
        <input type="checkbox" checked={pendingOnly} onChange={(e) => setPendingOnly(e.target.checked)} />
        {t('cin.feed_pending_only')}
      </label>
      {items !== null && items.length === 0 && <EmptyState title={t(pendingOnly ? 'cin.feed_pending_empty_title' : 'cin.feed_empty_title')} text={t('cin.feed_empty_text')} />}
      {items === null && <div aria-busy="true"><span className="esq" style={{ width: '60%' }} /></div>}
      {(items ?? []).map((a) => (
        <article key={a.id} className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
            <Tag tone={a.kind === 'policy' ? 'pe' : a.kind === 'event' ? 'in' : 'gr'}>{t(`cin.kind_${a.kind}`)}</Tag>
            {a.is_pinned && <Tag tone="oc">{t('cin.pinned')}</Tag>}
            {a.requires_read_confirmation && (a.my_confirmed_at
              ? <StatusBadge tone="ok">{t('cin.ack_confirmed_on', { date: formatDate(locale, a.my_confirmed_at) })}</StatusBadge>
              : <StatusBadge tone="wa">{t('cin.ack_required')}</StatusBadge>)}
            {a.version > 1 && <span className="sub2">{t('cin.version', { n: a.version })}</span>}
          </div>
          <h2 style={{ margin: 0 }}>
            <button type="button" className="link-btn" aria-expanded={open === a.id} onClick={() => void toggle(a)}>{a.title}</button>
          </h2>
          <p className="sub2">{t('cin.published_by', { name: a.author_name ?? t('cin.author_system'), date: formatDate(locale, a.published_at) })}</p>
          {open === a.id && (
            <>
              {a.body && <div style={{ whiteSpace: 'pre-wrap' }}>{a.body}</div>}
              {a.event && (
                <section className="card" style={{ padding: 12, display: 'grid', gap: 4 }} aria-label={t('cin.event')}>
                  <strong>{formatDateTime(locale, a.event.starts_at)}{a.event.ends_at ? ` – ${formatDateTime(locale, a.event.ends_at)}` : ''}</strong>
                  {a.event.location_text && <span>{a.event.location_text}</span>}
                  {a.event.status === 'cancelled' && <StatusBadge tone="er">{t('cin.event_cancelled')}</StatusBadge>}
                  {a.event.registration_required && (
                    <span className="sub2">{a.event.capacity === null ? t('cin.event_registered_count', { n: a.event.registered_count }) : t('cin.event_capacity', { n: a.event.registered_count, max: a.event.capacity })}</span>
                  )}
                  <div style={{ display: 'flex', gap: 8 }}>
                    {a.event.can_register && <button type="button" className="btn btn-primary" onClick={() => void registration(a, a.event as CompanyEvent, 'register')}>{t('cin.event_register')}</button>}
                    {a.event.my_registration_status === 'registered' && a.event.status === 'scheduled' && (
                      <>
                        <StatusBadge tone="ok">{t('cin.event_you_registered')}</StatusBadge>
                        <button type="button" className="btn" onClick={() => void registration(a, a.event as CompanyEvent, 'cancel-registration')}>{t('cin.event_unregister')}</button>
                      </>
                    )}
                  </div>
                </section>
              )}
              {a.allowed_actions.includes('acknowledge') && can('engagement.announcements.acknowledge') && (
                <div><button type="button" className="btn btn-primary" onClick={() => void acknowledge(a)}>{t('cin.ack_button')}</button></div>
              )}
            </>
          )}
        </article>
      ))}
    </div>
  )
}
