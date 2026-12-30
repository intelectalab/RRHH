import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { defaultEntity } from '@/modules/session/entityDefault'
import { EXTRA_MODULE_ROUTES, missingModule } from '@/modules/session/moduleRoutes'
import { PORTAL_NAV } from '@/modules/selfservice/portal'
import es from '../../messages/es.json'

const two = [{ id: 'a' }, { id: 'b' }]

describe('P-16 · empresa de la pantalla', () => {
  it('parte de la empresa de la barra superior', () => {
    expect(defaultEntity(two, 'b', '', 'first')).toBe('b')
    expect(defaultEntity(two, 'b', 'a', 'single')).toBe('b')
  })
  it('sin empresa arriba, conserva la elegida o aplica la regla de la pantalla', () => {
    expect(defaultEntity(two, null, 'b', 'first')).toBe('b')
    expect(defaultEntity(two, null, '', 'first')).toBe('a')
    expect(defaultEntity(two, null, '', 'single')).toBe('')
    expect(defaultEntity([{ id: 'a' }], null, '', 'single')).toBe('a')
  })
  it('en un filtro, «todas» sigue siendo válido', () => {
    expect(defaultEntity(two, null, 'a', 'none')).toBe('')
  })
  it('ignora una empresa que no está en la lista', () => {
    expect(defaultEntity(two, 'z', '', 'single')).toBe('')
    expect(defaultEntity([], 'z', '', 'first')).toBe('')
  })
})

describe('P-12 · módulo no contratado', () => {
  const routes = [{ href: '/', module: 'base' }, { href: '/cumplimiento', module: 'compliance' }, { href: '/cumplimiento/denuncias', module: 'grievances' }]
  it('gana la ruta más específica', () => {
    expect(missingModule('/cumplimiento/denuncias', routes, ['compliance'])).toBe('grievances')
    expect(missingModule('/cumplimiento/denuncias', routes, ['grievances'])).toBeNull()
    expect(missingModule('/cumplimiento/casilla', routes, ['grievances'])).toBe('compliance')
  })
  it('no bloquea rutas sin módulo conocido ni las que solo se parecen', () => {
    expect(missingModule('/', routes, [])).toBeNull()
    expect(missingModule('/cumplimientos', routes, [])).toBeNull()
  })
  it('cada módulo de una ruta tiene nombre', () => {
    const shell = readFileSync(join(__dirname, '../modules/session/AppShell.tsx'), 'utf8')
    const modules = new Set([...shell.matchAll(/module: '([a-z_]+)'/g)].map((m) => m[1]).concat([...EXTRA_MODULE_ROUTES, ...PORTAL_NAV].map((r) => r.module)))
    expect(modules.size).toBeGreaterThan(10)
    expect([...modules].filter((m) => !(m in es.modname))).toEqual([])
  })
})
