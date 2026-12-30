'use client'

import { useCallback, useEffect, useState } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { useDateTime } from '@/modules/session/useDateTime'
import { BarChart, LineChart } from '@/ui/components/Charts'
import { PageHeader } from '@/ui/components/PageHeader'
import { ErrorState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { DrillDownPanel, FiltersBar, MetricValueView } from './AnalyticsParts'
import { cleanFilters, deltaView, filtersQuery, formatMetric, trendSeries, type Filters, type LoadRun, type Metric, type MetricResult, type Period } from './analytics'
import { analyticsTabs } from './tabs'

type Executive = { period: Period; previous_period: Period; minimum_group: number; kpis: MetricResult[]; load: LoadRun | null }
type QueryResult = { metrics: MetricResult[]; group_by: string | null; minimum_group: number }

/**
 * ANA-3 · ANA-4 · Analítica: tablero ejecutivo con tendencia y comparación con el periodo anterior, comparación
 * entre segmentos y desglose hasta el listado que explica cada indicador (según permiso). Todo se calcula en la API
 * sobre la capa analítica; aquí solo se muestra.
 */
export function AnalyticsScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const dateTime = useDateTime()
  const { toast, node } = useToast()
  const [filters, setFilters] = useState<Filters>({})
  const [data, setData] = useState<Executive | null>(null)
  const [failed, setFailed] = useState(false)
  const [drill, setDrill] = useState<{ metric: Metric; segment: { group_by: string; key: string | null } | null } | null>(null)
  const [catalog, setCatalog] = useState<Metric[]>([])
  const [compareMetric, setCompareMetric] = useState('headcount')
  const [groupBy, setGroupBy] = useState('org_unit')
  const [compare, setCompare] = useState<QueryResult | null>(null)
  const [refreshing, setRefreshing] = useState(false)
  const canDrill = can('analytics.metrics.drill_down')

  const load = useCallback(() => {
    setFailed(false)
    void api.get<{ data: Executive }>(`/analytics/executive${filtersQuery(filters)}`).then((r) => setData(r.data)).catch((e) => {
      setFailed(true)
      if (e instanceof ApiRequestError && e.status === 422) toast(e.message, 'error')
    })
  }, [filters, toast])

  useEffect(() => { load() }, [load])
  useEffect(() => { void api.get<{ data: Metric[] }>('/analytics/metrics').then((r) => setCatalog(r.data)).catch(loadFailed(() => setCatalog([]))) }, [])

  async function runCompare() {
    try {
      setCompare((await api.post<{ data: QueryResult }>('/analytics/query', { metrics: [compareMetric], group_by: groupBy, ...cleanFilters(filters) })).data)
    } catch (e) {
      toast(e instanceof ApiRequestError ? e.message : t('common.load_error'), 'error')
    }
  }

  async function refresh() {
    setRefreshing(true)
    try {
      await api.post('/analytics/refresh')
      toast(t('analytics.refreshed'))
      load()
    } catch (e) {
      toast(e instanceof ApiRequestError ? e.message : t('common.load_error'), 'error')
    } finally {
      setRefreshing(false)
    }
  }

  const chartLabels = { category: t('analytics.month'), showTable: t('ui.chart_show_table'), hideTable: t('ui.chart_hide_table') }
  const segments = compare?.metrics[0]?.segments ?? []
  const compareUnit = compare?.metrics[0]?.unit ?? 'count'

  return (
    <>
      <PageHeader title={t('analytics.title')} sub={t('analytics.sub')} tabs={analyticsTabs(t, '/analitica', can)}
        actions={can('analytics.dashboards.update') ? <button type="button" className="btn btn-sec btn-sm" disabled={refreshing} onClick={() => void refresh()}>{t('analytics.refresh')}</button> : undefined} />
      <main className="main" id="contenido" tabIndex={-1}>
        {node}
        <FiltersBar value={filters} onChange={setFilters} />
        {failed && <ErrorState text={t('common.load_error')} retryLabel={t('common.retry')} onRetry={load} />}
        {data && (
          <>
            <p className="sub" role="status">
              {t('analytics.period_label', { from: data.period.from, to: data.period.to, prevFrom: data.previous_period.from, prevTo: data.previous_period.to })}
              {data.load ? ` · ${t('analytics.load_label', { at: data.load.finished_at ? dateTime(data.load.finished_at) : '—', status: t(`analytics.load_${data.load.status}`) })}` : ''}
            </p>
            <div style={{ display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fill, minmax(240px, 1fr))' }}>
              {data.kpis.map((k) => {
                const d = deltaView(k.delta, k.code, locale)
                return (
                  <section key={k.code} className="card" style={{ padding: 16 }} aria-label={k.name}>
                    <div className="sub" title={k.formula}>{k.name}</div>
                    <MetricValueView value={k.value} unit={k.unit} suppressed={k.suppressed} minimum={data.minimum_group} />
                    <div className="sub">
                      {t('analytics.previous', { value: formatMetric(k.previous_value, k.unit, locale, t) })}
                      {d && <span className={`st ${d.tone} ml-1`}>{d.text}</span>}
                    </div>
                    {k.trend && (() => {
                      const s = trendSeries(k.trend)
                      return <LineChart title={t('analytics.trend', { metric: k.name })} categories={s.categories} series={[{ name: k.name, values: s.values }]} labels={chartLabels} />
                    })()}
                    {canDrill && k.drill_down && (
                      <button type="button" className="btn btn-ter btn-sm" onClick={() => setDrill({ metric: k, segment: null })}>{t('analytics.drill')}</button>
                    )}
                  </section>
                )
              })}
            </div>
          </>
        )}

        <section className="card" style={{ padding: 16, marginTop: 16 }} aria-label={t('analytics.compare_title')}>
          <h2 className="h3">{t('analytics.compare_title')}</h2>
          <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'end' }}>
            <label className="campo">
              <span className="lbl">{t('analytics.metric')}</span>
              <select className="input" value={compareMetric} onChange={(e) => setCompareMetric(e.target.value)}>
                {catalog.map((m) => <option key={m.code} value={m.code}>{m.name}</option>)}
              </select>
            </label>
            <label className="campo">
              <span className="lbl">{t('analytics.group_by')}</span>
              <select className="input" value={groupBy} onChange={(e) => setGroupBy(e.target.value)}>
                {['legal_entity', 'site', 'org_unit', 'job_profile'].map((g) => <option key={g} value={g}>{t(`analytics.group_${g}`)}</option>)}
              </select>
            </label>
            <button type="button" className="btn btn-pri btn-sm" onClick={() => void runCompare()}>{t('analytics.compare_run')}</button>
          </div>
          {compare && segments.length > 0 && (
            <>
              {segments.some((s) => typeof s.value === 'number') && (
                <BarChart title={compare.metrics[0]?.name ?? ''} categories={segments.map((s) => s.label)} series={[{ name: compare.metrics[0]?.name ?? '', values: segments.map((s) => (typeof s.value === 'number' ? s.value : 0)) }]}
                  labels={{ category: t(`analytics.group_${groupBy}`), showTable: t('ui.chart_show_table'), hideTable: t('ui.chart_hide_table') }} />
              )}
              <div className="tabla-wrap">
                <table className="table">
                  <thead><tr><th>{t(`analytics.group_${groupBy}`)}</th><th>{t('analytics.value')}</th><th>{t('analytics.population')}</th><th /></tr></thead>
                  <tbody>
                    {segments.map((s) => (
                      <tr key={s.key ?? s.label}>
                        <td>{s.label}</td>
                        <td><MetricValueView value={s.value} unit={compareUnit} suppressed={s.suppressed} minimum={compare.minimum_group} /></td>
                        <td>{s.population ?? '—'}</td>
                        <td>
                          {canDrill && compare.metrics[0]?.drill_down && s.key && (
                            <button type="button" className="btn btn-ter btn-sm" onClick={() => compare.metrics[0] && setDrill({ metric: compare.metrics[0], segment: { group_by: groupBy, key: s.key } })}>{t('analytics.drill')}</button>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </>
          )}
        </section>
        {drill && <DrillDownPanel metric={drill.metric} filters={filters} segment={drill.segment} onClose={() => setDrill(null)} />}
      </main>
    </>
  )
}
