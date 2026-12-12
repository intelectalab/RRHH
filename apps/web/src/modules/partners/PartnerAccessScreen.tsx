'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { errorText } from './shared'

type Person = { user_id: string; name: string; email: string | null; last_entry_at: string | null }
type Grant = {
  id: string; firm_name: string; role_name: string | null; legal_entity_name: string | null; granted_at: string
  revoked_at: string | null; status: 'active' | 'revoked'; people: Person[]
}
type Option = { id: string; name?: string; legal_name?: string }

/**
 * EST-2 · Configuración → Acceso del estudio contable (vista de la empresa): otorgar el acceso a un estudio por su
 * RUC con un rol y, si se quiere, solo sobre una empresa; ver quiénes del estudio entraron y cuándo; revocarlo.
 * Revocar corta el acceso de inmediato y los datos quedan en la organización.
 */
export function PartnerAccessScreen() {
  const { t, locale } = useT()
  const [grants, setGrants] = useState<Grant[] | null>(null)
  const [roles, setRoles] = useState<Option[]>([])
  const [entities, setEntities] = useState<Option[]>([])
  const [failed, setFailed] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [form, setForm] = useState({ firm_tax_id: '', role_id: '', legal_entity_id: '' })

  const load = useCallback(() => {
    setFailed(false)
    api.get<{ data: Grant[] }>('/partner-access').then((r) => setGrants(r.data)).catch(() => setFailed(true))
  }, [])
  useEffect(load, [load])
  useEffect(() => {
    api.get<{ data: Option[] }>('/roles').then((r) => setRoles(r.data)).catch(() => setRoles([]))
    api.get<{ data: Option[] }>('/legal-entities').then((r) => setEntities(r.data)).catch(() => setEntities([]))
  }, [])

  async function run(fn: () => Promise<unknown>) {
    setError(null)
    try {
      await fn()
      load()
    } catch (err) {
      setError(errorText(err, t))
    }
  }

  function grant(e: FormEvent) {
    e.preventDefault()
    void run(async () => {
      await api.post('/partner-access', { firm_tax_id: form.firm_tax_id, role_id: form.role_id, legal_entity_id: form.legal_entity_id || null })
      setForm({ firm_tax_id: '', role_id: '', legal_entity_id: '' })
    })
  }

  return (
    <>
      <PageHeader title={t('partner.access_title')} sub={t('partner.access_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        <section className="card mb-3">
          <form className="card-body row g-2" onSubmit={grant} noValidate>
            <h2 className="h6 col-12">{t('partner.grant')}</h2>
            <div className="col-md-4">
              <label className="form-label" htmlFor="pa-tax">{t('partner.firm_tax_id')}</label>
              <input id="pa-tax" className="form-control" inputMode="numeric" value={form.firm_tax_id} onChange={(e) => setForm((f) => ({ ...f, firm_tax_id: e.target.value }))} />
            </div>
            <div className="col-md-4">
              <label className="form-label" htmlFor="pa-role">{t('partner.role')}</label>
              <select id="pa-role" className="form-select" value={form.role_id} onChange={(e) => setForm((f) => ({ ...f, role_id: e.target.value }))}>
                <option value="">{t('partner.select_option')}</option>
                {roles.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
              </select>
            </div>
            <div className="col-md-4">
              <label className="form-label" htmlFor="pa-entity">{t('partner.entity')}</label>
              <select id="pa-entity" className="form-select" value={form.legal_entity_id} onChange={(e) => setForm((f) => ({ ...f, legal_entity_id: e.target.value }))}>
                <option value="">{t('partner.all_entities')}</option>
                {entities.map((x) => <option key={x.id} value={x.id}>{x.legal_name ?? x.name}</option>)}
              </select>
            </div>
            <div className="form-text col-12">{t('partner.grant_help')}</div>
            <div className="col-12"><button type="submit" className="btn btn-primary">{t('partner.grant_button')}</button></div>
          </form>
        </section>
        {failed && <ErrorState text={t('common.error')} retryLabel={t('common.retry')} onRetry={load} />}
        {grants && grants.length === 0 && <EmptyState title={t('partner.access_empty_title')} text={t('partner.access_empty')} />}
        {grants && grants.map((g) => (
          <section key={g.id} className="card mb-3">
            <div className="card-body">
              <div className="fila-entre">
                <h2 className="h6 mb-0">{g.firm_name} · <StatusBadge tone={g.status === 'active' ? 'ok' : 'gr'}>{t(`partner.gst_${g.status}`)}</StatusBadge></h2>
                {g.status === 'active' && <button type="button" className="btn btn-sec btn-sm" onClick={() => void run(() => api.post(`/partner-access/${g.id}/revoke`, {}))}>{t('partner.revoke')}</button>}
              </div>
              <p className="small text-secondary mb-2">
                {t('partner.granted', { role: g.role_name ?? '', entity: g.legal_entity_name ?? t('partner.all_entities'), date: formatDateTime(locale, g.granted_at) })}
                {g.revoked_at ? ` · ${t('partner.revoked_at', { date: formatDateTime(locale, g.revoked_at) })}` : ''}
              </p>
              {g.people.length === 0 ? <p className="small mb-0">{t('partner.no_entries')}</p> : (
                <ul className="list-unstyled mb-0">
                  {g.people.map((p) => <li key={p.user_id}>{p.name}{p.email ? ` · ${p.email}` : ''} <span className="small text-secondary">· {p.last_entry_at ? t('partner.last_entry', { date: formatDateTime(locale, p.last_entry_at) }) : t('partner.never_entered')}</span></li>)}
                </ul>
              )}
            </div>
          </section>
        ))}
      </main>
    </>
  )
}
