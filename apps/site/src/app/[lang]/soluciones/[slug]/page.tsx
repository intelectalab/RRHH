import Link from 'next/link'
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'
import '../../../home.css'
import { Faq } from '@/components/Blocks'
import { Crumbs, JsonLd, Prose } from '@/components/Prose'
import { SiteShell } from '@/components/Shell'
import { fetchCatalog, productBySlug } from '@/lib/catalog'
import { LOCALES, content, fill, href, isLocale, type Locale } from '@/lib/i18n'
import { SOLUTIONS, breadcrumbLd, faqLd, siblings, softwareLd, solutionBySlug } from '@/lib/pages'
import { siteUrl, spanishContentMetadata } from '@/lib/seo'

export const revalidate = 300
export const dynamicParams = false

export function generateStaticParams() {
  return LOCALES.flatMap((lang) => SOLUTIONS.map((p) => ({ lang, slug: p.slug })))
}

type Params = Promise<{ lang: string; slug: string }>

export async function generateMetadata({ params }: { params: Params }): Promise<Metadata> {
  const { lang, slug } = await params
  const p = solutionBySlug(slug)
  if (!p) return {}
  return spanishContentMetadata(lang, `/soluciones/${slug}`, `${p.name} · GestiaHR`, p.summary)
}

/**
 * WEB-9 · Página por proceso o industria: título, descripción y canónica propios, datos estructurados
 * (SoftwareApplication, FAQPage, BreadcrumbList), enlace a su producto y a sus páginas hermanas.
 */
export default async function SolutionPage({ params }: { params: Params }) {
  const { lang: raw, slug } = await params
  const lang: Locale = isLocale(raw) ? raw : 'es'
  const t = content(lang)
  const s = t.solutions
  const page = solutionBySlug(slug)
  if (!page) notFound()
  const catalog = await fetchCatalog()
  const product = page.product ? productBySlug(catalog, page.product) : null
  const productName = product?.name ?? (page.product ? t.products[page.product as keyof typeof t.products]?.headline : null)
  const crumbs = [{ name: t.blog.home, path: '/' }, { name: t.footer_more.solutions, path: '/soluciones' }, { name: page.name, path: `/soluciones/${page.slug}` }]
  const ld: Record<string, unknown>[] = [softwareLd(`GestiaHR · ${page.name}`, page.summary, `${siteUrl()}${href('es', `/soluciones/${page.slug}`)}`), breadcrumbLd(lang, crumbs)]
  if (page.faq.length > 0) ld.push(faqLd(page.faq))

  return (
    <SiteShell lang={lang} catalog={catalog} path={`/soluciones/${page.slug}`}>
      <JsonLd data={ld} />
      <header className="page-h">
        <div className="wrap">
          <Crumbs lang={lang} items={crumbs} />
          <h1>{page.title}</h1>
          <p className="lead">{page.lead}</p>
          {lang !== 'es' && <p className="note">{s.spanish_only}</p>}
          <div className="hx-ctas">
            <Link className="btn btn-primary" href={href(lang, '/registro')}>{t.nav.trial}</Link>
            <Link className="btn btn-line" href={href(lang, '/demo')}>{t.nav.demo}</Link>
          </div>
        </div>
      </header>
      <div className="wrap body-grid">
        <Prose blocks={page.blocks} />
        <aside className="aside">
          {page.product && (
            <div>
              <h2>{productName}</h2>
              <Link className="link" href={href(lang, `/${page.product}`)}>{fill(s.product_link, { product: productName ?? page.product })}</Link>
            </div>
          )}
          <div>
            <h2>{s.siblings}</h2>
            <ul className="rows" style={{ marginTop: 8 }}>
              {siblings(page).map((o) => <li key={o.slug}><h3 style={{ fontSize: 16 }}><Link href={href(lang, `/soluciones/${o.slug}`)}>{o.name}</Link></h3></li>)}
            </ul>
          </div>
        </aside>
      </div>
      {page.faq.length > 0 && <Faq title={s.faq} items={page.faq} />}
      <section className="hclose">
        <div className="wrap hclose-in">
          <div>
            <h2>{s.cta_title}</h2>
            <p>{s.cta_text}</p>
          </div>
          <Link className="btn btn-white btn-lg" href={href(lang, '/registro')}>{t.nav.trial}</Link>
        </div>
      </section>
    </SiteShell>
  )
}
