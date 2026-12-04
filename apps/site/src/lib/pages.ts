import blogEs from '@/content/blog.es.json'
import legalEs from '@/content/legal.es.json'
import solutionsEs from '@/content/solutions.es.json'
import { href } from './i18n'
import { siteUrl } from './seo'

/**
 * WEB-8 · WEB-9 · WEB-12 · Contenido editorial versionado del sitio (CMS en archivos, como WEB-1): páginas por
 * proceso e industria, artículos del blog y documentos legales. Por ahora se publican en español (el mercado y la
 * norma son peruanos); en inglés y portugués las rutas avisan y enlazan a la versión en español.
 */
export type Block = { type: 'h2' | 'h3' | 'p'; text: string } | { type: 'ul'; items: string[] }
export type SolutionPage = {
  slug: string
  kind: 'process' | 'industry'
  product: string | null
  name: string
  title: string
  lead: string
  summary: string
  blocks: Block[]
  faq: { q: string; a: string }[]
}
export type Article = {
  slug: string
  title: string
  description: string
  category: string
  type: 'guide' | 'article' | 'template' | 'normative'
  author: string
  reading_minutes: number
  published_on: string | null
  updated_on: string | null
  solution: string | null
  featured: boolean
  blocks: Block[]
}
export type LegalDoc = { slug: string; title: string; updated: string | null; blocks: Block[] }

export const SOLUTIONS = solutionsEs.pages as SolutionPage[]
export const ARTICLES = blogEs.articles as Article[]
export const LEGAL_DOCS = legalEs.docs as LegalDoc[]
export const CONTENT_LOCALE = 'es'

const VALIDATE = /\s*\[validar[^\]]*\]/g
const PENDING = /\[[^\]]*por definir[^\]]*\]/

function texts(blocks: Block[]): string[] {
  return blocks.flatMap((b) => (b.type === 'ul' ? b.items : [b.text]))
}

/** Un texto con «[validar]» se publica con un asterisco y la nota de revisión. */
export function needsValidation(blocks: Block[]): boolean {
  return texts(blocks).some((x) => /\[validar/.test(x))
}

/** Un documento con datos «[… por definir]» todavía no rige: se muestra con aviso y no se indexa. */
export function hasPending(blocks: Block[]): boolean {
  return texts(blocks).some((x) => PENDING.test(x))
}

export function markValidation(text: string): string {
  return text.replace(VALIDATE, '*')
}

/** Lo que el buscador del sitio puede indexar: sin pendientes de revisión legal ni datos por definir. */
export function articleIndexable(a: Article): boolean {
  return !needsValidation(a.blocks)
}

export function solutionBySlug(slug: string): SolutionPage | null {
  return SOLUTIONS.find((p) => p.slug === slug) ?? null
}

export function articleBySlug(slug: string): Article | null {
  return ARTICLES.find((a) => a.slug === slug) ?? null
}

export function legalBySlug(slug: string): LegalDoc | null {
  return LEGAL_DOCS.find((d) => d.slug === slug) ?? null
}

/** Artículos relacionados: misma categoría o misma solución primero, luego los más recientes. */
export function related(a: Article, limit = 3): Article[] {
  const score = (o: Article) => (o.category === a.category ? 2 : 0) + (o.solution && o.solution === a.solution ? 1 : 0)
  return ARTICLES.filter((o) => o.slug !== a.slug).sort((x, y) => score(y) - score(x) || (y.updated_on ?? '').localeCompare(x.updated_on ?? '')).slice(0, limit)
}

/** Páginas hermanas: las del mismo producto (o del mismo tipo) primero. */
export function siblings(p: SolutionPage, limit = 3): SolutionPage[] {
  const score = (o: SolutionPage) => (o.product === p.product ? 2 : 0) + (o.kind === p.kind ? 1 : 0)
  return SOLUTIONS.filter((o) => o.slug !== p.slug).sort((x, y) => score(y) - score(x)).slice(0, limit)
}

export function solutionsForProduct(product: string): SolutionPage[] {
  return SOLUTIONS.filter((p) => p.kind === 'process' && p.product === product)
}

export function searchArticles(q: string, category: string | null, type: string | null): Article[] {
  const norm = (s: string) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()
  const words = norm(q).split(/\s+/).filter((w) => w.length > 2)
  return ARTICLES.filter((a) => (!category || a.category === category) && (!type || a.type === type))
    .filter((a) => words.length === 0 || words.every((w) => norm(`${a.title} ${a.description} ${texts(a.blocks).join(' ')}`).includes(w)))
}

// ── Datos estructurados (WEB-9) ────────────────────────────────────────────────

export function organizationLd(): Record<string, unknown> {
  return { '@context': 'https://schema.org', '@type': 'Organization', name: 'GestiaHR', url: siteUrl(), logo: `${siteUrl()}/logo-gestiahr.svg` }
}

export function softwareLd(name: string, description: string, url: string): Record<string, unknown> {
  return { '@context': 'https://schema.org', '@type': 'SoftwareApplication', name, description, url, applicationCategory: 'BusinessApplication', operatingSystem: 'Web' }
}

export function productLd(name: string, description: string, url: string): Record<string, unknown> {
  return { '@context': 'https://schema.org', '@type': 'Product', name, description, url, brand: { '@type': 'Brand', name: 'GestiaHR' } }
}

export function faqLd(items: { q: string; a: string }[]): Record<string, unknown> {
  return { '@context': 'https://schema.org', '@type': 'FAQPage', mainEntity: items.map((i) => ({ '@type': 'Question', name: i.q, acceptedAnswer: { '@type': 'Answer', text: i.a } })) }
}

export function articleLd(a: Article, lang: string): Record<string, unknown> {
  const url = `${siteUrl()}${href(lang, `/blog/${a.slug}`)}`
  return {
    '@context': 'https://schema.org', '@type': 'Article', headline: a.title, description: a.description, url, mainEntityOfPage: url,
    datePublished: a.published_on, dateModified: a.updated_on ?? a.published_on, inLanguage: CONTENT_LOCALE,
    author: { '@type': 'Organization', name: a.author }, publisher: organizationLd(),
  }
}

export function breadcrumbLd(lang: string, items: { name: string; path: string }[]): Record<string, unknown> {
  return {
    '@context': 'https://schema.org', '@type': 'BreadcrumbList',
    itemListElement: items.map((it, i) => ({ '@type': 'ListItem', position: i + 1, name: it.name, item: `${siteUrl()}${href(lang, it.path)}` })),
  }
}
