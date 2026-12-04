import type { Metadata } from 'next'
import { LaborCostSimulator } from '@/components/LaborCostSimulator'
import { SiteShell } from '@/components/Shell'
import { fetchCatalog } from '@/lib/catalog'
import { content, isLocale, type Locale } from '@/lib/i18n'
import { pageMetadata } from '@/lib/seo'

/** PRV-5 · Simulador público de costo laboral: los cálculos los hace la API con el motor de planilla. */
export const revalidate = 60

export async function generateMetadata({ params }: { params: Promise<{ lang: string }> }): Promise<Metadata> {
  const { lang } = await params
  const t = content(lang)
  return pageMetadata(lang, '/simulador', t.meta.simulator.title, t.meta.simulator.description)
}

export default async function Page({ params }: { params: Promise<{ lang: string }> }) {
  const { lang: raw } = await params
  const lang: Locale = isLocale(raw) ? raw : 'es'
  const t = content(lang)
  const catalog = await fetchCatalog()

  return (
    <SiteShell lang={lang} catalog={catalog} path="/simulador">
      <div className="phero">
        <div className="wrap">
          <h1>{t.simulator.title}</h1>
          <p className="lead">{t.simulator.text}</p>
        </div>
      </div>
      <section className="sec-sm">
        <div className="wrap narrow">
          <LaborCostSimulator lang={lang} t={t} />
        </div>
      </section>
    </SiteShell>
  )
}
