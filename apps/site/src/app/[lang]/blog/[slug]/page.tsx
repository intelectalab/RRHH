import Link from 'next/link'
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'
import { Crumbs, JsonLd, Prose } from '@/components/Prose'
import { SiteShell } from '@/components/Shell'
import { Comments, NewsletterForm } from '@/components/WebForms'
import { fetchCatalog } from '@/lib/catalog'
import { LOCALES, content, fill, href, isLocale, type Locale } from '@/lib/i18n'
import { ARTICLES, articleBySlug, articleIndexable, articleLd, breadcrumbLd, needsValidation, related, solutionBySlug } from '@/lib/pages'
import { spanishContentMetadata } from '@/lib/seo'

export const revalidate = 300
export const dynamicParams = false

export function generateStaticParams() {
  return LOCALES.flatMap((lang) => ARTICLES.map((a) => ({ lang, slug: a.slug })))
}

type Params = Promise<{ lang: string; slug: string }>

export async function generateMetadata({ params }: { params: Params }): Promise<Metadata> {
  const { lang, slug } = await params
  const a = articleBySlug(slug)
  if (!a) return {}
  return spanishContentMetadata(lang, `/blog/${slug}`, `${a.title} · GestiaHR`, a.description, articleIndexable(a))
}

/** WEB-8 · Artículo: fecha de actualización, autor, artículos relacionados, comentarios moderados y boletín. */
export default async function ArticlePage({ params }: { params: Params }) {
  const { lang: raw, slug } = await params
  const lang: Locale = isLocale(raw) ? raw : 'es'
  const t = content(lang)
  const b = t.blog
  const a = articleBySlug(slug)
  if (!a) notFound()
  const catalog = await fetchCatalog()
  const solution = a.solution ? solutionBySlug(a.solution) : null
  const crumbs = [{ name: b.home, path: '/' }, { name: b.title, path: '/blog' }, { name: a.title, path: `/blog/${a.slug}` }]
  const date = (iso: string | null) => (iso ? new Intl.DateTimeFormat(lang, { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`)) : '')

  return (
    <SiteShell lang={lang} catalog={catalog} path={`/blog/${a.slug}`}>
      <JsonLd data={[articleLd(a, 'es'), breadcrumbLd(lang, crumbs)]} />
      <header className="page-h">
        <div className="wrap">
          <Crumbs lang={lang} items={crumbs} />
          <h1>{a.title}</h1>
          <p className="lead">{a.description}</p>
          <p className="meta">
            <span>{b.categories[a.category as keyof typeof b.categories]} {' · '} {b.types[a.type]}</span>
            <span>{fill(b.by, { author: a.author })}</span>
            <span><time dateTime={a.updated_on ?? undefined}>{fill(b.updated, { date: date(a.updated_on) })}</time></span>
            <span>{fill(b.reading, { n: a.reading_minutes })}</span>
          </p>
          {lang !== 'es' && <p className="note">{b.spanish_only}</p>}
        </div>
      </header>
      <div className="wrap body-grid">
        <article>
          {needsValidation(a.blocks) && <p className="notice">{b.review_note}</p>}
          <Prose blocks={a.blocks} />
          {solution && <p style={{ marginTop: 28 }}><Link className="link" href={href(lang, `/soluciones/${solution.slug}`)}>{b.solution_link}{': '}{solution.name}</Link></p>}
          <Comments lang={lang} t={t} slug={a.slug} />
        </article>
        <aside className="aside">
          <div>
            <h2>{b.related}</h2>
            <ul className="rows" style={{ marginTop: 8 }}>
              {related(a).map((r) => (
                <li key={r.slug}><h3 style={{ fontSize: 16 }}><Link href={href(lang, `/blog/${r.slug}`)}>{r.title}</Link></h3></li>
              ))}
            </ul>
          </div>
          <div>
            <h2>{t.newsletter.title}</h2>
            <p>{t.newsletter.text}</p>
            <NewsletterForm lang={lang} t={t} />
          </div>
        </aside>
      </div>
    </SiteShell>
  )
}
