'use client'

import Link from 'next/link'
import { useT } from '@/lib/useT'
import { PageHeader } from '@/ui/components/PageHeader'
import { useSession } from './SessionProvider'

/** P-12 · Pantalla única para un módulo no contratado: qué falta y quién lo activa, en lugar de un error de carga. */
export function ModuleNotEnabled({ module }: { module: string }) {
  const { t } = useT()
  const { can } = useSession()
  const name = t(`modname.${module}`)
  const admin = can('settings.organization.view')
  return (
    <>
      <PageHeader title={name} />
      <main className="main" id="contenido" tabIndex={-1}>
        <div className="vacio">
          <b>{t('modoff.title', { name })}</b>
          {t(admin ? 'modoff.text_admin' : 'modoff.text_user')}
          <div className="mt-2 d-flex gap-2 justify-content-center">
            {admin && <Link className="btn btn-sec btn-sm" href="/configuracion/facturacion">{t('modoff.plan')}</Link>}
            <Link className="btn btn-sec btn-sm" href="/">{t('modoff.home')}</Link>
          </div>
        </div>
      </main>
    </>
  )
}
