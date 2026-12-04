import type { Metadata } from 'next'
import { SiteShell } from '@/components/Shell'
import { ComplaintForm } from '@/components/WebForms'
import { fetchCatalog } from '@/lib/catalog'
import { content, isLocale, type Locale } from '@/lib/i18n'
import { pageMetadata } from '@/lib/seo'

export const dynamic = 'force-dynamic'

type Params = Promise<{ lang: string }>

export async function generateMetadata({ params }: { params: Params }): Promise<Metadata> {
  const { lang } = await params
  const t = content(lang)
  return pageMetadata(lang, '/libro-de-reclamaciones', t.meta.complaints.title, t.meta.complaints.description)
}

/**
 * WEB-12 · Libro de reclamaciones virtual. Los datos del proveedor (razón social, RUC y domicilio) salen de la
 * configuración del despliegue (SITE_LEGAL_NAME, SITE_LEGAL_RUC, SITE_LEGAL_ADDRESS); el plazo de respuesta, del
 * parámetro legal de la plataforma.
 */
export default async function ComplaintsPage({ params }: { params: Params }) {
  const { lang: raw } = await params
  const lang: Locale = isLocale(raw) ? raw : 'es'
  const t = content(lang)
  const c = t.complaints
  const catalog = await fetchCatalog()
  const provider = [process.env.SITE_LEGAL_NAME, process.env.SITE_LEGAL_RUC && `RUC ${process.env.SITE_LEGAL_RUC}`, process.env.SITE_LEGAL_ADDRESS].filter(Boolean).join(' · ')
  const today = new Intl.DateTimeFormat(lang, { dateStyle: 'long', timeZone: 'America/Lima' }).format(new Date())
  const currencies = Array.from(new Set([...(catalog?.plans ?? []).map((p) => p.price?.currency).filter((x): x is string => Boolean(x)), 'PEN']))

  return (
    <SiteShell lang={lang} catalog={catalog} path="/libro-de-reclamaciones">
      <header className="page-h">
        <div className="wrap">
          <h1>{c.title}</h1>
          <p className="lead">{c.text}</p>
          <div className="lr-head">
            <span><b>{c.date}</b>{': '}{today}</span>
            {provider !== '' && <span><b>{c.provider}</b>{': '}{provider}</span>}
          </div>
        </div>
      </header>
      <section className="sec-sm">
        <div className="wrap narrow">
          <ComplaintForm lang={lang} t={t} currencies={currencies} />
        </div>
      </section>
    </SiteShell>
  )
}
