import { describe, expect, it } from 'vitest'
import { formatMoney, formatNumber } from '@/lib/format'

describe('Regla 12 · montos con el formato de Perú', () => {
  it('usa S/ y separadores peruanos sin perder precisión', () => {
    expect(formatMoney('es', { amount: '120400.00', currency: 'PEN' })).toBe('S/ 120,400.00')
    expect(formatMoney('es', { amount: '4250.5', currency: 'PEN' })).toBe('S/ 4,250.50')
    expect(formatMoney('es', { amount: '-548', currency: 'PEN' })).toBe('S/ -548.00')
    expect(formatMoney('es', { amount: '12345678901234567890.1234', currency: 'USD' })).toBe('USD 12,345,678,901,234,567,890.1234')
  })

  it('respeta el idioma y no inventa valores', () => {
    expect(formatMoney('pt', { amount: '1250.75', currency: 'PEN' })).toBe('S/ 1.250,75')
    expect(formatMoney('es', { amount: 'no es número', currency: null })).toBe('no es número')
    expect(formatNumber('es', '4250')).toBe('4,250')
  })
})
