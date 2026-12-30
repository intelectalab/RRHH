'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import type { Comments, EnpsBreakdown, Heatmap, Results } from './types'


/**
 * ENC-4 · ENC-5 · ENC-6 · Resultados de una encuesta cerrada: puntaje por dimensión frente a la medición anterior, mapa
 * de calor por unidad, eNPS por segmento y comentarios. Todo llega ya agregado con el umbral: lo que no lo cumple
 * viene como «insuficiente» y aquí solo se muestra así.
 */
export function SurveyResultsPanel({ id, onError }: { id: string; onError: (e: unknown) => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [filters, setFilters] = useState({ legal_entity_id: '', site_id: '', org_unit_id: '' })
  const [units, setUnits] = useState<Array<{ id: string; name: string }>>([])
  const [results, setResults] = useState<Results | null>(null)
  const [heatmap, setHeatmap] = useState<Heatmap | null>(null)
  const [enps, setEnps] = useState<EnpsBreakdown | null>(null)
  const [by, setBy] = useState('org_unit')
  const [comments, setComments] = useState<Comments | null>(null)

  useEffect(() => {
    api.get<{ data: Array<{ id: string; name: string }> }>('/org-units?per_page=100').then((r) => setUnits(r.data.map((u) => ({ id: u.id, name: u.name })))).catch(loadFailed(() => setUnits([])))
  }, [])

  const load = useCallback(async () => {
    const q = new URLSearchParams(Object.entries(filters).filter(([, v]) => v !== '')).toString()
    try {
      setResults((await api.get<{ data: Results }>(`/surveys/${id}/results${q ? `?${q}` : ''}`)).data)
      const hq = new URLSearchParams(Object.entries(filters).filter(([k, v]) => v !== '' && k !== 'org_unit_id')).toString()
      setHeatmap((await api.get<{ data: Heatmap }>(`/surveys/${id}/heatmap${hq ? `?${hq}` : ''}`)).data)
      setEnps((await api.get<{ data: EnpsBreakdown }>(`/surveys/${id}/enps?by=${by}`)).data)
      if (can('engagement.surveys.comments.view')) setComments((await api.get<{ data: Comments }>(`/surveys/${id}/comments${q ? `?${q}` : ''}`)).data)
    } catch (e) { onError(e) }
  }, [id, filters, by, can, onError])
  useEffect(() => { void load() }, [load])

  const n = (v: string | null) => (v === null ? '—' : formatNumber(locale, v))

  return (
    <div style={{ display: 'grid', gap: 12 }}>
      <h3>{t('enc.results')}</h3>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
        <div><label className="form-label" htmlFor="enc-f-unit">{t('enc.org_unit')}</label>
          <select id="enc-f-unit" className="form-control" value={filters.org_unit_id} onChange={(e) => setFilters({ ...filters, org_unit_id: e.target.value })}>
            <option value="">{t('enc.all_org')}</option>
            {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </select></div>
      </div>
      {results && (results.insufficient ? <Notice tone="warn">{t('enc.insufficient_text', { n: results.threshold })}</Notice> : (
        <>
          <p className="sub2">{t('enc.results_summary', { n: results.responses ?? 0, pct: results.participation, k: results.threshold })}{results.previous ? ` · ${t('enc.compared_with', { title: results.previous.title })}` : ''}</p>
          <table className="table">
            <thead><tr><th>{t('enc.dimension')}</th><th>{t('enc.score')}</th><th>{t('enc.previous')}</th><th>{t('enc.delta')}</th></tr></thead>
            <tbody>
              {results.dimensions.map((d) => (
                <tr key={d.dimension}>
                  <td>{d.name}</td>
                  <td>{d.insufficient ? t('enc.insufficient') : n(d.score)}</td>
                  <td>{n(d.previous_score)}</td>
                  <td>{n(d.delta)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </>
      ))}

      {heatmap && !heatmap.insufficient && (
        <>
          <h3>{t('enc.heatmap')}</h3>
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('enc.org_unit')}</th>{heatmap.dimensions.map((d) => <th key={d.dimension}>{d.name}</th>)}</tr></thead>
              <tbody>
                <tr><td><strong>{t('enc.organization_average')}</strong></td>{heatmap.dimensions.map((d) => <td key={d.dimension}><strong>{n(heatmap.organization[d.dimension] ?? null)}</strong></td>)}</tr>
                {heatmap.rows.map((r) => (
                  <tr key={r.org_unit_id ?? r.name}>
                    <td>{r.name}{r.grouped && <div className="sub2">{t('enc.grouped')}</div>}</td>
                    {r.cells.map((c) => {
                      const delta = c.delta === null ? 0 : Number(c.delta)
                      const tone = c.insufficient ? undefined : delta <= -10 ? 'var(--er-50)' : delta >= 10 ? 'var(--ok-50)' : undefined
                      return <td key={c.dimension} style={{ background: tone }}>{c.insufficient ? <span className="sub2">{t('enc.insufficient')}</span> : <>{n(c.score)} <span className="sub2">({n(c.delta)})</span></>}</td>
                    })}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </>
      )}

      {enps && (
        <>
          <h3>{t('enc.enps')}</h3>
          <div><label className="form-label" htmlFor="enc-by">{t('enc.segment_by')}</label>
            <select id="enc-by" className="form-control" value={by} onChange={(e) => setBy(e.target.value)}>
              {['org_unit', 'site', 'legal_entity', 'tenure_band'].map((b) => <option key={b} value={b}>{t(`enc.by_${b}`)}</option>)}
            </select></div>
          {enps.insufficient || !enps.enps ? <Notice tone="warn">{t('enc.insufficient_text', { n: enps.threshold })}</Notice> : (
            <>
              <p><strong>{n(enps.enps.score)}</strong> · {t('enc.enps_breakdown', { p: enps.enps.promoters_pct, pa: enps.enps.passives_pct, d: enps.enps.detractors_pct, n: enps.enps.responses })}</p>
              <table className="table">
                <thead><tr><th>{t('enc.segment')}</th><th>{t('enc.enps')}</th><th>{t('enc.responses')}</th></tr></thead>
                <tbody>
                  {enps.segments.map((g) => (
                    <tr key={g.segment ?? g.name}><td>{g.name}</td><td>{g.insufficient || !g.enps ? t('enc.insufficient') : n(g.enps.score)}</td><td>{g.enps?.responses ?? '—'}</td></tr>
                  ))}
                </tbody>
              </table>
            </>
          )}
        </>
      )}

      {comments && !comments.insufficient && (
        <>
          <h3>{t('enc.comments')}</h3>
          {comments.questions.map((q) => (
            <div key={q.question_id}>
              <strong>{q.text}</strong>
              {q.insufficient ? <p className="sub2">{t('enc.insufficient_text', { n: comments.threshold })}</p> : <ul>{q.comments.map((c, i) => <li key={i}>{c}</li>)}</ul>}
            </div>
          ))}
        </>
      )}
    </div>
  )
}
