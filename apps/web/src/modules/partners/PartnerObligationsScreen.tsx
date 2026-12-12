'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'

type Item = { tenant_id: string; tenant_name: string; tenant_slug: string; kind: 'obligation' | 'filing'; id: string; name: string; due_on: string | null; status: string; link: string }

/**
 * EST-4 · Vencimientos de todos los clientes ordenados por el más próximo: obligaciones de cumplimiento en riesgo y
 * declaraciones sin presentar. Cada fila abre la obligación en la organización del cliente (entrando antes al cliente).
 */
export function PartnerObligationsScreen() {
  const { t, locale } = useT()
  const [items, setItems] = useState<Item[] | null>(null)
  const [failed, setFailed] = useState(false)

  const load = useCallback(() => {
    setFailed(false)
    api.get<{ data: Item[] }>('/partner/obligations').then((r) => setItems(r.data)).catch(() => setFailed(true))
  }, [])
  useEffect(load, [load])

  const today = new Date().toISOString().slice(0, 10)

  return (
    <>
      <PageHeader title={t('partner.obl_title')} sub={t('partner.obl_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {failed && <ErrorState text={t('common.error')} retryLabel={t('common.retry')} onRetry={load} />}
        {items && items.length === 0 && <EmptyState title={t('partner.obl_empty_title')} text={t('partner.obl_empty')} />}
        {items && items.length > 0 && (
          <div className="table-responsive card">
            <table className="table mb-0">
              <thead>
                <tr>
                  <th scope="col">{t('partner.col_deadline')}</th>
                  <th scope="col">{t('partner.col_client')}</th>
                  <th scope="col">{t('partner.col_obligation')}</th>
                  <th scope="col">{t('partner.col_status')}</th>
                </tr>
              </thead>
              <tbody>
                {items.map((i) => (
                  <tr key={`${i.tenant_id}-${i.id}`}>
                    <td>{i.due_on ? <StatusBadge tone={i.due_on < today ? 'er' : 'gr'}>{formatDate(locale, i.due_on)}</StatusBadge> : '—'}</td>
                    <td>{i.tenant_name}</td>
                    <td><a href={`${window.location.protocol}//${i.tenant_slug}.${window.location.host.split('.').slice(1).join('.')}${i.link}`} target="_blank" rel="noopener noreferrer">{i.name}</a> <span className="small text-secondary">· {t(`partner.kind_${i.kind}`)}</span></td>
                    <td>{t(`partner.ost_${i.status}`)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </main>
    </>
  )
}
