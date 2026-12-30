'use client'

import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import type { ProfileTabContext } from '@/modules/people/profile/types'
import { EmptyState } from '@/ui/components/States'

type Row = { participant_id: string; cycle_name: string; kind: string; period_start: string; period_end: string; score: string | null; rating_label: string | null; calibrated: boolean; feedback_held_at: string | null; acknowledged_at: string | null }

/** DES-6 · Pestaña «Desempeño» de la ficha: resultados publicados por campaña. Leerlos queda en el registro de accesos. */
export function PerformanceTab({ header }: ProfileTabContext) {
  const { t, locale } = useT()
  const [rows, setRows] = useState<Row[] | null>(null)
  useEffect(() => {
    void api.get<{ data: Row[] }>(`/employments/${header.id}/performance-results`).then((r) => setRows(r.data)).catch(loadFailed(() => setRows([])))
  }, [header.id])

  if (rows === null) return <span className="esq" style={{ width: 240 }} />
  if (rows.length === 0) return <EmptyState title={t('des.tab_empty_title')} text={t('des.tab_empty_text')} />
  return (
    <div className="tabla-wrap">
      <table className="table">
        <thead><tr><th scope="col">{t('des.cycle')}</th><th scope="col">{t('des.period')}</th><th scope="col">{t('des.score')}</th><th scope="col">{t('des.feedback')}</th><th scope="col">{t('des.acknowledged')}</th></tr></thead>
        <tbody>{rows.map((r) => (
          <tr key={r.participant_id}>
            <td>{r.cycle_name}<div className="sub2">{t(`des.kind_${r.kind}`)}</div></td>
            <td className="nowrap">{formatDate(locale, r.period_start)} – {formatDate(locale, r.period_end)}</td>
            <td>{r.score ?? '—'} {r.rating_label && <span className="st ok">{r.rating_label}</span>}{r.calibrated && <div className="sub2">{t('des.calibrated')}</div>}</td>
            <td>{r.feedback_held_at ? formatDate(locale, r.feedback_held_at) : '—'}</td>
            <td>{r.acknowledged_at ? formatDate(locale, r.acknowledged_at) : '—'}</td>
          </tr>
        ))}</tbody>
      </table>
    </div>
  )
}
