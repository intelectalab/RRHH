'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import type { ProfileTabContext } from '@/modules/people/profile/types'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import type { Recognition } from './types'

/** Ficha → Reconocimientos (REC-2): recibidos y dados; se conservan aunque la persona haya cesado (RN-REC-05). */
export function RecognitionsTab({ header, toast }: ProfileTabContext) {
  const { t, locale } = useT()
  const [data, setData] = useState<{ received: Recognition[]; given: Recognition[] } | null>(null)

  const load = useCallback(async () => {
    try { setData((await api.get<{ data: { received: Recognition[]; given: Recognition[] } }>(`/employments/${header.id}/recognitions`)).data) } catch (e) { toast(e instanceof Error ? e.message : t('rec.error'), 'error') }
  }, [header.id, toast, t])
  useEffect(() => { void load() }, [load])

  const list = (rows: Recognition[], who: (r: Recognition) => string) => rows.length === 0 ? <p className="sub2">{t('rec.none')}</p> : (
    <table className="table">
      <thead><tr><th>{t('rec.date')}</th><th>{t('rec.person')}</th><th>{t('rec.value')}</th><th>{t('rec.message')}</th></tr></thead>
      <tbody>
        {rows.map((r) => (
          <tr key={r.id}>
            <td>{formatDate(locale, r.created_at.slice(0, 10))}</td>
            <td>{who(r)}</td>
            <td>{r.company_value?.name}{r.badge && <div className="sub2">{r.badge.name}</div>}</td>
            <td>{r.message}{r.status === 'hidden' && <div><StatusBadge tone="gr">{t('rec.hidden')}</StatusBadge></div>}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )

  if (!data) return null
  if (data.received.length === 0 && data.given.length === 0) return <EmptyState title={t('rec.empty_title')} text={t('rec.empty_text')} />

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <h2>{t('rec.received')}</h2>
      {list(data.received, (r) => r.giver_name ?? '—')}
      <h2>{t('rec.given_list')}</h2>
      {list(data.given, (r) => r.recipients.map((p) => p.name).join(', '))}
    </div>
  )
}
