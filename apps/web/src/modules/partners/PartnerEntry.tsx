'use client'

import { useRouter } from 'next/navigation'
import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'

/**
 * EST-1 · Ingreso de una persona del estudio contable a la organización cliente con el enlace de un solo uso de la
 * consola del estudio. El token viaja en el fragmento (#t=…) y se envía a la API, que abre la sesión delegada.
 */
export function PartnerEntry() {
  const { t } = useT()
  const router = useRouter()
  const [failed, setFailed] = useState(false)

  useEffect(() => {
    const token = new URLSearchParams(window.location.hash.replace(/^#/, '')).get('t') ?? ''
    history.replaceState(null, '', window.location.pathname)
    api.post('/auth/partner/enter', { token })
      .then(() => router.replace('/'))
      .catch(() => setFailed(true))
  }, [router])

  return failed
    ? <Notice tone="error" title={t('partner.entry_failed_title')}>{t('partner.entry_failed')}</Notice>
    : <p aria-busy="true">{t('partner.entering')}</p>
}
