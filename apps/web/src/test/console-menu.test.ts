import { describe, expect, it } from 'vitest'
import { activeConsoleHref, consoleMenu } from '@/modules/platform/consoleMenu'

describe('Consola · barra lateral', () => {
  const all = consoleMenu(['platform.metrics.view', 'platform.tenants.view', 'platform.settings.view', 'platform.web_leads.view'])

  it('muestra solo lo que permite el rol', () => {
    expect(all.map((m) => m.href)).toEqual(['/plataforma', '/plataforma/organizaciones', '/plataforma/sitio-web', '/plataforma/configuracion'])
    expect(consoleMenu([])).toEqual([])
  })

  it('marca una sola opción, también dentro de una ficha', () => {
    expect(activeConsoleHref('/plataforma', all)).toBe('/plataforma')
    expect(activeConsoleHref('/plataforma/organizaciones/abc', all)).toBe('/plataforma/organizaciones')
    expect(activeConsoleHref('/plataforma/otra', all)).toBeUndefined()
  })
})
