'use client'

import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { SurveyForm } from './SurveyForm'
import type { Form } from './types'

/**
 * ENC-3 · Enlace o kiosko para personal sin usuario: la persona entra con su código de un solo uso. Sin sesión; la
 * organización la resuelve el servidor por el dominio.
 */
export function PublicSurveyScreen({ code }: { code: string }) {
  const { t, locale } = useT()
  const [form, setForm] = useState<Form | null>(null)
  const [invalid, setInvalid] = useState(false)
  const base = `/public/surveys/${encodeURIComponent(code)}`

  useEffect(() => {
    void api.get<{ data: Form }>(`${base}?language=${locale}`).then((r) => setForm(r.data)).catch(() => setInvalid(true))
  }, [base, locale])

  return (
    <main className="main" id="contenido" tabIndex={-1} style={{ maxWidth: 680, margin: '0 auto', padding: 16 }}>
      {invalid && <Notice tone="error" title={t('enc.code_invalid_title')}>{t('enc.code_invalid_text')}</Notice>}
      {form && <SurveyForm form={form} onSubmit={async (answers) => { await api.post(`${base}/responses`, { answers }) }} />}
    </main>
  )
}
