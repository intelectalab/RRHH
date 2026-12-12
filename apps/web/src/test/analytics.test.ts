import { describe, expect, it } from 'vitest'
import { cleanFilters, deltaView, filtersQuery, formatMetric, moveWidget, reflow, resizeWidget, trendSeries } from '@/modules/analytics/analytics'
import { cell } from '@/modules/reports/ReportResult'
import es from '../../messages/es.json'
import en from '../../messages/en.json'
import pt from '../../messages/pt.json'

const t = (k: string, v?: Record<string, string | number>) => `${k}${v ? JSON.stringify(v) : ''}`

describe('ANA · formato de indicadores (sin cálculo en el navegador)', () => {
  it('da formato según la unidad que publica la API', () => {
    expect(formatMetric(4, 'count', 'es', t)).toBe('4')
    expect(formatMetric(23.64, 'pct', 'en', t)).toBe('23.64 %')
    expect(formatMetric(2.21, 'years', 'en', t)).toBe('analytics.unit_years{"n":"2.21"}')
    expect(formatMetric([{ amount: '7000.00', currency: 'PEN' }], 'money', 'en', t)).toBe('PEN 7,000.00')
    expect(formatMetric(null, 'count', 'es', t)).toBe('—')
  })

  it('marca como mala la subida de bajas y buena la de dotación', () => {
    expect(deltaView({ absolute: 1, pct: null }, 'terminations', 'en')).toEqual({ text: '+1', tone: 'er' })
    expect(deltaView({ absolute: 2, pct: 50 }, 'headcount', 'en')).toEqual({ text: '+2 (+50 %)', tone: 'ok' })
    expect(deltaView(null, 'headcount', 'en')).toBeNull()
  })

  it('arma filtros y tendencia', () => {
    expect(filtersQuery({ from: '2026-01', site_id: '', org_unit_id: 'u1' })).toBe('?from=2026-01&org_unit_id=u1')
    expect(cleanFilters({ to: '', legal_entity_id: 'e' })).toEqual({ legal_entity_id: 'e' })
    expect(trendSeries([{ month: '2026-01', value: 3 }, { month: '2026-02', value: null }])).toEqual({ categories: ['2026-01', '2026-02'], values: [3, 0] })
  })
})

describe('ANA-5 · grilla de tableros', () => {
  const w = (n: number) => ({ title: `w${n}`, grid_position: { x: 0, y: 0, w: n, h: 2 } })
  it('reacomoda en filas de 12 columnas, mueve y redimensiona', () => {
    expect(reflow([w(6), w(6), w(4)]).map((x) => [x.grid_position.x, x.grid_position.y])).toEqual([[0, 0], [6, 0], [0, 2]])
    expect(moveWidget([w(6), w(4), w(2)], 2, 0).map((x) => x.title)).toEqual(['w2', 'w6', 'w4'])
    expect(resizeWidget([w(12)], 0, 5, 9)[0]?.grid_position).toEqual({ x: 0, y: 0, w: 12, h: 8 })
  })
})

describe('RPT · celdas y textos', () => {
  it('formatea montos como llegan de la API', () => {
    expect(cell('5000.00', 'en', 'money')).toBe('5,000.00')
    expect(cell(null, 'en', 'text')).toBe('—')
  })

  it('los textos de analítica y reportes existen en los tres idiomas', () => {
    for (const ns of ['analytics', 'reports'] as const) {
      const keys = Object.keys(es[ns]).sort()
      expect(Object.keys(en[ns]).sort()).toEqual(keys)
      expect(Object.keys(pt[ns]).sort()).toEqual(keys)
    }
  })
})
