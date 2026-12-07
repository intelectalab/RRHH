import { headers } from 'next/headers'
import { resolveLocale, type Locale } from '@/lib/i18n'

/** ATS-3 · Datos del portal público de empleos, leídos en el servidor para que los buscadores vean la página completa. */

export type Money = { amount: string; currency: string }
export type SalaryRange = { min: Money | null; max: Money | null } | null
export type CareerJob = {
  slug: string
  url_path: string
  title: string
  location: string | null
  modality: 'onsite' | 'remote' | 'hybrid' | null
  employment_kind: string | null
  summary: string | null
  published_at: string | null
  closes_at: string | null
  salary_range: SalaryRange
}
export type CareerSite = { name: string; title: string; intro: string | null; branding: { primary_color?: string; logo_url?: string; cover_url?: string } }
export type CareerPortal = { site: CareerSite; jobs: CareerJob[]; filters: { sites: Array<{ id: string; name: string }>; modalities: string[] } }
export type CareerJobDetail = CareerJob & {
  description: string | null
  requirements: string | null
  benefits: string | null
  seo: { title: string; description: string | null }
  structured_data: Record<string, unknown>
  site: CareerSite
}

/** Llama a la API pública con el host de la petición: la organización sale del host (X-Forwarded-Host). */
async function fetchPublic<T>(path: string): Promise<T | null> {
  const h = await headers()
  const host = h.get('x-forwarded-host') ?? h.get('host') ?? ''
  const base = process.env.API_INTERNAL_URL ?? process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8000/api'
  const res = await fetch(`${base}/v1${path}`, { headers: { Accept: 'application/json', 'X-Forwarded-Host': host }, next: { revalidate: 60 } })
  if (!res.ok) return null
  const body = (await res.json()) as { data: T }
  return body.data
}

export async function loadPortal(query: { q?: string; modality?: string; site_id?: string }): Promise<CareerPortal | null> {
  const params = new URLSearchParams()
  for (const [k, v] of Object.entries(query)) if (v) params.set(k, v)
  const qs = params.toString()
  return fetchPublic<CareerPortal>(`/public/careers${qs ? `?${qs}` : ''}`)
}

export async function loadJob(slug: string): Promise<CareerJobDetail | null> {
  if (!/^[a-z0-9-]{1,200}$/.test(slug)) return null
  return fetchPublic<CareerJobDetail>(`/public/careers/jobs/${slug}`)
}

export async function requestLocale(): Promise<Locale> {
  const h = await headers()
  return resolveLocale(h.get('accept-language'))
}

/** Rango salarial legible con el formato del idioma (el monto viene de la API; aquí solo se formatea). */
export function salaryText(range: SalaryRange, locale: Locale): string | null {
  if (!range) return null
  const fmt = (m: Money) => new Intl.NumberFormat(locale === 'en' ? 'en-US' : locale === 'pt' ? 'pt-BR' : 'es-PE', { style: 'currency', currency: m.currency, maximumFractionDigits: 0 }).format(Number(m.amount))
  if (range.min && range.max) return `${fmt(range.min)} – ${fmt(range.max)}`
  return range.min ? fmt(range.min) : range.max ? fmt(range.max) : null
}
