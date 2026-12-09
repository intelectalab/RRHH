'use client'

import { useState } from 'react'
import { useT } from '@/lib/useT'
import { PageHeader } from '@/ui/components/PageHeader'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { MyCommitmentsTab, OneOnOnesTab } from './OneOnOnesTab'

/**
 * Talento → Conversaciones (FBK-1 a FBK-3): reuniones 1:1 con agenda, notas y compromisos, y el seguimiento de mis
 * compromisos. Solo se ven las conversaciones donde participa el usuario.
 */
export function ConversationsScreen() {
  const { t } = useT()
  const { toast, node } = useToast()
  const [tab, setTab] = useState('one_on_ones')
  return (
    <>
      <PageHeader title={t('conv.title')} sub={t('conv.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs label={t('conv.title')} value={tab} onChange={setTab} items={[
          { id: 'one_on_ones', label: t('conv.tab_one_on_ones'), content: <OneOnOnesTab toast={toast} /> },
          { id: 'commitments', label: t('conv.tab_commitments'), content: <MyCommitmentsTab toast={toast} /> },
        ]} />
      </main>
      {node}
    </>
  )
}
