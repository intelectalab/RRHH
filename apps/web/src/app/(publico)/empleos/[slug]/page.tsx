import type { Metadata } from 'next'
import Link from 'next/link'
import { notFound } from 'next/navigation'
import { translate } from '@/lib/i18n'
import { ApplyForm } from '@/modules/recruiting/ApplyForm'
import { loadJob, requestLocale, salaryText } from '@/modules/recruiting/careers'
import '@/modules/recruiting/careers.css'

type Params = Promise<{ slug: string }>

export async function generateMetadata({ params }: { params: Params }): Promise<Metadata> {
  const job = await loadJob((await params).slug)
  if (!job) return {}
  return {
    title: `${job.seo.title} · ${job.site.name}`,
    description: job.seo.description ?? undefined,
    alternates: { canonical: job.url_path },
    openGraph: { title: job.seo.title, description: job.seo.description ?? undefined, type: 'website' },
  }
}

/** ATS-3 · ATS-4 · Oferta publicada (con su formulario de postulación) con dirección propia, metadatos y datos estructurados de oferta de empleo (JobPosting). */
export default async function EmpleoPage({ params }: { params: Params }) {
  const job = await loadJob((await params).slug)
  if (!job) notFound()
  const locale = await requestLocale()
  const t = (key: string) => translate(locale, key)
  const salary = salaryText(job.salary_range, locale)
  const color = job.site.branding.primary_color

  return (
    <main className="careers" style={color ? ({ '--careers-accent': color } as React.CSSProperties) : undefined}>
      {/* Datos estructurados para buscadores: vienen armados de la API. */}
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: JSON.stringify(job.structured_data).replace(/</g, '\\u003c') }} />
      <p><Link href="/empleos">{t('careers.back')}</Link></p>
      <article className="careers-job">
        <h1>{job.title}</h1>
        <p className="careers-meta">{[job.site.name, job.location, job.modality ? t(`careers.modality_${job.modality}`) : null].filter(Boolean).join(' · ')}</p>
        {salary && <p className="careers-salary">{salary}</p>}
        {job.description && <section><h2>{t('careers.description')}</h2><p className="careers-text">{job.description}</p></section>}
        {job.requirements && <section><h2>{t('careers.requirements')}</h2><p className="careers-text">{job.requirements}</p></section>}
        {job.benefits && <section><h2>{t('careers.benefits')}</h2><p className="careers-text">{job.benefits}</p></section>}
      </article>
      <ApplyForm slug={job.slug} />
    </main>
  )
}
