import { readFileSync, readdirSync, statSync } from 'fs'
import { join } from 'path'
import { describe, expect, it } from 'vitest'
import es from '@/content/es.json'
import en from '@/content/en.json'
import pt from '@/content/pt.json'
import { plansIncluding, suggestPlan, type Catalog } from '@/lib/catalog'
import { fill, href, localeOfPath } from '@/lib/i18n'
import { formatMoney } from '@/lib/money'
import { isAllowedPublicCall, parseError } from '@/lib/publicApi'
import { ARTICLES, LEGAL_DOCS, SOLUTIONS, articleIndexable, hasPending, markValidation, siblings } from '@/lib/pages'
import { bareSitePath, consentValid, popupApplies } from '@/lib/siteSettings'
import sitemap from '@/app/sitemap'

const catalog: Catalog = {
  products: [
    { code: 'personas', name: 'Gestia Personas', acronym: 'HRIS', slug: 'personas', tagline: null, is_suite: false, sold_standalone: false, status: 'available', modules: [{ code: 'core', name: 'Core', published: true }] },
    { code: 'planilla', name: 'Gestia Planilla', acronym: 'PAY', slug: 'planilla', tagline: null, is_suite: false, sold_standalone: false, status: 'partial', modules: [{ code: 'payroll', name: 'Nómina', published: true }] },
  ],
  plans: [
    { code: 'esencial', name: 'Esencial', description: null, billing_cycle: 'monthly', trial_days: null, price: { amount: '100.00', currency: 'PEN' }, modules: ['base', 'core', 'time_off'], limits: [{ code: 'employees', unlimited: false, value: '50' }], features: [] },
    { code: 'profesional', name: 'Profesional', description: null, billing_cycle: 'monthly', trial_days: null, price: null, modules: ['base', 'core', 'time_off', 'payroll'], limits: [{ code: 'employees', unlimited: false, value: '200' }], features: [] },
  ],
  addons: [],
  modules: [],
  tax: { code: 'IGV', rate_pct: null, pending_validation: true },
}

function keys(value: unknown, prefix = ''): string[] {
  if (Array.isArray(value)) return [`${prefix}[]`]
  if (value !== null && typeof value === 'object') return Object.entries(value).flatMap(([k, v]) => keys(v, prefix ? `${prefix}.${k}` : k))
  return [prefix]
}

function files(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    return statSync(path).isDirectory() ? files(path) : [path]
  })
}

describe('WEB-1 · idiomas y rutas', () => {
  it('el español va sin prefijo y los demás idiomas con el suyo', () => {
    expect(href('es', '/planilla')).toBe('/planilla')
    expect(href('es', '/')).toBe('/')
    expect(href('en', '/planilla')).toBe('/en/planilla')
    expect(href('pt', '/')).toBe('/pt')
    expect(localeOfPath('/pt/precios')).toBe('pt')
    expect(localeOfPath('/precios')).toBe('es')
    expect(fill('Hasta {n} colaboradores', { n: 50 })).toBe('Hasta 50 colaboradores')
  })

  it('el contenido tiene las mismas claves en español, inglés y portugués', () => {
    expect(keys(en)).toEqual(keys(es))
    expect(keys(pt)).toEqual(keys(es))
  })
})

describe('RN-WEB-01 · sin montos escritos en el sitio', () => {
  it('ni el contenido ni el código traen precios', () => {
    const money = /(S\/|US\$|€)\s*\d/
    const sources = files(join(__dirname, '..')).filter((f) => /\.(tsx?|json)$/.test(f) && !f.includes(`${join('src', 'test')}`))
    for (const file of sources) {
      expect(readFileSync(file, 'utf8'), file).not.toMatch(money)
    }
  })

  it('formatea el monto exacto que llega de la API sin redondear en el navegador', () => {
    expect(formatMoney({ amount: '1990.00', currency: 'PEN' }, 'es')).toBe('S/ 1 990')
    expect(formatMoney({ amount: '24.50', currency: 'PEN' }, 'en')).toBe('S/ 24.50')
    expect(formatMoney({ amount: '1234567.05', currency: 'USD' }, 'pt')).toBe('US$ 1.234.567,05')
  })
})

describe('WEB-4 · buscador de plan', () => {
  it('elige el primer plan que admite a los colaboradores y trae lo pedido', () => {
    expect(suggestPlan(catalog, 30, [])?.code).toBe('esencial')
    expect(suggestPlan(catalog, 30, ['payroll'])?.code).toBe('profesional')
    expect(suggestPlan(catalog, 120, [])?.code).toBe('profesional')
    expect(suggestPlan(catalog, 500, [])).toBeNull()
    expect(suggestPlan(null, 10, [])).toBeNull()
  })

  it('un producto lo incluyen los planes que traen alguno de sus módulos', () => {
    expect(plansIncluding(catalog, catalog.products[1]).map((p) => p.code)).toEqual(['profesional'])
    expect(plansIncluding(catalog, catalog.products[0]).map((p) => p.code)).toEqual(['esencial', 'profesional'])
  })
})

