'use client'

import { useCallback, useEffect, useState } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { useDragMove } from '@/ui/useDragMove'
import { LineChart } from '@/ui/components/Charts'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { FiltersBar, MetricValueView } from './AnalyticsParts'
import { filtersQuery, formatMetric, moveWidget, reflow, resizeWidget, sortWidgets, trendSeries, type Filters, type Metric, type MetricValue, type Widget } from './analytics'
import { analyticsTabs } from './tabs'

type WidgetData = { metric?: Metric; value?: MetricValue; previous_value?: MetricValue; suppressed?: boolean; trend?: Array<{ month: string; value: MetricValue }>; name?: string; columns?: Array<{ key: string; label: string }>; rows?: Array<Record<string, unknown>> } | null
type RenderedWidget = Widget & { data: WidgetData }
type Dashboard = { id: string | null; name: string; role_code: string | null; is_default: boolean; is_shared: boolean; can_edit: boolean; widgets: RenderedWidget[]; omitted_widgets?: number }
type Template = { code: string; name: string; metrics: string[] }
type Summary = { id: string; name: string; is_default: boolean; is_shared: boolean; can_edit: boolean; owner_name: string | null }

/**
 * ANA-5 · Tableros: el tablero por defecto (propio, de su rol o la plantilla de su rol), los tableros propios y los
 * compartidos. Al editar, cada widget se arrastra a otra posición y se redimensiona; solo se ofrecen los indicadores
 * que el usuario puede ver (un widget sensible exige su permiso, y el servidor lo vuelve a validar).
 */
