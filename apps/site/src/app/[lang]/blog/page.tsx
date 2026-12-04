import Link from 'next/link'
import type { Metadata } from 'next'
import { JsonLd } from '@/components/Prose'
import { SiteShell } from '@/components/Shell'
import { NewsletterForm } from '@/components/WebForms'
import { fetchCatalog } from '@/lib/catalog'
import { content, fill, href, isLocale, type Locale } from '@/lib/i18n'
import { ARTICLES, breadcrumbLd, searchArticles } from '@/lib/pages'
import { spanishContentMetadata } from '@/lib/seo'

export const dynamic = 'force-dynamic'

type Params = Promise<{ lang: string }>
type Search = Promise<{ categoria?: string; tipo?: string; q?: string }>

export async function generateMetadata({ params }: { params: Params }): Promise<Metadata> {
  const { lang } = await params
  const t = content(lang)
  return spanishContentMetadata(lang, '/blog', t.meta.blog.title, t.meta.blog.description)
}

function dateText(lang: Locale, iso: string | null): string {
  return iso ? new Intl.DateTimeFormat(lang, { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`)) : ''
}

/** WEB-8 · Blog: categorías, tipo de contenido, buscador y suscripción al boletín. */
export default async function BlogPage({ params, searchParams }: { params: Params; searchParams: Search }) {
  const { lang: raw } = await params
  const lang: Locale = isLocale(raw) ? raw : 'es'
  const t = content(lang)
  const b = t.blog
  const sp = await searchParams
  const category = sp.categoria && sp.categoria in b.categories ? sp.categoria : null
  const type = sp.tipo && sp.tipo in b.types ? sp.tipo : null
  const q = (sp.q ?? '').slice(0, 100)
  const list = searchArticles(q, category, type)
  const catalog = await fetchCatalog()
  const categories = Array.from(new Set(ARTICLES.map((a) => a.category)))
  const link = (c: string | null) => `${href(lang, '/blog')}${c ? `?categoria=${c}` : ''}`

  return (
    <SiteShell lang={lang} catalog={catalog} path="/blog">
      <JsonLd data={breadcrumbLd(lang, [{ name: b.home, path: '/' }, { name: b.title, path: '/blog' }])} />
      <header className="page-h">
        <div className="wrap">
          <h1>{b.title}</h1>
          <p className="lead">{b.lead}</p>
          {lang !== 'es' && <p className="note">{b.spanish_only}</p>}
          <nav className="filters" aria-label={b.title}>
            <Link href={link(null)} aria-current={category === null ? 'true' : undefined}>{b.all}</Link>
            {categories.map((c) => (
              <Link key={c} href={link(c)} aria-current={category === c ? 'true' : undefined}>{b.categories[c as keyof typeof b.categories]}</Link>
            ))}
          </nav>
          <form className="search" action={href(lang, '/blog')} role="search">
            {category && <input type="hidden" name="categoria" value={category} />}
            <input className="in" name="q" defaultValue={q} maxLength={100} placeholder={b.search} aria-label={b.search} />
            <button type="submit" className="btn btn-line">{b.search_button}</button>
          </form>
        </div>
      </header>

      <div className="wrap body-grid">
        <div>
          {list.length === 0 && <p className="note">{b.none}</p>}
          <ul className="rows">
            {list.map((a) => (
              <li key={a.slug}>
                <p className="meta">{b.categories[a.category as keyof typeof b.categories]} {' · '} {b.types[a.type]}</p>
                <h3><Link href={href(lang, `/blog/${a.slug}`)}>{a.title}</Link></h3>
                <p>{a.description}</p>
                <p className="meta">{fill(b.by, { author: a.author })} {' · '} {fill(b.updated, { date: dateText(lang, a.updated_on) })} {' · '} {fill(b.reading, { n: a.reading_minutes })}</p>
              </li>
            ))}
          </ul>
        </div>
        <aside className="aside">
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
