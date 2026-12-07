import type { Metadata } from 'next'
import Link from 'next/link'
import { notFound } from 'next/navigation'
import { translate } from '@/lib/i18n'
import { loadPortal, requestLocale, salaryText } from '@/modules/recruiting/careers'
import '@/modules/recruiting/careers.css'

type Search = Promise<{ q?: string; modality?: string; site_id?: string }>

export async function generateMetadata({ searchParams }: { searchParams: Search }): Promise<Metadata> {
  const portal = await loadPortal(await searchParams)
  if (!portal) return {}
  const locale = await requestLocale()
  return {
    title: `${portal.site.title} · ${translate(locale, 'careers.jobs')}`,
    description: portal.site.intro ?? translate(locale, 'careers.meta_description', { name: portal.site.name }),
    alternates: { canonical: '/empleos' },
  }
}

/** ATS-3 · Portal público de empleos: ofertas publicadas de la organización del host, con filtros. */
export default async function EmpleosPage({ searchParams }: { searchParams: Search }) {
  const query = await searchParams
  const portal = await loadPortal(query)
  if (!portal) notFound()
  const locale = await requestLocale()
  const t = (key: string, vars?: Record<string, string | number>) => translate(locale, key, vars)
  const color = portal.site.branding.primary_color

  return (
    <main className="careers" style={color ? ({ '--careers-accent': color } as React.CSSProperties) : undefined}>
      <header className="careers-head">
        {/* eslint-disable-next-line @next/next/no-img-element -- logo externo de la organización */}
        {portal.site.branding.logo_url && <img src={portal.site.branding.logo_url} alt={portal.site.name} className="careers-logo" />}
        <h1>{portal.site.title}</h1>
        {portal.site.intro && <p>{portal.site.intro}</p>}
      </header>
      <form className="careers-filters" method="get" role="search">
        <label className="sr-only" htmlFor="careers-q">{t('careers.search')}</label>
        <input id="careers-q" name="q" defaultValue={query.q ?? ''} placeholder={t('careers.search')} className="form-control" />
        <label className="sr-only" htmlFor="careers-modality">{t('careers.modality')}</label>
        <select id="careers-modality" name="modality" defaultValue={query.modality ?? ''} className="form-control">
          <option value="">{t('careers.any_modality')}</option>
          {portal.filters.modalities.map((m) => <option key={m} value={m}>{t(`careers.modality_${m}`)}</option>)}
        </select>
        {portal.filters.sites.length > 0 && (
          <>
            <label className="sr-only" htmlFor="careers-site">{t('careers.location')}</label>
            <select id="careers-site" name="site_id" defaultValue={query.site_id ?? ''} className="form-control">
              <option value="">{t('careers.any_location')}</option>
              {portal.filters.sites.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          </>
        )}
        <button type="submit" className="btn btn-primary">{t('careers.filter')}</button>
      </form>
      {portal.jobs.length === 0 ? (
        <p className="careers-empty">{t('careers.empty')}</p>
      ) : (
        <ul className="careers-list">
          {portal.jobs.map((j) => (
            <li key={j.slug}>
              <Link href={j.url_path}><strong>{j.title}</strong></Link>
              <div className="careers-meta">
                {[j.location, j.modality ? t(`careers.modality_${j.modality}`) : null, salaryText(j.salary_range, locale)].filter(Boolean).join(' · ')}
              </div>
              {j.summary && <p>{j.summary}</p>}
            </li>
          ))}
        </ul>
      )}
    </main>
  )
}
