'use client'

import { numberLocale } from '@/lib/format'
import { useT } from '@/lib/useT'
import { BarChart, DonutChart, LineChart } from '@/ui/components/Charts'

export type Column = { key: string; label: string; type: string }
export type RunResult = {
  status: 'completed' | 'queued' | string
  run_id: string | null
  name?: string | null
  columns: Column[]
  rows: Array<Record<string, unknown>>
  row_count: number | null
  truncated: boolean
  omitted_fields: string[]
  visualization: string
  executed_as_user_id?: string | null
  executed_as_name?: string | null
}

/** Valor de una celda tal como llega de la API (el servidor ya calculó y redondeó). */
export function cell(value: unknown, locale: string, type: string): string {
  if (value === null || value === undefined || value === '') return '—'
  if (typeof value === 'boolean') return value ? '✓' : '✗'
  if ((type === 'number' || type === 'money') && (typeof value === 'number' || typeof value === 'string') && value !== '' && !Number.isNaN(Number(value))) {
    return new Intl.NumberFormat(numberLocale(locale), { maximumFractionDigits: 2, minimumFractionDigits: type === 'money' ? 2 : 0 }).format(Number(value))
  }
  return String(value)
}

/**
 * RPT-2 · Resultado de un reporte: tabla y, si la definición agrupa, el gráfico elegido (barras, líneas o dona)
 * sobre la primera métrica. Se avisa qué columnas se omitieron por permisos (RN-RPT-02).
 */
export function ReportResult({ result }: { result: RunResult }) {
  const { t, locale } = useT()
  if (result.status === 'queued') return <p className="sub" role="status">{t('reports.queued', { n: result.row_count ?? 0 })}</p>
  const [group, metric] = [result.columns[0], result.columns.find((c) => c.type === 'number' || c.type === 'money')]
  const chart = result.visualization !== 'table' && group && metric && group.key !== metric.key
  const categories = result.rows.map((r) => cell(r[group?.key ?? ''], locale, 'text'))
  const values = result.rows.map((r) => Number(r[metric?.key ?? ''] ?? 0))
  const labels = { category: group?.label ?? '', showTable: t('ui.chart_show_table'), hideTable: t('ui.chart_hide_table') }
  return (
    <>
      {result.omitted_fields.length > 0 && <p className="sub" role="status">{t('reports.omitted', { fields: result.omitted_fields.join(', ') })}</p>}
      {result.executed_as_name && <p className="sub">{t('reports.executed_as', { name: result.executed_as_name })}</p>}
      {chart && result.visualization === 'bar' && <BarChart title={metric.label} categories={categories} series={[{ name: metric.label, values }]} labels={labels} />}
      {chart && result.visualization === 'line' && <LineChart title={metric.label} categories={categories} series={[{ name: metric.label, values }]} labels={labels} />}
      {chart && result.visualization === 'donut' && <DonutChart title={metric.label} slices={categories.map((name, i) => ({ name, value: values[i] ?? 0 }))} labels={labels} />}
      <div className="tabla-wrap">
        <table className="table">
          <thead><tr>{result.columns.map((c) => <th key={c.key}>{c.label}</th>)}</tr></thead>
          <tbody>
            {result.rows.map((r, i) => <tr key={i}>{result.columns.map((c) => <td key={c.key} data-label={c.label}>{cell(r[c.key], locale, c.type)}</td>)}</tr>)}
          </tbody>
        </table>
      </div>
      <p className="sub">{t('reports.rows', { n: result.row_count ?? result.rows.length })}{result.truncated ? ` · ${t('reports.truncated')}` : ''}</p>
    </>
  )
}
