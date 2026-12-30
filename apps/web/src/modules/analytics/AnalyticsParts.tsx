'use client'

import { numberLocale } from '@/lib/format'
import { loadFailed } from '@/lib/loadErrors'
import { useCallback, useEffect, useState } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { useT } from '@/lib/useT'
import { DonutChart } from '@/ui/components/Charts'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { cleanFilters, formatMetric, type DistributionBucket, type FilterOptions, type Filters, type Metric, type MetricValue, type SalaryBucket, type SavedView } from './analytics'

/**
 * ANA-4 · Barra de filtros común a la analítica y a los tableros: periodo por meses, empresa, sede, unidad (con sus
 * descendientes), puesto y jefe (con subordinados indirectos). Las opciones vienen del alcance del usuario. Las
 * combinaciones se guardan como vistas.
 */
export function FiltersBar({ value, onChange, withViews = true }: { value: Filters; onChange: (f: Filters) => void; withViews?: boolean }) {
  const { t } = useT()
  const [options, setOptions] = useState<FilterOptions | null>(null)
  const [views, setViews] = useState<SavedView[]>([])
  const [draft, setDraft] = useState<Filters>(value)
  const [viewName, setViewName] = useState('')
  const [message, setMessage] = useState<string | null>(null)

  const loadViews = useCallback(() => {
    if (withViews) void api.get<{ data: SavedView[] }>('/analytics/views').then((r) => setViews(r.data)).catch(loadFailed(() => setViews([])))
  }, [withViews])

  useEffect(() => {
    void api.get<{ data: FilterOptions }>('/analytics/filters').then((r) => setOptions(r.data)).catch(loadFailed(() => setOptions(null)))
    loadViews()
  }, [loadViews])
  useEffect(() => setDraft(value), [value])

  const set = (k: keyof Filters, v: string) => setDraft((d) => ({ ...d, [k]: v || undefined }))
  const select = (k: keyof Filters, label: string, items: Array<{ id: string; name: string }>) => (
    <label className="campo">
      <span className="lbl">{label}</span>
      <select className="input" value={draft[k] ?? ''} onChange={(e) => set(k, e.target.value)}>
        <option value="">{t('analytics.filter_all')}</option>
        {items.map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}
      </select>
    </label>
  )

  async function saveView() {
    setMessage(null)
    try {
      await api.post('/analytics/views', { name: viewName, filters: cleanFilters(draft) })
      setViewName('')
      setMessage(t('analytics.view_saved'))
      loadViews()
    } catch (e) {
      setMessage(e instanceof ApiRequestError ? e.message : t('common.load_error'))
    }
  }

  async function deleteView(id: string) {
    await api.request(`/analytics/views/${id}`, 'DELETE').catch(() => undefined)
    loadViews()
  }

  return (
    <section className="card" aria-label={t('analytics.filters_title')}>
      <form className="grid-filtros" onSubmit={(e) => { e.preventDefault(); onChange(cleanFilters(draft)) }} style={{ display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fill, minmax(170px, 1fr))', padding: 16 }}>
        <label className="campo">
          <span className="lbl">{t('analytics.filter_from')}</span>
          <input className="input" type="month" value={draft.from ?? ''} onChange={(e) => set('from', e.target.value)} />
        </label>
        <label className="campo">
          <span className="lbl">{t('analytics.filter_to')}</span>
          <input className="input" type="month" value={draft.to ?? ''} onChange={(e) => set('to', e.target.value)} />
        </label>
        {options && select('legal_entity_id', t('analytics.filter_legal_entity'), options.legal_entities)}
        {options && select('site_id', t('analytics.filter_site'), options.sites.filter((s) => !draft.legal_entity_id || s.legal_entity_id === draft.legal_entity_id))}
        {options && select('org_unit_id', t('analytics.filter_org_unit'), options.org_units)}
        {options && select('job_profile_id', t('analytics.filter_job_profile'), options.job_profiles)}
        {options && select('manager_employment_id', t('analytics.filter_manager'), options.managers)}
        <div style={{ display: 'flex', gap: 8, alignItems: 'end' }}>
          <button type="submit" className="btn btn-pri btn-sm">{t('analytics.apply')}</button>
          <button type="button" className="btn btn-ter btn-sm" onClick={() => { setDraft({}); onChange({}) }}>{t('analytics.clear')}</button>
        </div>
      </form>
      {withViews && (
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8, alignItems: 'center', padding: '0 16px 16px' }}>
          {views.map((v) => (
            <span key={v.id} className="tag">
              <button type="button" className="btn btn-ter btn-sm" onClick={() => onChange(cleanFilters(v.filters))}>{v.name}</button>
              <button type="button" className="btn btn-ter btn-sm" aria-label={t('analytics.view_delete', { name: v.name })} onClick={() => void deleteView(v.id)}>×</button>
            </span>
          ))}
          <input className="input" style={{ maxWidth: 220 }} placeholder={t('analytics.view_name')} aria-label={t('analytics.view_name')} value={viewName} onChange={(e) => setViewName(e.target.value)} />
          <button type="button" className="btn btn-sec btn-sm" disabled={viewName.trim() === ''} onClick={() => void saveView()}>{t('analytics.view_save')}</button>
          {message && <span className="sub" role="status">{message}</span>}
        </div>
      )}
    </section>
  )
}

