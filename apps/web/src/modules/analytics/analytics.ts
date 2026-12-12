/**
 * ANA-1 a ANA-6 · Tipos y formato de la analítica. Todo el cálculo lo hace la API: aquí solo se da formato a
 * los valores que llegan (número, porcentaje, años, días, horas, montos por moneda y distribuciones).
 */

export type Money = { amount: string; currency: string }
export type SalaryBucket = { currency: string; p25: string; median: string; p75: string; population: number }
export type DistributionBucket = { key: string; value: number | null; share_pct: number | null; suppressed?: boolean }
export type MetricValue = number | Money[] | SalaryBucket[] | DistributionBucket[] | null

export type Metric = {
  code: string
  name: string
  formula: string
  source: string | null
  module_code: string | null
  unit: 'count' | 'pct' | 'years' | 'days' | 'hours' | 'money' | 'distribution' | string
  category: string
  is_sensitive: boolean
  drill_down: boolean
}

export type Segment = { key: string | null; label: string; value: MetricValue; population: number | null; suppressed: boolean }
export type Delta = { absolute: number; pct: number | null } | null

export type MetricResult = Metric & {
  value: MetricValue
  population: number | null
  suppressed: boolean
  previous_value?: MetricValue
  delta?: Delta
  trend?: Array<{ month: string; value: MetricValue }> | null
  segments?: Segment[]
}

export type Period = { from: string; to: string; starts_on: string; ends_on: string }
export type LoadRun = { id: string; mode: string; trigger: string; started_at: string | null; finished_at: string | null; status: string; rows_written: number; error: string | null }

export type Filters = {
  from?: string
  to?: string
  legal_entity_id?: string
  site_id?: string
  org_unit_id?: string
  job_profile_id?: string
  manager_employment_id?: string
}

export type FilterOptions = {
  legal_entities: Array<{ id: string; name: string }>
  sites: Array<{ id: string; name: string; legal_entity_id: string | null }>
  org_units: Array<{ id: string; name: string; parent_id: string | null }>
  job_profiles: Array<{ id: string; name: string }>
  managers: Array<{ id: string; name: string }>
  group_by: string[]
}

export type SavedView = { id: string; name: string; filters: Filters & { group_by?: string }; created_at: string | null }

export const FILTER_KEYS: Array<keyof Filters> = ['from', 'to', 'legal_entity_id', 'site_id', 'org_unit_id', 'job_profile_id', 'manager_employment_id']

/** Cadena de consulta con los filtros no vacíos. */
export function filtersQuery(filters: Filters): string {
  const params = new URLSearchParams()
  for (const k of FILTER_KEYS) {
    const v = filters[k]
    if (v) params.set(k, v)
  }
  const s = params.toString()
  return s === '' ? '' : `?${s}`
}

/** Solo los filtros con valor, para el cuerpo de una consulta. */
export function cleanFilters(filters: Filters): Filters {
  const out: Filters = {}
  for (const k of FILTER_KEYS) {
    const v = filters[k]
    if (v) out[k] = v
  }
  return out
}

/** Número del indicador como texto, según su unidad (sin cálculo: la API ya redondeó). */
export function formatMetric(value: MetricValue | undefined, unit: string, locale: string, t: (k: string, v?: Record<string, string | number>) => string): string {
  if (value === null || value === undefined) return '—'
  if (typeof value === 'number') {
    const n = new Intl.NumberFormat(locale, { maximumFractionDigits: unit === 'count' ? 0 : 2 }).format(value)
    if (unit === 'pct') return `${n} %`
    if (unit === 'years' || unit === 'days' || unit === 'hours') return t(`analytics.unit_${unit}`, { n })
    return n
  }
  if (unit === 'money') {
    return (value as Money[]).map((m) => `${m.currency} ${new Intl.NumberFormat(locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(m.amount))}`).join(' · ') || '—'
  }
  return ''
}

