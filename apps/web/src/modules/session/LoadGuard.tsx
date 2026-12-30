'use client'

import { usePathname } from 'next/navigation'
import { Fragment, useEffect, useState, type ReactNode } from 'react'
import { onLoadError } from '@/lib/loadErrors'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'

/** P-11 · Contenido de la pantalla con el aviso de carga incompleta; reintentar vuelve a pedir sus datos. */
export function LoadGuard({ children }: { children: ReactNode }) {
  const { t } = useT()
  const pathname = usePathname()
  const [failed, setFailed] = useState(false)
  const [attempt, setAttempt] = useState(0)

  useEffect(() => onLoadError(() => setFailed(true)), [])
  useEffect(() => setFailed(false), [pathname])

  return (
    <>
      {failed && (
        <div className="carga-aviso">
          <Notice tone="warn" title={t('load.title')} onDismiss={() => setFailed(false)}
            action={<button type="button" className="btn btn-sec btn-sm" onClick={() => { setFailed(false); setAttempt((n) => n + 1) }}>{t('common.retry')}</button>}>
            {t('load.text')}
          </Notice>
        </div>
      )}
      <Fragment key={attempt}>{children}</Fragment>
    </>
  )
}
