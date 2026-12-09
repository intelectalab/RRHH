'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Card } from '@/ui/components/Card'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { ObjectiveDetail, ProgressBar } from './ObjectiveDetail'
import { OBJECTIVE_TONE, type Objective } from './types'

/**
 * OKR-4 · Portal → Mis objetivos: los objetivos propios de los ciclos abiertos con su avance, los que están sin
 * actualizar y el registro rápido de avance desde el teléfono.
 */
export function MyObjectivesScreen() {
  const { t, locale } = useT()
  const [rows, setRows] = useState<Objective[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [detail, setDetail] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: Objective[] }>('/me/objectives')).data)
      setFailed(false)
    } catch { setFailed(true) }
  }, [])

  useEffect(() => { void load() }, [load])

  return (
    <>
      <PageHeader title={t('okr.my_title')} sub={t('okr.my_sub')} />
      <main className="main portal-main" id="contenido" tabIndex={-1}>
        {failed ? <ErrorState text={t('common.load_error')} retryLabel={t('common.retry')} onRetry={() => void load()} />
          : rows === null ? null
          : rows.length === 0 ? <EmptyState title={t('okr.my_empty_title')} text={t('okr.my_empty_text')} />
          : (
            <div className="portal-cards">
              {rows.map((g) => (
                <Card key={g.id} title={g.title} actions={<button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(g.id)}>{g.allowed_actions.includes('check-in') ? t('okr.update_progress') : t('portal.see_more')}</button>}>
                  <p className="portal-big"><b>{formatNumber(locale, g.progress_pct)} %</b><span>{g.cycle_name}</span></p>
                  <ProgressBar pct={g.progress_pct} label={g.title} />
                  <ul className="portal-list">
                    <li><StatusBadge tone={OBJECTIVE_TONE[g.status]}>{t(`okr.status_${g.status}`)}</StatusBadge>{g.stale && <> <StatusBadge tone="wa">{t('okr.stale')}</StatusBadge></>}</li>
                    {g.parent_title && <li className="sub2">{t('okr.contributes_to', { title: g.parent_title })}</li>}
                    <li className="sub2">{g.last_checkin_on ? t('okr.last_update_on', { date: formatDate(locale, g.last_checkin_on) }) : t('okr.never_updated')}</li>
                  </ul>
                </Card>
              ))}
            </div>
          )}
        {detail && <ObjectiveDetail id={detail} onClose={() => setDetail(null)} onChanged={() => void load()} />}
      </main>
    </>
  )
}
