import type { MetadataRoute } from 'next'
import { PRODUCT_SLUGS } from '@/lib/catalog'
import { LOCALES, href } from '@/lib/i18n'
import { ARTICLES, LEGAL_DOCS, SOLUTIONS, articleIndexable, hasPending } from '@/lib/pages'
import { siteUrl } from '@/lib/seo'

const PAGES = ['/', '/suite', '/precios', '/demo', '/contacto', '/partners', '/desarrolladores', '/libro-de-reclamaciones', ...PRODUCT_SLUGS.map((s) => `/${s}`)]

/**
 * WEB-9 · Solo páginas publicadas e indexables. Las traducidas llevan sus alternativas por idioma; el contenido que
 * solo existe en español (blog, soluciones y legales) va con su URL en español. Los artículos y documentos en
 * revisión legal quedan fuera hasta que se completen.
 */
export default function sitemap(): MetadataRoute.Sitemap {
  const translated = PAGES.map((path) => ({
    url: `${siteUrl()}${href('es', path)}`,
    alternates: { languages: Object.fromEntries(LOCALES.map((l) => [l, `${siteUrl()}${href(l, path)}`])) },
  }))
  const spanish = [
    { path: '/blog', modified: undefined as string | undefined },
    { path: '/soluciones', modified: undefined },
    ...SOLUTIONS.map((p) => ({ path: `/soluciones/${p.slug}`, modified: undefined })),
    ...ARTICLES.filter(articleIndexable).map((a) => ({ path: `/blog/${a.slug}`, modified: a.updated_on ?? undefined })),
    ...LEGAL_DOCS.filter((d) => !hasPending(d.blocks)).map((d) => ({ path: `/legal/${d.slug}`, modified: undefined })),
  ].map((p) => ({ url: `${siteUrl()}${href('es', p.path)}`, ...(p.modified ? { lastModified: p.modified } : {}) }))
  return [...translated, ...spanish]
}
