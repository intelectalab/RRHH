'use client'

import { useCallback, useState } from 'react'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { CareerPathsTab } from './CareerPathsTab'
import { DevelopmentPlansTab } from './DevelopmentPlansTab'
import { SuccessionTab } from './SuccessionTab'
import { TalentReviewsTab } from './TalentReviewsTab'

/**
 * Talento → Desarrollo y sucesión (CAR-1 a CAR-7): planes de desarrollo, rutas de carrera, sucesión con su matriz y
 * sesiones de revisión de talento con la 9-box. Cada pestaña aparece solo con su permiso; el servidor vuelve a validarlo.
 */
export function CareersScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('car.error')), [t])
  const onDone = useCallback((msg: string) => { setError(null); toast(msg) }, [toast])

  const items: TabItem[] = []
  if (can('careers.development_plans.view')) items.push({ id: 'plans', label: t('car.tab_plans'), content: <DevelopmentPlansTab onError={onError} onDone={onDone} /> })
  if (can('careers.paths.view')) items.push({ id: 'paths', label: t('car.tab_paths'), content: <CareerPathsTab onError={onError} onDone={onDone} /> })
  if (can('careers.succession_plans.view')) items.push({ id: 'succession', label: t('car.tab_succession'), content: <SuccessionTab onError={onError} onDone={onDone} /> })
  if (can('careers.talent_reviews.view')) items.push({ id: 'reviews', label: t('car.tab_reviews'), content: <TalentReviewsTab onError={onError} onDone={onDone} /> })
  const [tab, setTab] = useState(items[0]?.id ?? 'plans')

  return (
    <>
      <PageHeader title={t('car.title_screen')} sub={t('car.sub_screen')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length > 0 && <Tabs items={items} value={tab} onChange={setTab} label={t('car.title_screen')} />}
        {toastNode}
      </main>
    </>
  )
}
