'use client'

import { useState } from 'react'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { PageHeader } from '@/ui/components/PageHeader'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { FeedbackTab } from './FeedbackTab'
import { MyCommitmentsTab, OneOnOnesTab } from './OneOnOnesTab'

/**
 * Talento → Conversaciones (FBK-1 a FBK-3): reuniones 1:1 con agenda, notas y compromisos, el seguimiento de mis
 * compromisos y el feedback continuo. Solo se ven las conversaciones donde participa el usuario; la visibilidad la
 * aplica la API.
 */
export function ConversationsScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node } = useToast()
  const params = typeof window === 'undefined' ? null : new URLSearchParams(window.location.search)
  const [tab, setTab] = useState(params?.get('tab') ?? (can('performance.one_on_ones.view') ? 'one_on_ones' : 'feedback'))
  return (
    <>
      <PageHeader title={t('conv.title')} sub={t('conv.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs label={t('conv.title')} value={tab} onChange={setTab} items={[
          ...(can('performance.one_on_ones.view') ? [
            { id: 'one_on_ones', label: t('conv.tab_one_on_ones'), content: <OneOnOnesTab toast={toast} /> },
            { id: 'commitments', label: t('conv.tab_commitments'), content: <MyCommitmentsTab toast={toast} /> },
          ] : []),
          ...(can('performance.feedback.view') ? [{ id: 'feedback', label: t('conv.tab_feedback'), content: <FeedbackTab toast={toast} openRequest={params?.get('request')} /> }] : []),
        ]} />
      </main>
      {node}
    </>
  )
}
