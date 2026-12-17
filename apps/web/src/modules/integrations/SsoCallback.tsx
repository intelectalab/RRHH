'use client'

import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'

export const SSO_CONNECTION_KEY = 'gestia.sso.connection'

/** INT-5 · Vuelta del proveedor de identidad: el servidor valida la respuesta y abre la sesión. */
export function SsoCallback() {
  const { t } = useT()
  const router = useRouter()
  const [error, setError] = useState<string | null>(null)
  useEffect(() => {
    const params = new URLSearchParams(window.location.search)
    let connection: string | null = null
    try { connection = window.sessionStorage.getItem(SSO_CONNECTION_KEY) } catch { connection = null }
    if (!connection) { setError(t('intg.sso_failed')); return }
    const body = { code: params.get('code'), state: params.get('state'), SAMLResponse: params.get('SAMLResponse'), RelayState: params.get('RelayState') }
    api.post<{ data: { mfa_step?: string } }>(`/auth/sso/${connection}/callback`, body)
      .then((r) => router.replace(r.data.mfa_step && r.data.mfa_step !== 'ok' ? '/verificacion' : '/'))
      .catch((e: unknown) => setError(e instanceof Error ? e.message : t('intg.sso_failed')))
  }, [router, t])

  return error
    ? <div style={{ display: 'grid', gap: 8 }}><Notice tone="error">{error}</Notice><Link href="/ingresar">{t('intg.sso_back')}</Link></div>
    : <p>{t('intg.sso_signing_in')}</p>
}
