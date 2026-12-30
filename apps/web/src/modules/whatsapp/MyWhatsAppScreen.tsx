'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { askConfirm } from '@/ui/dialogs'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { StatusBadge } from '@/ui/components/Status'
import { useToast } from '@/ui/components/Toast'
import { waLink } from './whatsapp'

type Mine = {
  linked: boolean
  channel_enabled: boolean
  business_number: string | null
  contact: { phone_last4: string; verified_at: string | null } | null
  allowed_actions: string[]
}

/**
 * Mi WhatsApp (WHA-1): cómo vincular el número (se hace escribiendo al número de la empresa con el documento y un
 * código que llega por otro medio) y desvincularlo desde el portal ante pérdida o cambio de teléfono.
 */
export function MyWhatsAppScreen() {
  const { t } = useT()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const [mine, setMine] = useState<Mine | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('wha.error')), [t])
  const load = useCallback(async () => {
    try { setMine((await api.get<{ data: Mine }>('/me/whatsapp')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])
  const unlink = async () => {
    if (!(await askConfirm(t('wha.my_unlink_confirm')))) return
    try { await api.post('/me/whatsapp/unlink'); setError(null); toast(t('wha.my_unlinked')); await load() } catch (e) { onError(e) }
  }
  const link = waLink(mine?.business_number ?? null)

  return (
    <>
      <PageHeader title={t('wha.my_title')} sub={t('wha.my_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {mine && !mine.channel_enabled && !mine.linked && <Notice tone="info">{t('wha.my_channel_off')}</Notice>}
        {mine && (mine.channel_enabled || mine.linked) && (
          <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }}>
            {mine.linked && mine.contact ? (
              <>
                <p><StatusBadge tone="ok">{t('wha.contact_linked')}</StatusBadge> {t('wha.my_linked', { last4: mine.contact.phone_last4 })}</p>
                <p className="muted">{t('wha.my_unlink_help')}</p>
                {mine.allowed_actions.includes('unlink') && <div><button type="button" className="btn btn-secondary" onClick={() => void unlink()}>{t('wha.my_unlink')}</button></div>}
              </>
            ) : (
              <>
                <p>{t('wha.my_not_linked')}</p>
                <ol style={{ margin: 0, paddingLeft: 20, display: 'grid', gap: 4 }}>
                  <li>{t('wha.my_step_write', { number: mine.business_number ?? '—' })}</li>
                  <li>{t('wha.my_step_document')}</li>
                  <li>{t('wha.my_step_code')}</li>
                </ol>
                {link && <div><a className="btn btn-primary" href={link} target="_blank" rel="noopener noreferrer">{t('wha.my_open_chat')}</a></div>}
              </>
            )}
          </section>
        )}
        {toastNode}
      </main>
    </>
  )
}
