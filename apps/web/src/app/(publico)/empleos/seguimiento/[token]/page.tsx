import type { Metadata } from 'next'
import Link from 'next/link'
import { translate } from '@/lib/i18n'
import { ApplicationTracking } from '@/modules/recruiting/ApplyForm'
import { requestLocale } from '@/modules/recruiting/careers'
import '@/modules/recruiting/careers.css'

type Params = Promise<{ token: string }>

// El enlace es personal: no se indexa.
export const metadata: Metadata = { robots: { index: false, follow: false } }

/** ATS-4 · Seguimiento de la postulación por su enlace personal (estado general y retiro). */
export default async function SeguimientoPage({ params }: { params: Params }) {
  const { token } = await params
  const locale = await requestLocale()

  return (
    <main className="careers">
      <p><Link href="/empleos">{translate(locale, 'careers.back')}</Link></p>
      <ApplicationTracking token={token} />
    </main>
  )
}