/** Variación frente al periodo anterior con su signo y el tono (los aumentos de bajas o ausentismo no son buenos). */
export function deltaView(delta: Delta | undefined, code: string, locale: string): { text: string; tone: 'ok' | 'er' | 'gr' } | null {
  if (!delta) return null
  const sign = delta.absolute > 0 ? '+' : ''
  const n = new Intl.NumberFormat(locale, { maximumFractionDigits: 2 }).format(delta.absolute)
  const pct = delta.pct === null ? '' : ` (${sign}${new Intl.NumberFormat(locale, { maximumFractionDigits: 1 }).format(delta.pct)} %)`
  const worseWhenUp = ['terminations', 'turnover_rate', 'absence_days', 'absence_days_per_employee', 'late_days', 'overtime_hours', 'sst_accidents', 'time_to_fill_days', 'open_requisitions']
  const tone = delta.absolute === 0 ? 'gr' : (delta.absolute > 0) !== worseWhenUp.includes(code) ? 'ok' : 'er'
  return { text: `${sign}${n}${pct}`, tone }
}

/** Valores numéricos de una tendencia para el gráfico (sin dato = 0 en el trazo, la tabla muestra «—»). */
export function trendSeries(trend: Array<{ month: string; value: MetricValue }> | null | undefined): { categories: string[]; values: number[] } {
  const rows = trend ?? []
  return { categories: rows.map((r) => r.month), values: rows.map((r) => (typeof r.value === 'number' ? r.value : 0)) }
}

// ---- ANA-5 · Grilla de tableros (12 columnas) ----

export type Grid = { x: number; y: number; w: number; h: number }
export type Widget = { id?: string | null; kind: string; title: string; metric_code: string | null; report_definition_id: string | null; config?: Record<string, unknown>; grid_position: Grid | null }

/** Ordena los widgets por fila y columna (orden de lectura de la grilla). */
export function sortWidgets<T extends { grid_position: Grid | null }>(widgets: T[]): T[] {
  return [...widgets].sort((a, b) => (a.grid_position?.y ?? 0) - (b.grid_position?.y ?? 0) || (a.grid_position?.x ?? 0) - (b.grid_position?.x ?? 0))
}

/** Reacomoda la grilla en orden de lectura: cada widget ocupa su ancho y salta de fila al llenarse 12 columnas. */
export function reflow<T extends { grid_position: Grid | null }>(widgets: T[]): T[] {
  let x = 0
  let y = 0
  let rowH = 0
  return widgets.map((w) => {
    const width = Math.min(12, Math.max(1, w.grid_position?.w ?? 4))
    const height = Math.min(8, Math.max(1, w.grid_position?.h ?? 2))
    if (x + width > 12) {
      x = 0
      y += rowH
      rowH = 0
    }
    const placed = { ...w, grid_position: { x, y, w: width, h: height } }
    x += width
    rowH = Math.max(rowH, height)
    return placed
  })
}

/** Mueve el widget `from` a la posición `to` y reacomoda. */
export function moveWidget<T extends { grid_position: Grid | null }>(widgets: T[], from: number, to: number): T[] {
  const list = [...widgets]
  const [item] = list.splice(from, 1)
  if (item === undefined) return widgets
  list.splice(Math.max(0, Math.min(list.length, to)), 0, item)
  return reflow(list)
}

/** Cambia el ancho (1 a 12) o el alto (1 a 8) de un widget y reacomoda. */
export function resizeWidget<T extends { grid_position: Grid | null }>(widgets: T[], index: number, dw: number, dh: number): T[] {
  return reflow(widgets.map((w, i) => {
    if (i !== index) return w
    const g = w.grid_position ?? { x: 0, y: 0, w: 4, h: 2 }
    return { ...w, grid_position: { ...g, w: Math.min(12, Math.max(1, g.w + dw)), h: Math.min(8, Math.max(1, g.h + dh)) } }
  }))
}
