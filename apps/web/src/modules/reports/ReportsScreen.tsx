'use client'

import Link from 'next/link'
import { useCallback, useEffect, useState } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { useT } from '@/lib/useT'
import { analyticsTabs } from '@/modules/analytics/tabs'
import { searchActiveUsers } from '@/modules/identity/peopleSearch'
import { useSession } from '@/modules/session/SessionProvider'
import { useDateTime } from '@/modules/session/useDateTime'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { ReportResult, type RunResult } from './ReportResult'

type Field = { key: string; label: string; type: string; sensitive: boolean; allowed: boolean; custom: boolean }
type Source = { key: string; name: string; fields: Field[] }
type Filter = { field: string; op: string; value: unknown }
type MetricDef = { op: string; field?: string | null }
type Definition = { source: string; fields: string[]; filters: Filter[]; group_by: string[]; metrics: MetricDef[]; visualization: string }
type Share = { id?: string; user_id: string | null; user_name?: string | null; role_id: string | null; role_name?: string | null; can_edit: boolean }
type Schedule = { id: string; frequency: string; run_time: string; weekday: number | null; day_of_month: number | null; timezone: string | null; format: string; channel: string; recipients: { user_ids: string[] }; is_active: boolean; next_run_at: string | null }
type Report = Definition & { id: string; name: string; description: string | null; owner_name: string | null; is_owner: boolean; is_shared: boolean; contains_sensitive: boolean; can_edit: boolean; is_favorite: boolean; shares?: Share[]; schedules?: Schedule[] }
type CatalogItem = { code: string; key: string; name: string; description: string; category: string; parameters: string[]; visualization: string; is_favorite: boolean }
type Catalog = { reports: CatalogItem[]; categories: string[]; favorites: string[] }
type Run = { id: string; name: string; status: string; row_count: number | null; created_at: string | null; report_schedule_id: string | null; executed_as_name: string | null }

const EMPTY: Definition = { source: '', fields: [], filters: [], group_by: [], metrics: [], visualization: 'table' }
const OPS: Record<string, string[]> = {
  text: ['eq', 'neq', 'contains', 'is_null', 'not_null'],
  number: ['eq', 'gt', 'gte', 'lt', 'lte', 'is_null', 'not_null'],
  money: ['eq', 'gt', 'gte', 'lt', 'lte', 'is_null', 'not_null'],
  date: ['eq', 'gt', 'gte', 'lt', 'lte', 'is_null', 'not_null'],
  boolean: ['eq'],
}

/**
 * RPT-1 a RPT-5 · Reportes: centro de reportes predefinidos (buscador, categorías, favoritos y parámetros), mis
 * reportes y los compartidos conmigo, constructor sin consultas (los campos sensibles sin permiso aparecen
 * bloqueados), compartir de solo ejecución, exportación y programación de entregas con enlace.
 */
