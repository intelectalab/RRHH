import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { ApiRequestError } from '@/lib/api'
import { translate } from '@/lib/i18n'
import { isLoadFailure, loadFailed } from '@/lib/loadErrors'
import { actionLabel, entityLabel, fieldLabel } from '@/modules/audit/labels'
import { currencyOptions } from '@/modules/session/useCurrency'
import es from '../../messages/es.json'

const SRC = join(__dirname, '..')
const files = (dir: string): string[] => readdirSync(dir).flatMap((n) => {
  const p = join(dir, n)
  if (statSync(p).isDirectory()) return n === 'test' ? [] : files(p)
  return /\.tsx?$/.test(n) ? [p] : []
})
const lookup = (key: string): unknown => key.split('.').reduce<unknown>((n, k) => (typeof n === 'object' && n !== null ? (n as Record<string, unknown>)[k] : undefined), es)
const t = (key: string) => translate('es', key)

describe('P-10 · textos', () => {
  it('toda clave escrita en el código existe', () => {
    const missing = new Set<string>()
    for (const f of files(SRC)) {
      const code = readFileSync(f, 'utf8')
      for (const m of code.matchAll(/\bt\(\s*'([\w.]+)'/g)) if (typeof lookup(m[1] ?? '') !== 'string') missing.add(`${m[1]} (${f.slice(SRC.length)})`)
      // Claves armadas: al menos una del catálogo empieza igual.
      for (const m of code.matchAll(/\bt\(\s*`([\w.]+)\.(\w*)\$\{/g)) {
        const node = lookup(m[1] ?? '')
        if (typeof node !== 'object' || node === null || !Object.keys(node).some((k) => k.startsWith(m[2] ?? ''))) missing.add(`${m[1]}.${m[2]}* (${f.slice(SRC.length)})`)
      }
    }
    expect([...missing].sort()).toEqual([])
  })
  it('usa el singular cuando la cantidad es 1', () => {
    expect(translate('es', 'home_board.note_turnover', { exits: 1, average: '20' })).toMatch(/^1 cese /)
    expect(translate('es', 'home_board.note_turnover', { exits: 2, average: '20' })).toMatch(/^2 ceses /)
    expect(translate('es', 'vreq.days_n', { n: '1' })).toBe('1 día')
  })
  it('cada tipo de aviso tiene nombre', () => {
    const config = readFileSync(join(SRC, '../../api/config/notifications.php'), 'utf8')
    const codes = [...config.matchAll(/^ {8}'([a-z_]+\.[a-z_]+)'\s*=>/gm)].map((m) => (m[1] ?? '').replace('.', '_'))
    expect(codes.length).toBeGreaterThan(100)
    expect(codes.filter((c) => !(c in es.ncat))).toEqual([])
  })
  it('la auditoría se lee sin códigos y conserva el código si no lo conoce', () => {
    expect(actionLabel(t, 'vacation_request.approved', 'vacation_request')).toBe('Solicitud de vacaciones: aprobación')
    expect(actionLabel(t, 'employment.bank_account_changed', 'employment')).toBe('Cuenta bancaria: cambio')
    expect(actionLabel(t, 'auth.login_failed', 'user')).toBe('Acceso: ingreso fallido')
    expect(actionLabel(t, 'algo.raro', 'nada')).toBe('algo.raro')
    expect(entityLabel(t, 'employment')).toBe('Relación laboral')
    expect(fieldLabel(t, 'otro_campo')).toBe('otro campo')
  })
})

describe('P-11 · errores de carga', () => {
  it('avisa de un fallo, no de un permiso ni de un dato inexistente', () => {
    expect(isLoadFailure(new ApiRequestError(500, 'internal_error', 'x'))).toBe(true)
    expect(isLoadFailure(new ApiRequestError(400, 'invalid_filter', 'x'))).toBe(true)
    expect(isLoadFailure(new ApiRequestError(0, 'network_error', 'x'))).toBe(true)
    expect(isLoadFailure(new ApiRequestError(403, 'forbidden', 'x'))).toBe(false)
    expect(isLoadFailure(new ApiRequestError(404, 'not_found', 'x'))).toBe(false)
  })
  it('deja la pantalla con su valor vacío', () => {
    const empty = vi.fn()
    loadFailed(empty)(new ApiRequestError(403, 'forbidden', 'x'))
    expect(empty).toHaveBeenCalledOnce()
  })
  it('solo piden más de 100 registros las listas cuya API lo admite', () => {
    const allowed = /\/(my-team|org-units|payroll-concepts|objectives|courses|compensation-proposals|salary-policy-communications)\?/
    const over = files(SRC).flatMap((f) => readFileSync(f, 'utf8').split('\n')
      .filter((l) => [...l.matchAll(/per_page=(\d+)/g)].some((m) => Number(m[1]) > 100) && !allowed.test(l)).map((l) => `${f.slice(SRC.length)}: ${l.trim()}`))
    expect(over).toEqual([])
  })
})

describe('P-14 · moneda', () => {
  it('ofrece primero la moneda propia, sin repetir', () => {
    expect(currencyOptions('COP')).toEqual(['COP', 'PEN', 'USD', 'EUR'])
    expect(currencyOptions('PEN')).toEqual(['PEN', 'USD', 'EUR'])
  })
  it('ninguna pantalla de la organización envía soles fijos', () => {
    const fixed = files(join(SRC, 'modules')).filter((f) => !f.includes('/platform/') && /currency: 'PEN'|\?\? 'PEN'/.test(readFileSync(f, 'utf8')))
    expect(fixed).toEqual([])
  })
})
