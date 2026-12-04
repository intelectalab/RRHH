import Link from 'next/link'
import type { Metadata } from 'next'
import '../../home.css'
import { JsonLd } from '@/components/Prose'
import { SiteShell } from '@/components/Shell'
import { fetchCatalog } from '@/lib/catalog'
import { content, href, isLocale, type Locale } from '@/lib/i18n'
import { SOLUTIONS, breadcrumbLd } from '@/lib/pages'
import { spanishContentMetadata } from '@/lib/seo'

export const revalidate = 300

type Params = Promise<{ lang: string }>

export async function generateMetadata({ params }: { params: Params }): Promise<Metadata> {
  const { lang } = await params
  const t = content(lang)
  return spanishContentMetadata(lang, '/soluciones', t.meta.solutions.title, t.meta.solutions.description)
}

/** WEB-9 · Soluciones por industria y por proceso. */
export default async function SolutionsPage({ params }: { params: Params }) {
  const { lang: raw } = await params
  const lang: Locale = isLocale(raw) ? raw : 'es'
  const t = content(lang)
  const s = t.solutions
  const catalog = await fetchCatalog()
  const group = (kind: 'industry' | 'process') => SOLUTIONS.filter((p) => p.kind === kind)

  return (
    <SiteShell lang={lang} catalog={catalog} path="/soluciones">
      <JsonLd data={breadcrumbLd(lang, [{ name: t.blog.home, path: '/' }, { name: t.footer_more.solutions, path: '/soluciones' }])} />
      <header className="page-h">
        <div className="wrap">
          <h1>{s.title}</h1>
          <p className="lead">{s.lead}</p>
          {lang !== 'es' && <p className="note">{s.spanish_only}</p>}
        </div>
      </header>
      <section className="sec-sm">
        <div className="wrap cols">
          {(['industry', 'process'] as const).map((kind) => (
            <div key={kind}>
              <h2 className="hs-h hs-h-sm">{kind === 'industry' ? s.industries : s.processes}</h2>
              <ul className="rows">
                {group(kind).map((p) => (
                  <li key={p.slug}>
                    <h3><Link href={href(lang, `/soluciones/${p.slug}`)}>{p.name}</Link></h3>
                    <p>{p.summary}</p>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </div>
      </section>
    </SiteShell>
  )
}
