'use client'

import { useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { saveBlob } from '@/modules/payroll/payslips'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import type { FormerDocument } from './offboarding'

/**
 * Portal del ex colaborador (OFF-4): sus boletas y documentos de cese mientras dure el acceso. Con la cuenta de ex
 * colaborador el resto del sistema no responde; el plazo lo fija la organización.
 */
export function FormerEmployeeScreen() {
  const { t, locale } = useT()
  const { toast, node: toastNode } = useToast()
  const [docs, setDocs] = useState<FormerDocument[] | null>(null)
  const [until, setUntil] = useState<string | null>(null)

  useEffect(() => {
    void api.get<{ data: FormerDocument[]; meta: { access_until: string | null } }>('/me/former-employee-documents')
      .then((r) => { setDocs(r.data); setUntil(r.meta.access_until) })
      .catch((e: unknown) => { setDocs([]); toast(e instanceof Error ? e.message : t('off.error'), 'error') })
  }, [toast, t])

  async function download(d: FormerDocument) {
    try {
      const { blob, filename } = await api.download(`/me/former-employee-documents/${d.id}/file`)
      saveBlob(blob, filename)
    } catch (e) {
      toast(e instanceof Error ? e.message : t('off.error'), 'error')
    }
  }

  return (
    <>
      <PageHeader title={t('offx.title')} sub={until ? t('offx.until', { date: formatDate(locale, until) }) : t('offx.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {docs === null && <span className="esq" style={{ width: 240 }} />}
        {docs !== null && docs.length === 0 && <EmptyState title={t('offx.empty_title')} text={t('offx.empty_text')} />}
        {docs !== null && docs.length > 0 && (
          <ul className="list-group">
            {docs.map((d) => (
              <li key={d.id} className="list-group-item d-flex justify-content-between align-items-center">
                <span><b>{d.title}</b>{d.issued_at && <span className="sub2"> · {formatDate(locale, d.issued_at)}</span>}</span>
                <button type="button" className="btn btn-sec btn-sm" onClick={() => { void download(d) }}>{t('offx.download')}</button>
              </li>
            ))}
          </ul>
        )}
      </main>
      {toastNode}
    </>
  )
}
