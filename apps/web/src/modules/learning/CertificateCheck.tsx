'use client'

import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { StatusBadge } from '@/ui/components/Status'
import { CERTIFICATE_TONE, type CertificateCheck as Check } from './types'

/**
 * LMS-4 · Verificación pública de un certificado por su código: muestra solo el estado, el título, las fechas, quién lo
 * emitió y el nombre abreviado del titular (sin documento ni otros datos personales).
 */
export function CertificateCheck({ code }: { code: string }) {
  const { t, locale } = useT()
  const [data, setData] = useState<Check | null>(null)
  const [invalid, setInvalid] = useState(false)

  useEffect(() => {
    void api.get<{ data: Check }>(`/public/certificates/${encodeURIComponent(code)}`).then((r) => setData(r.data)).catch(() => setInvalid(true))
  }, [code])

  return (
    <main className="main" id="contenido" style={{ maxWidth: 560, margin: '0 auto', display: 'grid', gap: 12 }}>
      <h1>{t('lms.verify_title')}</h1>
      {invalid && <Notice tone="error">{t('lms.verify_not_found')}</Notice>}
      {!invalid && !data && <p className="sub2">{t('common.loading')}</p>}
      {data && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 6 }}>
          <div><StatusBadge tone={CERTIFICATE_TONE[data.status]}>{t(`lms.cert_status_${data.status}`)}</StatusBadge></div>
          <div><b>{data.title}</b></div>
          {data.holder_name && <div>{t('lms.verify_holder', { name: data.holder_name })}</div>}
          <div>{t('lms.issued', { date: formatDate(locale, data.issued_on) })}{data.expires_on ? ` · ${t('lms.expires', { date: formatDate(locale, data.expires_on) })}` : ''}</div>
          {data.issuer && <div className="sub2">{t('lms.verify_issuer', { issuer: data.issuer })}</div>}
          <div className="sub2">{t('lms.verification_code', { code: data.verification_code })}</div>
        </section>
      )}
    </main>
  )
}
