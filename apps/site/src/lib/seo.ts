import type { Metadata } from 'next'
import { DEFAULT_LOCALE, LOCALES, href } from './i18n'

/**
 * WEB-1 · Solo producción se indexa. Cualquier otro entorno (prueba, local) responde noindex en todas sus páginas,
 * además del encabezado X-Robots-Tag que pone el middleware y del robots.txt que lo prohíbe todo.
 */
export function isIndexable(): boolean {
  return process.env.SITE_ENV === 'production'
}

export function siteUrl(): string {
  return (process.env.SITE_URL ?? 'https://gestiahr.com').replace(/\/$/, '')
}

export function pageMetadata(lang: string, path: string, title: string, description: string): Metadata {
  const languages = Object.fromEntries(LOCALES.map((l) => [l, `${siteUrl()}${href(l, path)}`]))
  return {
    title,
    description,
    metadataBase: new URL(siteUrl()),
    alternates: { canonical: `${siteUrl()}${href(lang, path)}`, languages: { ...languages, 'x-default': `${siteUrl()}${href(DEFAULT_LOCALE, path)}` } },
    openGraph: { title, description, url: `${siteUrl()}${href(lang, path)}`, siteName: 'GestiaHR', type: 'website', images: ['/og-gestiahr.png'] },
    robots: isIndexable() ? { index: true, follow: true } : { index: false, follow: false },
  }
}

/**
 * WEB-8 · WEB-9 · WEB-12 · Contenido que solo existe en español: la canónica apunta siempre a la versión en español y
 * las otras rutas de idioma no se indexan (no duplican contenido). Un documento en revisión tampoco se indexa.
 */
export function spanishContentMetadata(lang: string, path: string, title: string, description: string, indexable = true): Metadata {
  const base = pageMetadata(lang, path, title, description)
  const canonical = `${siteUrl()}${href(DEFAULT_LOCALE, path)}`
  const index = indexable && lang === DEFAULT_LOCALE && isIndexable()
  return {
    ...base,
    alternates: { canonical, languages: { [DEFAULT_LOCALE]: canonical, 'x-default': canonical } },
    openGraph: { ...base.openGraph, url: canonical, type: 'article' },
    robots: index ? { index: true, follow: true } : { index: false, follow: true },
  }
}
