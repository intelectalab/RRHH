import { apiBase } from './catalog'

/**
 * WEB-11 · Ajustes del sitio que se cambian desde la consola (GET /api/v1/public/site-settings): política de cookies,
 * identificadores de medición (se cargan solo con consentimiento), popups activos, chatbot y prueba social.
 */
export type SitePopup = {
  id: string
  trigger: 'exit' | 'scroll' | 'time'
  trigger_value: number
  pages: string[]
  excluded_pages: string[]
  device: 'all' | 'desktop' | 'mobile'
  frequency_days: number
  locale: string | null
  title: string
  body: string
  cta_label: string | null
  cta_href: string | null
}

export type SiteSettings = {
  cookies: { policy_version: string; consent_days: number; categories: { analytics: boolean; marketing: boolean } }
  measurement: { ga4_id: string | null; meta_pixel_id: string | null }
  chatbot: { enabled: boolean; greeting: Record<string, string | null> | null; whatsapp_number: string | null }
  social_proof: { enabled: boolean }
  popups: SitePopup[]
}

export type Testimonial = {
  id: string
  kind: 'testimonial' | 'logo' | 'figure'
  client_name: string
  quote: string | null
  author_name: string | null
  author_role: string | null
  logo_url: string | null
  figure_value: string | null
  figure_label: string | null
}

/** Se lee en el servidor y se refresca cada minuto. Si la API no responde, el sitio sigue sin popups ni chatbot. */
export async function fetchSiteSettings(): Promise<SiteSettings | null> {
  try {
    const res = await fetch(`${apiBase()}/v1/public/site-settings`, { next: { revalidate: 60 }, headers: { Accept: 'application/json' } })
    if (!res.ok) return null
    return ((await res.json()) as { data: SiteSettings }).data
  } catch {
    return null
  }
}

export async function fetchTestimonials(lang: string): Promise<Testimonial[]> {
  try {
    const res = await fetch(`${apiBase()}/v1/public/testimonials?locale=${encodeURIComponent(lang)}`, { next: { revalidate: 300 }, headers: { Accept: 'application/json' } })
    if (!res.ok) return []
    return ((await res.json()) as { data: Testimonial[] }).data
  } catch {
    return []
  }
}

/** ¿La regla de páginas admite esta ruta? Admite «*» al final («/blog/*»). Rutas sin prefijo de idioma. */
export function pathMatches(pattern: string, path: string): boolean {
  if (pattern.endsWith('/*')) {
    const base = pattern.slice(0, -2)
    return path === base || path.startsWith(`${base}/`)
  }
  return pattern === path
}

/** WEB-11 · ¿Se puede mostrar el popup en esta ruta y dispositivo? Nunca en el registro ni en el pago. */
export function popupApplies(popup: SitePopup, path: string, lang: string, mobile: boolean): boolean {
  if (/^\/(registro|pago)(\/|$)/.test(path)) return false
  if (popup.locale && popup.locale !== lang) return false
  if (popup.device === 'mobile' && !mobile) return false
  if (popup.device === 'desktop' && mobile) return false
  if (popup.excluded_pages.some((p) => pathMatches(p, path))) return false
  return popup.pages.length === 0 || popup.pages.some((p) => pathMatches(p, path))
}

/** Quita el prefijo de idioma de la ruta del navegador («/en/precios» → «/precios»). */
export function bareSitePath(pathname: string): string {
  const m = pathname.match(/^\/(en|pt|es)(\/.*)?$/)
  return m ? (m[2] ?? '/') : pathname
}

export type Consent = { v: string; analytics: boolean; marketing: boolean; at: number }

/** La elección vale mientras no cambie la versión de la política y no pasen los días configurados. */
export function consentValid(consent: Consent | null, settings: SiteSettings['cookies'], now: number): boolean {
  if (!consent) return false
  return consent.v === settings.policy_version && now - consent.at < settings.consent_days * 86400000
}
