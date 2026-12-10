'use client'

import { useCallback, useState } from 'react'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { ActionPlansTab } from './ActionPlansTab'
import { EnpsTrendTab } from './EnpsTrendTab'
import { SurveysTab } from './SurveysTab'

/**
 * Experiencia → Encuestas (ENC-1 a ENC-8): encuestas con su constructor, distribución y resultados; planes de acción
 * por dimensión y tendencia del eNPS. Cada pestaña aparece con su permiso; el servidor vuelve a validarlo.
 */
export function SurveysScreen({ initialTab }: { initialTab?: 'surveys' | 'plans' | 'enps' }) {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('enc.error')), [t])
  const onDone = useCallback((msg: string) => { setError(null); toast(msg) }, [toast])

  const items: TabItem[] = []
  if (can('engagement.surveys.view')) items.push({ id: 'surveys', label: t('enc.tab_surveys'), content: <SurveysTab onError={onError} onDone={onDone} /> })
  if (can('engagement.action_plans.view')) items.push({ id: 'plans', label: t('enc.tab_plans'), content: <ActionPlansTab onError={onError} onDone={onDone} /> })
  if (can('engagement.surveys.results')) items.push({ id: 'enps', label: t('enc.tab_enps'), content: <EnpsTrendTab onError={onError} /> })
  const [tab, setTab] = useState(items.some((i) => i.id === initialTab) ? (initialTab as string) : items[0]?.id ?? 'surveys')

  return (
    <>
      <PageHeader title={t('enc.title_screen')} sub={t('enc.sub_screen')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length > 0 && <Tabs items={items} value={tab} onChange={setTab} label={t('enc.title_screen')} />}
        {toastNode}
      </main>
    </>
  )
}
