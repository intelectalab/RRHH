import type { Metadata } from 'next'
import { SiteShell } from '@/components/Shell'
import { NewsletterToken } from '@/components/WebForms'
import { content, isLocale, type Locale } from '@/lib/i18n'

export const metadata: Metadata = { robots: { index: false, follow: false } }

/** WEB-8 · Baja del boletín en un clic desde el enlace de cualquier correo. */
export default async function UnsubscribePage({ params }: { params: Promise<{ lang: string }> }) {
  const { lang: raw } = await params
  const lang: Locale = isLocale(raw) ? raw : 'es'
  const t = content(lang)
  return (
    <SiteShell lang={lang} catalog={null} path="/boletin/baja">
      <section className="sec-sm">
        <div className="wrap narrow">
          <h1 className="h2">{t.newsletter.unsub_title}</h1>
          <NewsletterToken t={t} action="unsubscribe" />
        </div>
      </section>
    </SiteShell>
  )
}