/** Valor de un indicador: número, montos por moneda, cuartiles salariales o distribución (con lo oculto por confidencialidad). */
export function MetricValueView({ value, unit, suppressed, minimum }: { value: MetricValue | undefined; unit: string; suppressed: boolean; minimum?: number }) {
  const { t, locale } = useT()
  if (suppressed) return <span className="sub">{t('analytics.suppressed', { n: minimum ?? 0 })}</span>
  if (unit === 'distribution' && Array.isArray(value)) {
    const first = value[0] as SalaryBucket | DistributionBucket | undefined
    if (first && 'median' in first) {
      return (
        <ul className="lista-simple">
          {(value as SalaryBucket[]).map((b) => (
            <li key={b.currency}>{t('analytics.salary_quartiles', { currency: b.currency, p25: b.p25, median: b.median, p75: b.p75, n: b.population })}</li>
          ))}
        </ul>
      )
    }
    const buckets = value as DistributionBucket[]
    const visible = buckets.filter((b) => b.value !== null)
    return (
      <>
        {visible.length > 0 && (
          <DonutChart title={t('analytics.distribution')} slices={visible.map((b) => ({ name: t(`analytics.bucket_${b.key}`), value: b.value ?? 0 }))}
            labels={{ category: t('analytics.bucket'), showTable: t('ui.chart_show_table'), hideTable: t('ui.chart_hide_table') }} />
        )}
        {buckets.some((b) => b.suppressed) && <p className="sub">{t('analytics.bucket_hidden', { n: minimum ?? 0 })}</p>}
      </>
    )
  }
  return <strong className="kpi-valor">{formatMetric(value, unit, locale, t)}</strong>
}

type DrillRow = Record<string, string | number | null>

/** ANA-3 · Listado que explica el indicador (lo arma la API con el alcance del permiso de desglose). */
export function DrillDownPanel({ metric, filters, segment, onClose }: { metric: Metric; filters: Filters; segment?: { group_by: string; key: string | null } | null; onClose: () => void }) {
  const { t, locale } = useT()
  const [rows, setRows] = useState<DrillRow[] | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    const body: Record<string, unknown> = { metric: metric.code, ...cleanFilters(filters) }
    if (segment?.key) {
      body.group_by = segment.group_by
      body.segment = segment.key
    }
    void api.post<{ data: { rows: DrillRow[] } }>('/analytics/drill-down', body)
      .then((r) => setRows(r.data.rows))
      .catch((e) => setError(e instanceof ApiRequestError ? e.message : t('common.load_error')))
  }, [metric.code, filters, segment, t])

  const requisitions = rows !== null && rows.length > 0 && 'job_requisition_id' in (rows[0] ?? {})
  return (
    <SidePanel title={t('analytics.drill_title', { metric: metric.name })} onClose={onClose} closeLabel={t('common.close')} wide>
      <p className="sub">{metric.formula}</p>
      {error && <p className="sub" role="alert">{error}</p>}
      {rows === null && !error && <span className="esq" style={{ width: '60%' }} />}
      {rows && rows.length === 0 && <EmptyState title={t('analytics.drill_empty')} text={t('analytics.drill_empty_text')} />}
      {rows && rows.length > 0 && (
        <div className="tabla-wrap">
          <table className="table">
            <thead>
              {requisitions
                ? <tr><th>{t('analytics.col_requisition')}</th><th>{t('analytics.col_unit')}</th><th>{t('analytics.col_opened')}</th><th>{t('analytics.col_closed')}</th></tr>
                : <tr><th>{t('analytics.col_person')}</th><th>{t('analytics.col_unit')}</th><th>{t('analytics.col_job')}</th><th>{t('analytics.col_date')}</th><th>{t('analytics.col_quantity')}</th></tr>}
            </thead>
            <tbody>
              {rows.map((r, i) => requisitions ? (
                <tr key={i}><td>{`${r.code ?? ''} · ${r.title ?? ''}`}</td><td>{r.org_unit_name ?? '—'}</td><td>{r.opened_on ?? '—'}</td><td>{r.closed_on ?? '—'}</td></tr>
              ) : (
                <tr key={i}>
                  <td>{`${r.employee_code ?? ''} · ${r.employee_name ?? ''}`}</td>
                  <td>{r.org_unit_name ?? '—'}</td>
                  <td>{r.job_profile_name ?? '—'}</td>
                  <td>{r.date ?? '—'}</td>
                  <td>{typeof r.quantity === 'number' ? new Intl.NumberFormat(numberLocale(locale), { maximumFractionDigits: 2 }).format(r.quantity) : '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </SidePanel>
  )
}
