'use client'

import { useCallback, useState } from 'react'
import { useSearchParams } from 'next/navigation'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { CelebrationsTab } from './CelebrationsTab'
import { FeedTab } from './FeedTab'
import { PostsAdminTab } from './PostsAdminTab'

/**
 * Comunicaciones (CIN-1 a CIN-4), en Experiencia y en el portal: Novedades del segmento propio, Cumpleaños y aniversarios
 * y, con permiso de publicar o de ver lecturas (o de publicar a su equipo), Publicaciones y lecturas. Cada pestaña
 * aparece solo con su permiso; el servidor vuelve a validarlo.
 */
export function CommunicationsScreen({ portal = false }: { portal?: boolean }) {
  const { t } = useT()
  const { can } = useSession()
  const params = useSearchParams()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('cin.error')), [t])
  const onDone = useCallback((msg: string) => { setError(null); toast(msg) }, [toast])
  const focus = params.get('id')

  const manage = !portal && (can('engagement.announcements.create') || can('engagement.announcements.create_for_team') || can('engagement.announcements.view_reads') || can('engagement.announcements.manage_events'))
  const items: TabItem[] = [
    { id: 'feed', label: t('cin.tab_feed'), content: <FeedTab focusId={focus} onError={onError} onDone={onDone} /> },
    { id: 'celebrations', label: t('cin.tab_celebrations'), content: <CelebrationsTab onError={onError} onDone={onDone} /> },
  ]
  if (manage) items.push({ id: 'admin', label: t('cin.tab_admin'), content: <PostsAdminTab onError={onError} onDone={onDone} /> })
  const [tab, setTab] = useState(manage && params.get('evento') ? 'admin' : 'feed')

  return (
    <>
      <PageHeader title={t(portal ? 'cin.title_portal' : 'cin.title_screen')} sub={t('cin.sub_screen')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        <Tabs items={items} value={tab} onChange={setTab} label={t('cin.title_screen')} />
        {toastNode}
      </main>
    </>
  )
}
