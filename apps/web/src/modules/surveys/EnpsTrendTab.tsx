'use client'

import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { EmptyState } from '@/ui/components/States'
import { SURVEY_KINDS, type TrendPoint } from './types'

/** ENC-5 · Tendencia del eNPS entre mediciones cerradas; la API calcula cada puntaje y su cambio. */
export function EnpsTrendTab({ onError }: { onError: (e: unknown) => void }) {
  const { t, locale } = useT()
  const [kind, setKind] = useState('')
  const [points, setPoints] = useState<TrendPoint[]>([])

  useEffect(() => {
    api.get<{ data: { points: TrendPoint[] } }>(`/enps-trend${kind ? `?kind=${kind}` : ''}`).then((r) => setPoints(r.data.points)).catch(onError)
  }, [kind, onError])

  const n = (v: string | null) => (v === null ? '—' : formatNumber(locale, v))

  return (
    <div style={{ display: 'grid', gap: 12 }}>
      <div><label className="form-label" htmlFor="enc-t-kind">{t('enc.kind')}</label>
        <select id="enc-t-kind" className="form-control" value={kind} onChange={(e) => setKind(e.target.value)}>
          <option value="">{t('enc.all')}</option>
          {SURVEY_KINDS.map((k) => <option key={k} value={k}>{t(`enc.kind_${k}`)}</option>)}
        </select></div>
      {points.length === 0 ? <EmptyState title={t('enc.trend_empty_title')} text={t('enc.trend_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('enc.survey')}</th><th>{t('enc.closed_on')}</th><th>{t('enc.enps')}</th><th>{t('enc.delta')}</th><th>{t('enc.responses')}</th></tr></thead>
          <tbody>
            {points.map((p) => (
              <tr key={p.survey_id}>
                <td>{p.title}</td>
                <td>{p.closed_at ? formatDate(locale, p.closed_at) : '—'}</td>
                <td>{p.insufficient ? t('enc.insufficient') : n(p.score)}</td>
                <td>{n(p.change)}</td>
                <td>{p.responses ?? '—'}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  )
}