export function DashboardsScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node } = useToast()
  const [filters, setFilters] = useState<Filters>({})
  const [list, setList] = useState<Summary[]>([])
  const [selected, setSelected] = useState<string | null>(null)
  const [board, setBoard] = useState<Dashboard | null>(null)
  const [failed, setFailed] = useState(false)
  const [editing, setEditing] = useState<{ id: string | null; name: string; is_shared: boolean; is_default: boolean; widgets: Widget[] } | null>(null)
  const [catalog, setCatalog] = useState<Metric[]>([])
  const [templates, setTemplates] = useState<Template[]>([])
  const [errors, setErrors] = useState<Record<string, string>>({})

  const loadList = useCallback(() => {
    void api.get<{ data: Summary[] }>('/dashboards').then((r) => setList(r.data)).catch(loadFailed(() => setList([])))
  }, [])
  const loadBoard = useCallback(() => {
    setFailed(false)
    const path = selected === null ? '/analytics/default-dashboard' : `/dashboards/${selected}/render`
    void api.get<{ data: Dashboard }>(`${path}${filtersQuery(filters)}`).then((r) => setBoard(r.data)).catch(() => setFailed(true))
  }, [selected, filters])

  useEffect(() => { loadList() }, [loadList])
  useEffect(() => { loadBoard() }, [loadBoard])
  useEffect(() => {
    void api.get<{ data: Metric[] }>('/analytics/metrics').then((r) => setCatalog(r.data)).catch(loadFailed(() => setCatalog([])))
    void api.get<{ data: Template[] }>('/analytics/dashboard-templates').then((r) => setTemplates(r.data)).catch(loadFailed(() => setTemplates([])))
  }, [])

  const drag = useDragMove<number>((from, target) => {
    if (!editing) return
    setEditing({ ...editing, widgets: moveWidget(editing.widgets, from, Number(target)) })
  })

  function startNew(template?: Template) {
    const widgets = (template?.metrics ?? []).map((code) => ({ kind: 'kpi', title: catalog.find((m) => m.code === code)?.name ?? code, metric_code: code, report_definition_id: null, grid_position: { x: 0, y: 0, w: 4, h: 2 } }))
    setErrors({})
    setEditing({ id: null, name: template?.name ?? '', is_shared: false, is_default: false, widgets: reflow(widgets) })
  }

  function startEdit() {
    if (!board || !board.id) return
    setErrors({})
    setEditing({ id: board.id, name: board.name, is_shared: board.is_shared, is_default: board.is_default, widgets: sortWidgets(board.widgets.map(({ data: _d, ...w }) => w)) })
  }

  async function save() {
    if (!editing) return
    const body = { name: editing.name, is_shared: editing.is_shared, is_default: editing.is_default,
      widgets: editing.widgets.map((w) => ({ kind: w.kind, title: w.title, metric_code: w.metric_code, report_definition_id: w.report_definition_id, grid_position: w.grid_position })) }
    try {
      const r = editing.id === null
        ? await api.post<{ data: { id: string } }>('/dashboards', body)
        : await api.request<{ data: { id: string } }>(`/dashboards/${editing.id}`, 'PATCH', body)
      setEditing(null)
      setSelected(r.data.id)
      loadList()
      toast(t('analytics.dashboard_saved'))
    } catch (e) {
      const f = formErrors(e, t)
      setErrors(f.fields)
      if (f.general) toast(f.general, 'error')
    }
  }

  async function remove(id: string) {
    try {
      await api.request(`/dashboards/${id}`, 'DELETE')
      setSelected(null)
      loadList()
    } catch (e) {
      toast(e instanceof ApiRequestError ? e.message : t('common.load_error'), 'error')
    }
  }

  const widgetBody = (w: RenderedWidget) => {
    const d = w.data
    if (!d) return null
    if (d.metric) {
      if (w.kind === 'chart' && d.trend) {
        const s = trendSeries(d.trend)
        return <LineChart title={w.title} categories={s.categories} series={[{ name: w.title, values: s.values }]} labels={{ category: t('analytics.month'), showTable: t('ui.chart_show_table'), hideTable: t('ui.chart_hide_table') }} />
      }
      return (
        <>
          <MetricValueView value={d.value} unit={d.metric.unit} suppressed={!!d.suppressed} />
          <div className="sub">{t('analytics.previous', { value: formatMetric(d.previous_value, d.metric.unit, locale, t) })}</div>
        </>
      )
    }
    return (
      <div className="tabla-wrap">
        <table className="table">
          <thead><tr>{(d.columns ?? []).map((c) => <th key={c.key}>{c.label}</th>)}</tr></thead>
          <tbody>{(d.rows ?? []).map((r, i) => <tr key={i}>{(d.columns ?? []).map((c) => <td key={c.key}>{String(r[c.key] ?? '—')}</td>)}</tr>)}</tbody>
        </table>
      </div>
    )
  }

  return (
    <>
      <PageHeader title={t('analytics.dashboards_title')} sub={t('analytics.dashboards_sub')} tabs={analyticsTabs(t, '/analitica/tableros', can)}
        actions={can('analytics.dashboards.create') ? <button type="button" className="btn btn-pri btn-sm" onClick={() => startNew()}>{t('analytics.dashboard_new')}</button> : undefined} />
      <main className="main" id="contenido" tabIndex={-1}>
        {node}
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginBottom: 12 }}>
          <button type="button" className={`btn btn-sm ${selected === null ? 'btn-sec' : 'btn-ter'}`} onClick={() => setSelected(null)}>{t('analytics.dashboard_default')}</button>
          {list.map((d) => (
            <button key={d.id} type="button" className={`btn btn-sm ${selected === d.id ? 'btn-sec' : 'btn-ter'}`} onClick={() => setSelected(d.id)}>
              {d.name}{d.is_shared ? ` · ${t('analytics.shared')}` : ''}
            </button>
          ))}
        </div>
        <FiltersBar value={filters} onChange={setFilters} withViews={false} />
        {failed && <ErrorState text={t('common.load_error')} retryLabel={t('common.retry')} onRetry={loadBoard} />}
        {board && (
          <section aria-label={board.name}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', margin: '12px 0' }}>
              <h2 className="h3">{board.name}</h2>
              {board.id && board.can_edit && (
                <div style={{ display: 'flex', gap: 8 }}>
                  {can('analytics.dashboards.update') && <button type="button" className="btn btn-sec btn-sm" onClick={startEdit}>{t('common.edit')}</button>}
                  {can('analytics.dashboards.delete') && <button type="button" className="btn btn-ter btn-sm" onClick={() => board.id && void remove(board.id)}>{t('common.delete')}</button>}
                </div>
              )}
            </div>
            {(board.omitted_widgets ?? 0) > 0 && <p className="sub" role="status">{t('analytics.widgets_omitted', { n: board.omitted_widgets ?? 0 })}</p>}
            {board.widgets.length === 0 && <EmptyState title={t('analytics.dashboard_empty')} text={t('analytics.dashboard_empty_text')} />}
            <div style={{ display: 'grid', gap: 12, gridTemplateColumns: 'repeat(12, minmax(0, 1fr))' }}>
              {sortWidgets(board.widgets).map((w, i) => (
                <section key={w.id ?? i} className="card" style={{ padding: 16, gridColumn: `span ${Math.min(12, w.grid_position?.w ?? 4)}`, minHeight: (w.grid_position?.h ?? 2) * 70 }} aria-label={w.title}>
                  <div className="sub">{w.title}</div>
                  {widgetBody(w)}
                </section>
              ))}
            </div>
          </section>
        )}

        {editing && (
          <SidePanel title={editing.id === null ? t('analytics.dashboard_new') : t('analytics.dashboard_edit')} onClose={() => setEditing(null)} closeLabel={t('common.close')} wide
            footer={<><button type="button" className="btn btn-ter" onClick={() => setEditing(null)}>{t('common.cancel')}</button><button type="button" className="btn btn-pri" onClick={() => void save()}>{t('common.save')}</button></>}>
            <label className="campo">
              <span className="lbl">{t('analytics.dashboard_name')}</span>
              <input className="input" value={editing.name} onChange={(e) => setEditing({ ...editing, name: e.target.value })} aria-invalid={!!errors.name} />
              {errors.name && <span className="err">{errors.name}</span>}
            </label>
            {editing.id === null && templates.length > 0 && (
              <label className="campo">
                <span className="lbl">{t('analytics.template')}</span>
                <select className="input" value="" onChange={(e) => { const tpl = templates.find((x) => x.code === e.target.value); if (tpl) startNew(tpl) }}>
                  <option value="">{t('analytics.template_pick')}</option>
                  {templates.map((x) => <option key={x.code} value={x.code}>{x.name}</option>)}
                </select>
              </label>
            )}
            <label className="check"><input type="checkbox" checked={editing.is_shared} onChange={(e) => setEditing({ ...editing, is_shared: e.target.checked })} /> {t('analytics.dashboard_shared')}</label>
            <label className="check"><input type="checkbox" checked={editing.is_default} onChange={(e) => setEditing({ ...editing, is_default: e.target.checked })} /> {t('analytics.dashboard_is_default')}</label>
            <p className="sub">{t('analytics.drag_hint')}</p>
            {errors.widgets && <p className="err" role="alert">{errors.widgets}</p>}
            <div style={{ display: 'grid', gap: 8, gridTemplateColumns: 'repeat(12, minmax(0, 1fr))' }}>
              {editing.widgets.map((w, i) => (
                <div key={`${w.metric_code}-${i}`} data-drop={String(i)} className="card" onPointerDown={drag.onPointerDown(i)}
                  style={{ padding: 8, gridColumn: `span ${w.grid_position?.w ?? 4}`, minHeight: (w.grid_position?.h ?? 2) * 40, cursor: 'grab', outline: drag.over === String(i) ? '2px dashed var(--accent)' : undefined, touchAction: 'none' }}>
                  <div style={{ display: 'flex', justifyContent: 'space-between', gap: 4 }}>
                    <strong className="sub">{w.title}</strong>
                    <button type="button" className="btn btn-ter btn-sm" aria-label={t('analytics.widget_remove', { name: w.title })} onClick={() => setEditing({ ...editing, widgets: reflow(editing.widgets.filter((_, j) => j !== i)) })}>×</button>
                  </div>
                  <select className="input" aria-label={t('analytics.widget_kind')} value={w.kind} onChange={(e) => setEditing({ ...editing, widgets: editing.widgets.map((x, j) => (j === i ? { ...x, kind: e.target.value } : x)) })}>
                    <option value="kpi">{t('analytics.kind_kpi')}</option>
                    <option value="chart">{t('analytics.kind_chart')}</option>
                  </select>
                  <div style={{ display: 'flex', gap: 4, flexWrap: 'wrap', marginTop: 4 }}>
                    <button type="button" className="btn btn-ter btn-sm" aria-label={t('analytics.widget_narrower')} onClick={() => setEditing({ ...editing, widgets: resizeWidget(editing.widgets, i, -1, 0) })}>←</button>
                    <button type="button" className="btn btn-ter btn-sm" aria-label={t('analytics.widget_wider')} onClick={() => setEditing({ ...editing, widgets: resizeWidget(editing.widgets, i, 1, 0) })}>→</button>
                    <button type="button" className="btn btn-ter btn-sm" aria-label={t('analytics.widget_shorter')} onClick={() => setEditing({ ...editing, widgets: resizeWidget(editing.widgets, i, 0, -1) })}>-</button>
                    <button type="button" className="btn btn-ter btn-sm" aria-label={t('analytics.widget_taller')} onClick={() => setEditing({ ...editing, widgets: resizeWidget(editing.widgets, i, 0, 1) })}>+</button>
                  </div>
                </div>
              ))}
            </div>
            <label className="campo">
              <span className="lbl">{t('analytics.widget_add')}</span>
              <select className="input" value="" onChange={(e) => {
                const m = catalog.find((x) => x.code === e.target.value)
                if (m) setEditing({ ...editing, widgets: reflow([...editing.widgets, { kind: 'kpi', title: m.name, metric_code: m.code, report_definition_id: null, grid_position: { x: 0, y: 0, w: 4, h: 2 } }]) })
              }}>
                <option value="">{t('analytics.widget_pick')}</option>
                {catalog.map((m) => <option key={m.code} value={m.code}>{m.name}</option>)}
              </select>
            </label>
          </SidePanel>
        )}
      </main>
    </>
  )
}
