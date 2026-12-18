import { describe, expect, it } from 'vitest'
import nextConfig from '../../next.config'

describe('redirecciones desde las rutas del diseño de referencia', () => {
  it('lleva /calculadora (y su .html y versiones en/pt) al simulador', async () => {
    const redirects = (await nextConfig.redirects?.()) ?? []
    const find = (source: string) => redirects.find((r) => r.source === source)
    expect(find('/calculadora')).toMatchObject({ destination: '/simulador', permanent: true })
    expect(find('/calculadora.html')).toMatchObject({ destination: '/simulador', permanent: true })
    expect(find('/:lang(en|pt)/calculadora')).toMatchObject({ destination: '/:lang/simulador', permanent: true })
  })
})
