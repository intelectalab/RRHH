import Link from 'next/link'
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'
import { Crumbs, JsonLd, Prose } from '@/components/Prose'
import { SiteShell } from '@/components/Shell'
import { PrintButton } from '@/components/SiteExtras'
import { fetchCatalog } from '@/lib/catalog'
import { LOCALES, content, fill, href, isLocale, type Locale } from '@/lib/i18n'
import { LEGAL_DOCS, breadcrumbLd, hasPending, legalBySlug, needsValidation } from '@/lib/pages'
import { spanishContentMetadata } from '@/lib/seo'

export const revalidate = 3600
export const dynamicParams = false

export function generateStaticParams() {
  return LOCALES.flatMap((lang) => LEGAL_DOCS.map((d) => ({ lang, slug: d.slug })))
}

type Params = Promise<{ lang: string; slug: string }>

export async function generateMetadata({ params }: { params: Params }): Promise<Metadata> {
  const { lang, slug } = await params
  const doc = legalBySlug(slug)
  if (!doc) return {}
  return spanishContentMetadata(lang, `/legal/${slug}`, `${doc.title} · GestiaHR`, doc.title, !hasPending(doc.blocks))
}

/**
 * WEB-12 · Términos, privacidad, cookies y acuerdo de tratamiento de datos, con su fecha de actualización y descarga
 * en PDF (imprimir o guardar como PDF). Rigen en español; mientras tengan datos por definir, se muestran con aviso y
 * no se indexan.
 */
export default async function LegalPage({ params }: { params: Params }) {
  const { lang: raw, slug } = await params
  const lang: Locale = isLocale(raw) ? raw : 'es'
  const t = content(lang)
  const doc = legalBySlug(slug)
  if (!doc) notFound()
  const catalog = await fetchCatalog()
  const crumbs = [{ name: t.blog.home, path: '/' }, { name: t.legal.title, path: `/legal/${doc.slug}` }, { name: doc.title, path: `/legal/${doc.slug}` }]

  return (
    <SiteShell lang={lang} catalog={catalog} path={`/legal/${doc.slug}`}>
      <JsonLd data={breadcrumbLd(lang, [crumbs[0], crumbs[2]])} />
      <header className="page-h">
        <div className="wrap">
          <Crumbs lang={lang} items={[crumbs[0], crumbs[2]]} />
          <h1>{doc.title}</h1>
          {doc.updated && <p className="meta">{fill(t.legal.updated, { date: doc.updated })}</p>}
          {lang !== 'es' && <p className="note">{t.legal.spanish_only} <Link className="link" href={href('es', `/legal/${doc.slug}`)}>{doc.title}</Link></p>}
          {hasPending(doc.blocks) && <p className="notice">{t.legal.pending_note}</p>}
        </div>
      </header>
      <div className="wrap body-grid">
        <div>
          <Prose blocks={doc.blocks} />
          {needsValidation(doc.blocks) && <p className="note">{t.legal.validate_note}</p>}
        </div>
        <aside className="aside">
          <PrintButton label={t.legal.print} />
          <ul className="rows" style={{ marginTop: 0 }}>
            {LEGAL_DOCS.filter((d) => d.slug !== doc.slug).map((d) => <li key={d.slug}><Link href={href(lang, `/legal/${d.slug}`)}>{d.title}</Link></li>)}
            <li><Link href={href(lang, '/libro-de-reclamaciones')}>{t.complaints.footer}</Link></li>
          </ul>
        </aside>
      </div>
    </SiteShell>
  )
}