describe('WEB-5 a WEB-7 · puente con la API pública', () => {
  const token = 'a'.repeat(48)
  it('solo reenvía las rutas públicas de registro, leads y demos', () => {
    expect(isAllowedPublicCall('GET', 'ruc/20100070971')).toBe(true)
    expect(isAllowedPublicCall('POST', 'signups')).toBe(true)
    expect(isAllowedPublicCall('PATCH', `signups/${token}`)).toBe(true)
    expect(isAllowedPublicCall('POST', `signups/${token}/complete`)).toBe(true)
    expect(isAllowedPublicCall('POST', 'leads')).toBe(true)
    expect(isAllowedPublicCall('GET', 'demo-slots')).toBe(true)
    expect(isAllowedPublicCall('POST', `demo-bookings/${token}/cancel`)).toBe(true)
    expect(isAllowedPublicCall('GET', 'catalog/../../platform/tenants')).toBe(false)
    expect(isAllowedPublicCall('DELETE', 'leads')).toBe(false)
    expect(isAllowedPublicCall('GET', 'leads')).toBe(false)
    expect(isAllowedPublicCall('POST', 'ruc/123')).toBe(false)
  })

  it('lee el código, la regla y los campos del error de la API', () => {
    const err = parseError(422, { error: { code: 'validation_failed', details: [{ field: 'verification_code', message: 'Código incorrecto' }] } })
    expect(err).toEqual({ code: 'validation_failed', rule: undefined, fields: { verification_code: 'Código incorrecto' } })
    expect(parseError(409, { error: { code: 'business_rule_violated', meta: { rule: 'slot_unavailable' } } }).rule).toBe('slot_unavailable')
    expect(parseError(502, null).code).toBe('upstream_unavailable')
  })
})

describe('WEB-11 · popups y consentimiento', () => {
  const popup = { id: 'p1', trigger: 'time' as const, trigger_value: 5, pages: ['/blog/*'], excluded_pages: ['/registro', '/registro/*', '/pago', '/pago/*'], device: 'all' as const, frequency_days: 7, locale: null, title: 't', body: 'b', cta_label: null, cta_href: null }

  it('solo en las páginas de la regla y nunca en el registro ni el pago', () => {
    expect(popupApplies(popup, '/blog/cts', 'es', false)).toBe(true)
    expect(popupApplies(popup, '/precios', 'es', false)).toBe(false)
    expect(popupApplies({ ...popup, pages: [] }, '/registro', 'es', false)).toBe(false)
    expect(popupApplies({ ...popup, pages: [], excluded_pages: [] }, '/pago/confirmar', 'es', false)).toBe(false)
    expect(popupApplies({ ...popup, device: 'desktop' }, '/blog', 'es', true)).toBe(false)
    expect(popupApplies({ ...popup, locale: 'en' }, '/blog', 'es', false)).toBe(false)
    expect(bareSitePath('/en/precios')).toBe('/precios')
    expect(bareSitePath('/precios')).toBe('/precios')
  })

  it('la elección vence con la versión de la política o con los días configurados', () => {
    const cookies = { policy_version: 'v2', consent_days: 10, categories: { analytics: true, marketing: false } }
    const now = Date.UTC(2026, 11, 20)
    expect(consentValid(null, cookies, now)).toBe(false)
    expect(consentValid({ v: 'v2', analytics: true, marketing: false, at: now - 86400000 }, cookies, now)).toBe(true)
    expect(consentValid({ v: 'v1', analytics: true, marketing: false, at: now }, cookies, now)).toBe(false)
    expect(consentValid({ v: 'v2', analytics: true, marketing: false, at: now - 11 * 86400000 }, cookies, now)).toBe(false)
  })
})

describe('WEB-8 · WEB-9 · WEB-12 · contenido editorial', () => {
  it('el puente permite solo las rutas nuevas del sitio', () => {
    expect(isAllowedPublicCall('POST', 'complaints')).toBe(true)
    expect(isAllowedPublicCall('POST', 'chat/messages')).toBe(true)
    expect(isAllowedPublicCall('GET', 'articles/cts/comments')).toBe(true)
    expect(isAllowedPublicCall('POST', 'newsletter-subscriptions/abcdefghijklmnopqrstuvwxyz/confirm')).toBe(true)
    expect(isAllowedPublicCall('GET', 'complaints')).toBe(false)
    expect(isAllowedPublicCall('POST', 'articles/../comments')).toBe(false)
  })

  it('cada solución enlaza a un producto y tiene título y resumen propios; los artículos traen fecha de actualización', () => {
    expect(SOLUTIONS.length).toBe(13)
    expect(new Set(SOLUTIONS.map((p) => p.title)).size).toBe(SOLUTIONS.length)
    for (const p of SOLUTIONS) {
      expect(p.product).not.toBeNull()
      expect(p.summary.length).toBeGreaterThan(20)
      expect(siblings(p).length).toBe(3)
    }
    for (const a of ARTICLES) expect(a.updated_on).toMatch(/^\d{4}-\d{2}-\d{2}$/)
    expect(LEGAL_DOCS.map((d) => d.slug)).toEqual(['terminos', 'privacidad', 'cookies', 'tratamiento-de-datos'])
    expect(markValidation('Dato [validar: art. 1].')).toBe('Dato*.')
    expect(hasPending([{ type: 'p', text: '[RUC por definir]' }])).toBe(true)
  })

  it('el sitemap no incluye documentos ni artículos en revisión', () => {
    const urls = sitemap().map((e) => e.url)
    expect(urls.some((u) => u.endsWith('/soluciones/legajo-digital'))).toBe(true)
    for (const a of ARTICLES) expect(urls.some((u) => u.endsWith(`/blog/${a.slug}`))).toBe(articleIndexable(a))
    expect(urls.some((u) => u.includes('/legal/terminos'))).toBe(false)
  })
})
