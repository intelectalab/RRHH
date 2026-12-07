'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'

type Entity = { id: string; legal_name: string }
type EmploymentOption = { id: string; person_name?: string | null; employee_code: string }
type DocumentOption = { id: string; title: string }
type Option = { id: string; employment_id: string; benefit_payment: 'prorated_daily' | 'semiannual'; document_id: string | null; valid_from: string; valid_to: string | null }
type Worker = { person_id: string; full_name: string; previous_hires: number; last_termination_date: string | null }
type Preferential = { minimum_hires: number | null; call_by: string | null; workers: Worker[] }
type Call = {
  id: string; season_name: string; season_starts_on: string; call_deadline: string | null; status: 'draft' | 'sent' | 'closed'
  sent_at: string | null; invitees: { person_id: string; full_name: string; previous_hires: number; notified_at: string | null }[]
}

/**
 * Planilla → Régimen agrario (NOM-12). Opción de cada trabajador sobre la gratificación y la CTS (prorrateadas en la
 * remuneración diaria o semestrales) con vigencia y documento de elección, y convocatoria de cada temporada a los
 * extrabajadores con derecho preferencial. Las tasas, el tramo de EsSalud y los plazos los resuelve el servidor
 * con los parámetros vigentes.
 */
export function AgrarianScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [entities, setEntities] = useState<Entity[]>([])
  const [entity, setEntity] = useState('')
  const [employments, setEmployments] = useState<EmploymentOption[]>([])
  const [employment, setEmployment] = useState('')
  const [options, setOptions] = useState<Option[]>([])
  const [documents, setDocuments] = useState<DocumentOption[]>([])
  const [choice, setChoice] = useState({ benefit_payment: 'semiannual', valid_from: '', document_id: '' })
  const [season, setSeason] = useState({ name: '', starts_on: '' })
  const [preferential, setPreferential] = useState<Preferential | null>(null)
  const [calls, setCalls] = useState<Call[]>([])
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    void api.get<{ data: Entity[] }>('/legal-entities?per_page=100')
      .then((r) => { setEntities(r.data); if (r.data.length === 1) setEntity(r.data[0]?.id ?? '') })
      .catch(() => setEntities([]))
    void api.get<{ data: EmploymentOption[] }>('/employments?filter[status]=active&sort=person_name&per_page=100').then((r) => setEmployments(r.data)).catch(() => setEmployments([]))
  }, [])

  const loadOptions = useCallback(async () => {
    if (employment === '') { setOptions([]); setDocuments([]); return }
    try {
      const [o, d] = await Promise.all([
        api.get<{ data: Option[] }>(`/agrarian-benefit-options?filter[employment_id]=${employment}`),
        api.get<{ data: DocumentOption[] }>(`/documents?filter[employment_id]=${employment}&per_page=50`).catch(() => ({ data: [] as DocumentOption[] })),
      ])
      setOptions(o.data)
      setDocuments(d.data)
    } catch (e) {
      setError(e instanceof Error ? e.message : t('agr.error'))
    }
  }, [employment, t])

  useEffect(() => { void loadOptions() }, [loadOptions])

  const loadCalls = useCallback(async () => {
    if (entity === '') return
    try {
      const r = await api.get<{ data: Call[] }>(`/agrarian-season-calls?filter[legal_entity_id]=${entity}`)
      setCalls(r.data)
    } catch {
      setCalls([])
    }
  }, [entity])

  useEffect(() => { void loadCalls() }, [loadCalls])

  const saveOption = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    try {
      await api.post('/agrarian-benefit-options', { employment_id: employment, benefit_payment: choice.benefit_payment, valid_from: choice.valid_from,
        document_id: choice.document_id === '' ? null : choice.document_id })
      toast(t('agr.option_saved'))
      setChoice({ benefit_payment: 'semiannual', valid_from: '', document_id: '' })
      await loadOptions()
    } catch (err) {
      toast(err instanceof Error ? err.message : t('agr.error'), 'error')
    }
  }

  const review = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    setError(null)
    try {
      const r = await api.get<{ data: Preferential }>(`/legal-entities/${entity}/agrarian-preferential-workers?season_starts_on=${season.starts_on}`)
      setPreferential(r.data)
    } catch (err) {
      setPreferential(null)
      setError(err instanceof Error ? err.message : t('agr.error'))
    }
  }

  const createCall = async () => {
    try {
      await api.post('/agrarian-season-calls', { legal_entity_id: entity, season_name: season.name, season_starts_on: season.starts_on })
      toast(t('agr.call_created'))
      setPreferential(null)
      await loadCalls()
    } catch (err) {
      toast(err instanceof Error ? err.message : t('agr.error'), 'error')
    }
  }

  const act = async (c: Call, action: 'send' | 'close') => {
    if (!window.confirm(t(`agr.confirm_${action}`, { name: c.season_name }))) return
    try {
      await api.post(`/agrarian-season-calls/${c.id}/${action}`, {})
      toast(t(`agr.call_${action}`))
      await loadCalls()
    } catch (err) {
      toast(err instanceof Error ? err.message : t('agr.error'), 'error')
    }
  }

  return (
    <>
      <PageHeader title={t('agr.title')} sub={t('agr.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}

        {can('payroll.agrarian_benefit_options.view') && (
          <section className="card">
            <div className="card-header"><h2>{t('agr.options')}</h2></div>
            <p className="sub2" style={{ padding: '0 16px' }}>{t('agr.options_help')}</p>
            <div style={{ padding: '0 16px 16px' }}>
              <label className="form-label" htmlFor="agr-emp">{t('agr.worker')}</label>
              <select id="agr-emp" className="form-select" value={employment} onChange={(e) => setEmployment(e.target.value)}>
                <option value="">{t('agr.choose')}</option>
                {employments.map((x) => <option key={x.id} value={x.id}>{x.person_name ?? ''} · {x.employee_code}</option>)}
              </select>
            </div>
            {employment !== '' && (
              <div className="tabla-wrap">
                <table className="table">
                  <thead><tr><th>{t('agr.col_option')}</th><th>{t('agr.col_from')}</th><th>{t('agr.col_to')}</th><th>{t('agr.col_document')}</th></tr></thead>
                  <tbody>
                    {options.length === 0 && <tr><td colSpan={4} className="sub2">{t('agr.no_options')}</td></tr>}
                    {options.map((o) => (
                      <tr key={o.id}>
                        <td>{t(`agr.opt_${o.benefit_payment}`)}</td>
                        <td>{formatDate(locale, o.valid_from)}</td>
                        <td>{o.valid_to ? formatDate(locale, o.valid_to) : t('agr.current')}</td>
                        <td>{o.document_id ? (documents.find((d) => d.id === o.document_id)?.title ?? t('agr.attached')) : '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            {employment !== '' && can('payroll.agrarian_benefit_options.create') && (
              <form onSubmit={(e) => void saveOption(e)} style={{ padding: 16, display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'flex-end' }}>
                <div>
                  <label className="form-label" htmlFor="agr-opt">{t('agr.col_option')}</label>
                  <select id="agr-opt" className="form-select" value={choice.benefit_payment} onChange={(e) => setChoice((c) => ({ ...c, benefit_payment: e.target.value }))}>
                    <option value="prorated_daily">{t('agr.opt_prorated_daily')}</option>
                    <option value="semiannual">{t('agr.opt_semiannual')}</option>
                  </select>
                </div>
                <div><label className="form-label" htmlFor="agr-from">{t('agr.col_from')}</label><input id="agr-from" className="form-control" type="date" value={choice.valid_from} onChange={(e) => setChoice((c) => ({ ...c, valid_from: e.target.value }))} required /></div>
                <div style={{ minWidth: 220 }}>
                  <label className="form-label" htmlFor="agr-doc">{t('agr.col_document')}</label>
                  <select id="agr-doc" className="form-select" value={choice.document_id} onChange={(e) => setChoice((c) => ({ ...c, document_id: e.target.value }))}>
                    <option value="">{t('agr.choose')}</option>
                    {documents.map((d) => <option key={d.id} value={d.id}>{d.title}</option>)}
                  </select>
                </div>
                <button type="submit" className="btn btn-primary">{t('agr.save_option')}</button>
              </form>
            )}
          </section>
        )}

        {can('payroll.agrarian_season_calls.view') && (
          <section className="card">
            <div className="card-header"><h2>{t('agr.season')}</h2></div>
            <div style={{ padding: '0 16px 16px' }}>
              <label className="form-label" htmlFor="agr-entity">{t('agr.entity')}</label>
              <select id="agr-entity" className="form-select" value={entity} onChange={(e) => { setEntity(e.target.value); setPreferential(null) }}>
                <option value="">{t('agr.choose')}</option>
                {entities.map((x) => <option key={x.id} value={x.id}>{x.legal_name}</option>)}
              </select>
            </div>
            {entity === '' && <EmptyState title={t('agr.empty_title')} text={t('agr.empty_text')} />}
            {entity !== '' && (
              <form onSubmit={(e) => void review(e)} style={{ padding: '0 16px 16px', display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'flex-end' }}>
                <div style={{ flex: 1, minWidth: 200 }}><label className="form-label" htmlFor="agr-sname">{t('agr.season_name')}</label><input id="agr-sname" className="form-control" value={season.name} onChange={(e) => setSeason((s) => ({ ...s, name: e.target.value }))} required /></div>
                <div><label className="form-label" htmlFor="agr-sdate">{t('agr.season_starts')}</label><input id="agr-sdate" className="form-control" type="date" value={season.starts_on} onChange={(e) => setSeason((s) => ({ ...s, starts_on: e.target.value }))} required /></div>
                <button type="submit" className="btn btn-sec">{t('agr.review')}</button>
              </form>
            )}
            {preferential && (
              <div style={{ padding: '0 16px 16px' }}>
                <Notice tone="info">{t('agr.preferential_line', { n: preferential.workers.length, min: preferential.minimum_hires ?? '—', date: preferential.call_by ? formatDate(locale, preferential.call_by) : '—' })}</Notice>
                <ul>{preferential.workers.map((w) => <li key={w.person_id}>{w.full_name} · {t('agr.hires', { n: w.previous_hires })}</li>)}</ul>
                {can('payroll.agrarian_season_calls.create') && <button type="button" className="btn btn-primary" onClick={() => void createCall()}>{t('agr.create_call')}</button>}
              </div>
            )}
            {entity !== '' && (
              <div className="tabla-wrap">
                <table className="table">
                  <thead><tr><th>{t('agr.season_name')}</th><th>{t('agr.season_starts')}</th><th>{t('agr.col_deadline')}</th><th>{t('agr.col_invitees')}</th><th>{t('agr.col_status')}</th><th /></tr></thead>
                  <tbody>
                    {calls.length === 0 && <tr><td colSpan={6} className="sub2">{t('agr.no_calls')}</td></tr>}
                    {calls.map((c) => (
                      <tr key={c.id}>
                        <td>{c.season_name}</td>
                        <td>{formatDate(locale, c.season_starts_on)}</td>
                        <td>{c.call_deadline ? formatDate(locale, c.call_deadline) : '—'}</td>
                        <td>{c.invitees.length}</td>
                        <td>{t(`agr.status_${c.status}`)}</td>
                        <td>
                          {c.status === 'draft' && can('payroll.agrarian_season_calls.send') && <button type="button" className="btn btn-primary btn-sm" onClick={() => void act(c, 'send')}>{t('agr.send')}</button>}
                          {c.status === 'sent' && can('payroll.agrarian_season_calls.close') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void act(c, 'close')}>{t('agr.close')}</button>}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        )}
      </main>
      {toastNode}
    </>
  )
}
