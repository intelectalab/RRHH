'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { errorText } from '@/modules/partners/shared'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { ErrorState } from '@/ui/components/States'
import { StatusBadge, Tag } from '@/ui/components/Status'

type Pack = {
  code: string; country_code: string; name: string; version: string; released_on: string; components: string[]; payroll_available: boolean
  norms: Record<string, string>; pending_validation_count: number; contract_errors: string[]; status: string
  active_in: Array<{ legal_entity_id: string | null; legal_name: string | null; installed_version: string }>
}
type Entity = { id: string; legal_name?: string; name?: string; country_code?: string; country?: string }

/**
 * PAI-1 · Paquetes de país por empresa: versión, si trae la nómina, la norma de cada parte y en qué empresas está
 * activo; activarlo en una empresa de su mismo país instala lo que falta sin pisar lo editado.
 */
export function CountryPacksScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const [packs, setPacks] = useState<Pack[] | null>(null)
  const [entities, setEntities] = useState<Entity[]>([])
  const [failed, setFailed] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [target, setTarget] = useState<Record<string, string>>({})

  const load = useCallback(() => {
    setFailed(false)
    api.get<{ data: Pack[] }>('/country-packs').then((r) => setPacks(r.data)).catch(() => setFailed(true))
  }, [])
  useEffect(load, [load])
  useEffect(() => { api.get<{ data: Entity[] }>('/legal-entities').then((r) => setEntities(r.data)).catch(loadFailed(() => setEntities([]))) }, [])

  async function activate(code: string) {
    setError(null)
    try {
      await api.post(`/country-packs/${code}/activate`, { legal_entity_id: target[code] ?? '' })
      load()
    } catch (err) {
      setError(errorText(err, t))
    }
  }

  return (
    <>
      <PageHeader title={t('cpack.title')} sub={t('cpack.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        {failed && <ErrorState text={t('common.error')} retryLabel={t('common.retry')} onRetry={load} />}
        {packs && packs.map((p) => {
          const own = entities.filter((e) => (e.country_code ?? e.country) === p.country_code)
          return (
            <section key={p.code} className="card mb-3">
              <div className="card-body">
                <h2 className="h6">{p.name} · <Tag tone="gr">{p.country_code}</Tag> {t('cpack.version', { v: p.version })} <span className="small text-secondary">· {formatDate(locale, p.released_on)}</span></h2>
                <p className="small mb-2">
                  <StatusBadge tone={p.payroll_available ? 'ok' : 'wa'}>{t(p.payroll_available ? 'cpack.payroll_yes' : 'cpack.payroll_no')}</StatusBadge>
                  {p.pending_validation_count > 0 && <> · {t('cpack.pending', { n: p.pending_validation_count })}</>}
                  {p.contract_errors.length > 0 && <> · <StatusBadge tone="er">{t('cpack.invalid')}</StatusBadge></>}
                </p>
                <ul className="small mb-2">{p.components.map((c) => <li key={c}><strong>{t(`cpack.part_${c}`)}</strong>: {p.norms[c] ?? ''}</li>)}</ul>
                <p className="small mb-2">{p.active_in.length === 0 ? t('cpack.not_active') : t('cpack.active_in', { list: p.active_in.map((a) => `${a.legal_name ?? t('cpack.whole_org')} (v${a.installed_version})`).join(', ') })}</p>
                {can('platform.country_packs.activate') && own.length > 0 && (
                  <div className="row g-2">
                    <div className="col-md-8">
                      <label className="form-label" htmlFor={`cp-${p.code}`}>{t('cpack.entity')}</label>
                      <select id={`cp-${p.code}`} className="form-select" value={target[p.code] ?? ''} onChange={(e) => setTarget((s) => ({ ...s, [p.code]: e.target.value }))}>
                        <option value="">{t('partner.select_option')}</option>
                        {own.map((e) => <option key={e.id} value={e.id}>{e.legal_name ?? e.name}</option>)}
                      </select>
                    </div>
                    <div className="col-md-4 d-flex align-items-end"><button type="button" className="btn btn-primary" disabled={!target[p.code]} onClick={() => void activate(p.code)}>{t('cpack.activate')}</button></div>
                  </div>
                )}
              </div>
            </section>
          )
        })}
      </main>
    </>
  )
}