export function ReportsScreen() {
  const { t } = useT()
  const { can } = useSession()
  const dateTime = useDateTime()
  const { toast, node } = useToast()
  const [tab, setTab] = useState('catalog')
  const [catalog, setCatalog] = useState<Catalog | null>(null)
  const [q, setQ] = useState('')
  const [category, setCategory] = useState('')
  const [reports, setReports] = useState<Report[]>([])
  const [runs, setRuns] = useState<Run[]>([])
  const [sources, setSources] = useState<Source[]>([])
  const [result, setResult] = useState<{ title: string; data: RunResult; exportTarget: { kind: 'predefined'; code: string; params: Record<string, string> } | { kind: 'report'; id: string } | null } | null>(null)
  const [params, setParams] = useState<{ item: CatalogItem; from: string; to: string } | null>(null)
  const [draft, setDraft] = useState<{ id: string | null; name: string; description: string; def: Definition } | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [sharing, setSharing] = useState<{ report: Report; shares: Share[]; person: Person | null; canEdit: boolean } | null>(null)
  const [scheduling, setScheduling] = useState<{ report: Report; frequency: string; run_time: string; weekday: string; day_of_month: string; format: string; channel: string; recipients: Person[]; person: Person | null } | null>(null)

  const loadCatalog = useCallback(() => {
    const p = new URLSearchParams()
    if (q) p.set('q', q)
    if (category) p.set('category', category)
    void api.get<{ data: Catalog }>(`/report-catalog?${p.toString()}`).then((r) => setCatalog(r.data)).catch(loadFailed(() => setCatalog(null)))
  }, [q, category])
  const loadReports = useCallback(() => { void api.get<{ data: Report[] }>('/reports').then((r) => setReports(r.data)).catch(loadFailed(() => setReports([]))) }, [])
  const loadRuns = useCallback(() => { void api.get<{ data: Run[] }>('/report-runs').then((r) => setRuns(r.data)).catch(loadFailed(() => setRuns([]))) }, [])

  useEffect(() => { loadCatalog() }, [loadCatalog])
  useEffect(() => { loadReports(); loadRuns() }, [loadReports, loadRuns])
  useEffect(() => {
    if (can('reports.reports.create')) void api.get<{ data: Source[] }>('/report-sources').then((r) => setSources(r.data)).catch(loadFailed(() => setSources([])))
  }, [can])

  const fail = (e: unknown) => toast(e instanceof ApiRequestError ? e.message : t('common.load_error'), 'error')

  async function runPredefined(item: CatalogItem, from?: string, to?: string) {
    const body: Record<string, string> = { code: item.code }
    if (from) body.from = from
    if (to) body.to = to
    try {
      const r = await api.post<{ data: RunResult }>('/report-catalog/run', body)
      setParams(null)
      setResult({ title: item.name, data: r.data, exportTarget: { kind: 'predefined', code: item.code, params: { ...(from ? { from } : {}), ...(to ? { to } : {}) } } })
      loadRuns()
    } catch (e) { fail(e) }
  }

  async function runReport(report: Report) {
    try {
      const r = await api.post<{ data: RunResult }>(`/reports/${report.id}/run`)
      setResult({ title: report.name, data: r.data, exportTarget: { kind: 'report', id: report.id } })
      loadRuns()
    } catch (e) { fail(e) }
  }

  async function exportResult(format: string) {
    const target = result?.exportTarget
    if (!target) return
    try {
      if (target.kind === 'report') await api.post(`/reports/${target.id}/export`, { format })
      else await api.post('/report-catalog/export', { code: target.code, format, ...target.params })
      toast(t('reports.exported'))
    } catch (e) { fail(e) }
  }

  async function toggleFavorite(key: string, favorite: boolean) {
    try {
      await api.post('/report-favorites', { report_key: key, favorite })
      loadCatalog()
      loadReports()
    } catch (e) { fail(e) }
  }

  // ---- Constructor ----
  const source = sources.find((s) => s.key === draft?.def.source)
  const setDef = (patch: Partial<Definition>) => draft && setDraft({ ...draft, def: { ...draft.def, ...patch } })

  async function preview() {
    if (!draft) return
    setErrors({})
    try {
      const r = await api.post<{ data: RunResult }>('/reports/preview', draft.def)
      setResult({ title: draft.name || t('reports.preview'), data: r.data, exportTarget: null })
    } catch (e) {
      const f = formErrors(e, t)
      setErrors(f.fields)
      if (f.general) toast(f.general, 'error')
    }
  }

  async function saveDraft() {
    if (!draft) return
    setErrors({})
    const body = { name: draft.name, description: draft.description, ...draft.def }
    try {
      if (draft.id === null) await api.post('/reports', body)
      else await api.request(`/reports/${draft.id}`, 'PATCH', body)
      setDraft(null)
      setTab('mine')
      loadReports()
      toast(t('reports.saved'))
    } catch (e) {
      const f = formErrors(e, t)
      setErrors(f.fields)
      if (f.general) toast(f.general, 'error')
    }
  }

  async function remove(report: Report) {
    try {
      await api.request(`/reports/${report.id}`, 'DELETE')
      loadReports()
    } catch (e) { fail(e) }
  }

  async function saveShares() {
    if (!sharing) return
    try {
      await api.request(`/reports/${sharing.report.id}/shares`, 'PUT', { shares: sharing.shares.map((s) => ({ ...(s.user_id ? { user_id: s.user_id } : { role_id: s.role_id }), can_edit: s.can_edit })) })
      setSharing(null)
      loadReports()
      toast(t('reports.shared'))
    } catch (e) { fail(e) }
  }

  async function saveSchedule() {
    if (!scheduling) return
    setErrors({})
    const s = scheduling
    const body: Record<string, unknown> = { frequency: s.frequency, run_time: s.run_time, format: s.format, channel: s.channel, recipients: { user_ids: s.recipients.map((p) => p.id) } }
    if (s.frequency === 'weekly') body.weekday = Number(s.weekday)
    if (s.frequency === 'monthly') body.day_of_month = Number(s.day_of_month)
    try {
      await api.post(`/reports/${s.report.id}/schedules`, body)
      setScheduling(null)
      loadReports()
      toast(t('reports.scheduled'))
    } catch (e) {
      const f = formErrors(e, t)
      setErrors(f.fields)
      if (f.general) toast(f.general, 'error')
    }
  }

  async function removeSchedule(report: Report, id: string) {
    try {
      await api.request(`/reports/${report.id}/schedules/${id}`, 'DELETE')
      loadReports()
    } catch (e) { fail(e) }
  }

  const catalogTab = (
    <section className="card" style={{ padding: 16 }}>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginBottom: 12 }}>
        <input className="input" style={{ maxWidth: 280 }} type="search" placeholder={t('reports.search')} aria-label={t('reports.search')} value={q} onChange={(e) => setQ(e.target.value)} />
        <select className="input" style={{ maxWidth: 220 }} aria-label={t('reports.category')} value={category} onChange={(e) => setCategory(e.target.value)}>
          <option value="">{t('reports.category_all')}</option>
          {(catalog?.categories ?? []).map((c) => <option key={c} value={c}>{t(`reports.category_${c}`)}</option>)}
        </select>
      </div>
      {catalog && catalog.reports.length === 0 && <EmptyState title={t('reports.catalog_empty')} text={t('reports.catalog_empty_text')} />}
      <ul className="lista-simple">
        {(catalog?.reports ?? []).map((r) => (
          <li key={r.code} style={{ display: 'flex', justifyContent: 'space-between', gap: 8, padding: '8px 0', borderBottom: '1px solid var(--line)' }}>
            <div>
              <strong>{r.name}</strong> <span className="tag">{t(`reports.category_${r.category}`)}</span>
              <div className="sub">{r.description}</div>
            </div>
            <div style={{ display: 'flex', gap: 4, alignItems: 'start' }}>
              <button type="button" className="btn btn-ter btn-sm" aria-pressed={r.is_favorite} aria-label={r.is_favorite ? t('reports.unfavorite') : t('reports.favorite')} onClick={() => void toggleFavorite(r.key, !r.is_favorite)}>{r.is_favorite ? '★' : '☆'}</button>
              {can('reports.reports.run') && (
                <button type="button" className="btn btn-sec btn-sm" onClick={() => (r.parameters.length > 0 ? setParams({ item: r, from: '', to: '' }) : void runPredefined(r))}>{t('reports.run')}</button>
              )}
            </div>
          </li>
        ))}
      </ul>
    </section>
  )

  const mineTab = (
    <section className="card" style={{ padding: 16 }}>
      {reports.length === 0 && <EmptyState title={t('reports.mine_empty')} text={t('reports.mine_empty_text')} />}
      {reports.length > 0 && (
        <div className="tabla-wrap">
          <table className="table">
            <thead><tr><th>{t('reports.col_name')}</th><th>{t('reports.col_owner')}</th><th>{t('reports.col_source')}</th><th /></tr></thead>
            <tbody>
              {reports.map((r) => (
                <tr key={r.id}>
                  <td data-label={t('reports.col_name')}>
                    {r.name}{r.contains_sensitive ? <span className="tag ml-1">{t('reports.sensitive')}</span> : null}{r.is_shared ? <span className="tag ml-1">{t('reports.shared_tag')}</span> : null}
                    {(r.schedules ?? []).filter((s) => s.is_active).map((s) => (
                      <div key={s.id} className="sub">
                        {t('reports.schedule_line', { frequency: t(`reports.frequency_${s.frequency}`), time: s.run_time, next: s.next_run_at ? dateTime(s.next_run_at) : '—' })}
                        <button type="button" className="btn btn-ter btn-sm" onClick={() => void removeSchedule(r, s.id)}>{t('reports.schedule_remove')}</button>
                      </div>
                    ))}
                  </td>
                  <td data-label={t('reports.col_owner')}>{r.is_owner ? t('reports.me') : r.owner_name ?? '—'}</td>
                  <td data-label={t('reports.col_source')}>{t(`reports.source_${r.source}`)}</td>
                  <td>
                    <div style={{ display: 'flex', gap: 4, flexWrap: 'wrap' }}>
                      {can('reports.reports.run') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void runReport(r)}>{t('reports.run')}</button>}
                      <button type="button" className="btn btn-ter btn-sm" aria-pressed={r.is_favorite} onClick={() => void toggleFavorite(`report:${r.id}`, !r.is_favorite)}>{r.is_favorite ? '★' : '☆'}</button>
                      {r.can_edit && can('reports.reports.update') && (
                        <button type="button" className="btn btn-ter btn-sm" onClick={() => { setErrors({}); setTab('builder'); setDraft({ id: r.id, name: r.name, description: r.description ?? '', def: { source: r.source, fields: r.fields, filters: r.filters, group_by: r.group_by, metrics: r.metrics, visualization: r.visualization } }) }}>{t('common.edit')}</button>
                      )}
                      {r.is_owner && can('reports.reports.share') && <button type="button" className="btn btn-ter btn-sm" onClick={() => setSharing({ report: r, shares: r.shares ?? [], person: null, canEdit: false })}>{t('reports.share')}</button>}
                      {r.is_owner && can('reports.reports.schedule') && (
                        <button type="button" className="btn btn-ter btn-sm" onClick={() => { setErrors({}); setScheduling({ report: r, frequency: 'weekly', run_time: '07:00', weekday: '1', day_of_month: '1', format: 'xlsx', channel: 'email', recipients: [], person: null }) }}>{t('reports.schedule')}</button>
                      )}
                      {r.is_owner && can('reports.reports.delete') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void remove(r)}>{t('common.delete')}</button>}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )

  const builderTab = (
    <section className="card" style={{ padding: 16 }}>
      {!draft && (
        <button type="button" className="btn btn-pri btn-sm" onClick={() => { setErrors({}); setDraft({ id: null, name: '', description: '', def: { ...EMPTY, source: sources[0]?.key ?? '' } }) }}>{t('reports.new')}</button>
      )}
      {draft && (
        <div style={{ display: 'grid', gap: 12 }}>
          <label className="campo">
            <span className="lbl">{t('reports.name')}</span>
            <input className="input" value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} aria-invalid={!!errors.name} />
            {errors.name && <span className="err">{errors.name}</span>}
          </label>
          <label className="campo">
            <span className="lbl">{t('reports.source')}</span>
            <select className="input" value={draft.def.source} onChange={(e) => setDef({ ...EMPTY, source: e.target.value })}>
              {sources.map((s) => <option key={s.key} value={s.key}>{s.name}</option>)}
            </select>
            {errors.source && <span className="err">{errors.source}</span>}
          </label>
          {source && (
            <fieldset className="campo">
              <legend className="lbl">{t('reports.fields')}</legend>
              <div style={{ display: 'flex', flexWrap: 'wrap', gap: 12 }}>
                {source.fields.map((f) => (
                  <label key={f.key} className="check" title={f.allowed ? undefined : t('reports.field_locked')}>
                    <input type="checkbox" disabled={!f.allowed} checked={draft.def.fields.includes(f.key)}
                      onChange={(e) => setDef({ fields: e.target.checked ? [...draft.def.fields, f.key] : draft.def.fields.filter((x) => x !== f.key) })} />
                    {f.label}{f.sensitive ? ' *' : ''}{f.allowed ? '' : ` · ${t('reports.field_locked')}`}
                  </label>
                ))}
              </div>
              {errors.fields && <span className="err">{errors.fields}</span>}
              <p className="sub">{t('reports.sensitive_hint')}</p>
            </fieldset>
          )}
          {source && (
            <fieldset className="campo">
              <legend className="lbl">{t('reports.filters')}</legend>
              {draft.def.filters.map((f, i) => {
                const field = source.fields.find((x) => x.key === f.field)
                const type = field?.type ?? 'text'
                return (
                  <div key={i} style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginBottom: 4 }}>
                    <select className="input" aria-label={t('reports.filter_field')} value={f.field} onChange={(e) => setDef({ filters: draft.def.filters.map((x, j) => (j === i ? { field: e.target.value, op: 'eq', value: '' } : x)) })}>
                      {source.fields.filter((x) => x.allowed).map((x) => <option key={x.key} value={x.key}>{x.label}</option>)}
                    </select>
                    <select className="input" aria-label={t('reports.filter_op')} value={f.op} onChange={(e) => setDef({ filters: draft.def.filters.map((x, j) => (j === i ? { ...x, op: e.target.value } : x)) })}>
                      {(OPS[type] ?? OPS.text ?? []).map((op) => <option key={op} value={op}>{t(`reports.op_${op}`)}</option>)}
                    </select>
                    {!['is_null', 'not_null'].includes(f.op) && (type === 'boolean' ? (
                      <select className="input" aria-label={t('reports.filter_value')} value={String(f.value)} onChange={(e) => setDef({ filters: draft.def.filters.map((x, j) => (j === i ? { ...x, value: e.target.value === 'true' } : x)) })}>
                        <option value="true">{t('common.yes')}</option><option value="false">{t('common.no')}</option>
                      </select>
                    ) : (
                      <input className="input" aria-label={t('reports.filter_value')} type={type === 'date' ? 'date' : type === 'number' || type === 'money' ? 'number' : 'text'} value={String(f.value ?? '')}
                        onChange={(e) => setDef({ filters: draft.def.filters.map((x, j) => (j === i ? { ...x, value: type === 'number' || type === 'money' ? Number(e.target.value) : e.target.value } : x)) })} />
                    ))}
                    <button type="button" className="btn btn-ter btn-sm" aria-label={t('reports.filter_remove')} onClick={() => setDef({ filters: draft.def.filters.filter((_, j) => j !== i) })}>×</button>
                  </div>
                )
              })}
              {Object.entries(errors).filter(([k]) => k.startsWith('filters')).map(([k, v]) => <span key={k} className="err">{v}</span>)}
              <button type="button" className="btn btn-ter btn-sm" onClick={() => setDef({ filters: [...draft.def.filters, { field: source.fields.find((x) => x.allowed)?.key ?? '', op: 'eq', value: '' }] })}>{t('reports.filter_add')}</button>
            </fieldset>
          )}
          {source && (
            <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap' }}>
              <label className="campo">
                <span className="lbl">{t('reports.group_by')}</span>
                <select className="input" value={draft.def.group_by[0] ?? ''} onChange={(e) => setDef({ group_by: e.target.value ? [e.target.value] : [], metrics: e.target.value ? (draft.def.metrics.length ? draft.def.metrics : [{ op: 'count' }]) : [] })}>
                  <option value="">{t('reports.no_group')}</option>
                  {source.fields.filter((x) => x.allowed).map((x) => <option key={x.key} value={x.key}>{x.label}</option>)}
                </select>
              </label>
              {draft.def.group_by.length > 0 && (
                <label className="campo">
                  <span className="lbl">{t('reports.metric')}</span>
                  <select className="input" value={draft.def.metrics[0] ? `${draft.def.metrics[0].op}:${draft.def.metrics[0].field ?? ''}` : 'count:'} onChange={(e) => {
                    const [op, field] = e.target.value.split(':')
                    setDef({ metrics: [{ op: op ?? 'count', field: field || null }] })
                  }}>
                    <option value="count:">{t('reports.metric_count')}</option>
                    {source.fields.filter((x) => x.allowed && (x.type === 'number' || x.type === 'money')).flatMap((x) => ['sum', 'avg', 'min', 'max'].map((op) => (
                      <option key={`${op}:${x.key}`} value={`${op}:${x.key}`}>{t(`reports.metric_${op}`, { field: x.label })}</option>
                    )))}
                  </select>
                </label>
              )}
              <label className="campo">
                <span className="lbl">{t('reports.visualization')}</span>
                <select className="input" value={draft.def.visualization} onChange={(e) => setDef({ visualization: e.target.value })}>
                  {['table', 'bar', 'line', 'donut'].map((v) => <option key={v} value={v}>{t(`reports.viz_${v}`)}</option>)}
                </select>
                {errors.visualization && <span className="err">{errors.visualization}</span>}
              </label>
            </div>
          )}
          <div style={{ display: 'flex', gap: 8 }}>
            <button type="button" className="btn btn-sec btn-sm" onClick={() => void preview()}>{t('reports.preview')}</button>
            <button type="button" className="btn btn-pri btn-sm" onClick={() => void saveDraft()}>{t('common.save')}</button>
            <button type="button" className="btn btn-ter btn-sm" onClick={() => setDraft(null)}>{t('common.cancel')}</button>
          </div>
        </div>
      )}
    </section>
  )

  const runsTab = (
    <section className="card" style={{ padding: 16 }}>
      {runs.length === 0 && <EmptyState title={t('reports.runs_empty')} text={t('reports.runs_empty_text')} />}
      <ul className="lista-simple">
        {runs.map((r) => (
          <li key={r.id} style={{ padding: '6px 0' }}>
            <Link href={`/analitica/reportes/ejecuciones/${r.id}`}>{r.name}</Link>
            <span className="sub ml-1">{`${r.created_at ? dateTime(r.created_at) : '—'} · ${t(`reports.status_${r.status}`)} · ${t('reports.rows', { n: r.row_count ?? 0 })}`}</span>
            {r.report_schedule_id && <span className="tag ml-1">{t('reports.scheduled_tag')}</span>}
          </li>
        ))}
      </ul>
    </section>
  )

  const items = [
    { id: 'catalog', label: t('reports.tab_catalog'), content: catalogTab },
    { id: 'mine', label: t('reports.tab_mine'), content: mineTab },
    ...(can('reports.reports.create') ? [{ id: 'builder', label: t('reports.tab_builder'), content: builderTab }] : []),
    { id: 'runs', label: t('reports.tab_runs'), content: runsTab },
  ]

  return (
    <>
      <PageHeader title={t('reports.title')} sub={t('reports.sub')} tabs={analyticsTabs(t, '/analitica/reportes', can)} />
      <main className="main" id="contenido" tabIndex={-1}>
        {node}
        <Tabs items={items} value={tab} onChange={setTab} label={t('reports.title')} />

        {params && (
          <SidePanel title={params.item.name} onClose={() => setParams(null)} closeLabel={t('common.close')}
            footer={<button type="button" className="btn btn-pri" onClick={() => void runPredefined(params.item, params.from, params.to)}>{t('reports.run')}</button>}>
            <p className="sub">{params.item.description}</p>
            <label className="campo"><span className="lbl">{t('reports.param_from')}</span><input className="input" type="date" value={params.from} onChange={(e) => setParams({ ...params, from: e.target.value })} /></label>
            <label className="campo"><span className="lbl">{t('reports.param_to')}</span><input className="input" type="date" value={params.to} onChange={(e) => setParams({ ...params, to: e.target.value })} /></label>
            <p className="sub">{t('reports.param_hint')}</p>
          </SidePanel>
        )}

        {result && (
          <SidePanel title={result.title} onClose={() => setResult(null)} closeLabel={t('common.close')} wide
            footer={result.exportTarget && result.data.status === 'completed' && can('reports.exports.create') ? (
              <>{['xlsx', 'csv', 'pdf'].map((f) => <button key={f} type="button" className="btn btn-sec btn-sm" onClick={() => void exportResult(f)}>{t(`reports.export_${f}`)}</button>)}</>
            ) : undefined}>
            <ReportResult result={result.data} />
          </SidePanel>
        )}

        {sharing && (
          <SidePanel title={t('reports.share_title', { name: sharing.report.name })} onClose={() => setSharing(null)} closeLabel={t('common.close')}
            footer={<button type="button" className="btn btn-pri" onClick={() => void saveShares()}>{t('common.save')}</button>}>
            <p className="sub">{t('reports.share_hint')}</p>
            <ul className="lista-simple">
              {sharing.shares.map((s, i) => (
                <li key={s.user_id ?? s.role_id ?? i}>
                  {s.user_name ?? s.role_name ?? s.user_id}{' · '}{s.can_edit ? t('reports.share_edit') : t('reports.share_run_only')}
                  <button type="button" className="btn btn-ter btn-sm" onClick={() => setSharing({ ...sharing, shares: sharing.shares.filter((_, j) => j !== i) })}>{t('common.delete')}</button>
                </li>
              ))}
            </ul>
            <PersonPicker label={t('reports.share_person')} value={sharing.person} onChange={(p) => setSharing({ ...sharing, person: p })} search={searchActiveUsers} />
            <label className="check"><input type="checkbox" checked={sharing.canEdit} onChange={(e) => setSharing({ ...sharing, canEdit: e.target.checked })} /> {t('reports.share_can_edit')}</label>
            <button type="button" className="btn btn-sec btn-sm" disabled={!sharing.person} onClick={() => sharing.person && setSharing({ ...sharing, person: null, shares: [...sharing.shares, { user_id: sharing.person.id, user_name: sharing.person.name, role_id: null, can_edit: sharing.canEdit }] })}>{t('reports.share_add')}</button>
          </SidePanel>
        )}

        {scheduling && (
          <SidePanel title={t('reports.schedule_title', { name: scheduling.report.name })} onClose={() => setScheduling(null)} closeLabel={t('common.close')}
            footer={<button type="button" className="btn btn-pri" onClick={() => void saveSchedule()}>{t('common.save')}</button>}>
            <p className="sub">{t('reports.schedule_hint')}</p>
            <label className="campo"><span className="lbl">{t('reports.frequency')}</span>
              <select className="input" value={scheduling.frequency} onChange={(e) => setScheduling({ ...scheduling, frequency: e.target.value })}>
                {['daily', 'weekly', 'monthly'].map((f) => <option key={f} value={f}>{t(`reports.frequency_${f}`)}</option>)}
              </select>
            </label>
            {scheduling.frequency === 'weekly' && (
              <label className="campo"><span className="lbl">{t('reports.weekday')}</span>
                <select className="input" value={scheduling.weekday} onChange={(e) => setScheduling({ ...scheduling, weekday: e.target.value })}>
                  {[1, 2, 3, 4, 5, 6, 7].map((d) => <option key={d} value={d}>{t(`reports.weekday_${d}`)}</option>)}
                </select>
                {errors.weekday && <span className="err">{errors.weekday}</span>}
              </label>
            )}
            {scheduling.frequency === 'monthly' && (
              <label className="campo"><span className="lbl">{t('reports.day_of_month')}</span>
                <input className="input" type="number" min={1} max={28} value={scheduling.day_of_month} onChange={(e) => setScheduling({ ...scheduling, day_of_month: e.target.value })} />
                {errors.day_of_month && <span className="err">{errors.day_of_month}</span>}
              </label>
            )}
            <label className="campo"><span className="lbl">{t('reports.run_time')}</span><input className="input" type="time" value={scheduling.run_time} onChange={(e) => setScheduling({ ...scheduling, run_time: e.target.value })} /></label>
            <label className="campo"><span className="lbl">{t('reports.format')}</span>
              <select className="input" value={scheduling.format} onChange={(e) => setScheduling({ ...scheduling, format: e.target.value })}>
                {['xlsx', 'csv', 'pdf'].map((f) => <option key={f} value={f}>{t(`reports.export_${f}`)}</option>)}
              </select>
            </label>
            <label className="campo"><span className="lbl">{t('reports.channel')}</span>
              <select className="input" value={scheduling.channel} onChange={(e) => setScheduling({ ...scheduling, channel: e.target.value })}>
                <option value="email">{t('reports.channel_email')}</option><option value="notification">{t('reports.channel_notification')}</option>
              </select>
            </label>
            <ul className="lista-simple">
              {scheduling.recipients.map((p) => (
                <li key={p.id}>{p.name} <button type="button" className="btn btn-ter btn-sm" onClick={() => setScheduling({ ...scheduling, recipients: scheduling.recipients.filter((x) => x.id !== p.id) })}>{t('common.delete')}</button></li>
              ))}
            </ul>
            <PersonPicker label={t('reports.recipient')} value={scheduling.person} onChange={(p) => setScheduling({ ...scheduling, person: null, recipients: p && !scheduling.recipients.some((x) => x.id === p.id) ? [...scheduling.recipients, p] : scheduling.recipients })} search={searchActiveUsers} error={errors.recipients} />
          </SidePanel>
        )}
      </main>
    </>
  )
}
