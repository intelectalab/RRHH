'use client'

import { formatMoney } from '@/lib/format'
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { loadOptions, searchEmployments, type Option } from '@/modules/careers/careers'
import { ExportButton } from '@/modules/exports/ExportButton'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'

type Entity = { id: string; name: string }
type Union = { id: string; name: string; legal_entity_name: string; registry_number: string | null; dues_calculation: 'fixed' | 'percentage'; dues_amount: { amount: string; currency: string } | null; dues_percentage: string | null; status: 'active' | 'inactive' }
type Membership = { id: string; union_name: string; employee_name: string; is_representative: boolean; representative_role: string | null; dues_authorized: boolean; valid_from: string; valid_to: string | null; state: 'current' | 'future' | 'ended' }
type Agreement = { id: string; union_name: string; title: string; valid_from: string; valid_to: string | null; coverage: string; status: 'negotiating' | 'active' | 'expired'; continuity_decision: string | null; allowed_actions: string[] }
type Balance = { id: string; employee_name: string; granted_days: string; used_days: string; remaining_days: string; exceeded: boolean }
type Dues = { items: Array<{ employment_id: string; employee_name: string; amount: { amount: string; currency: string } }>; total: { amount: string; currency: string } | null }
type Props = { onError: (e: unknown) => void; onDone: (msg: string) => void }

/**
 * Relaciones laborales (SIN-1 a SIN-4): sindicatos, afiliación (solo con el permiso de afiliación; cada lectura queda
 * registrada en el servidor), relación de aportes, cupos de licencia sindical y convenios colectivos con cláusulas.
 */
export function UnionsScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('sin.error')), [t])
  const onDone = useCallback((msg: string) => { setError(null); toast(msg) }, [toast])
  const items: TabItem[] = [{ id: 'unions', label: t('sin.tab_unions'), content: <UnionsTab onError={onError} onDone={onDone} /> }]
  if (can('unions.memberships.view')) items.push({ id: 'members', label: t('sin.tab_members'), content: <MembersTab onError={onError} onDone={onDone} /> })
  if (can('unions.agreements.view')) items.push({ id: 'agreements', label: t('sin.tab_agreements'), content: <AgreementsTab onError={onError} onDone={onDone} /> })
  const [tab, setTab] = useState('unions')

  return (
    <>
      <PageHeader title={t('sin.title')} sub={t('sin.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        <Tabs items={items} value={tab} onChange={setTab} label={t('sin.title')} />
        {toastNode}
      </main>
    </>
  )
}

function UnionsTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Union[]>([])
  const [entities, setEntities] = useState<Entity[]>([])
  const [form, setForm] = useState({ legal_entity_id: '', name: '', registry_number: '', dues_calculation: 'fixed', dues_amount: '', dues_percentage: '', currency: 'PEN' })
  const [selected, setSelected] = useState<string>('')
  const [period, setPeriod] = useState('')
  const [dues, setDues] = useState<Dues | null>(null)
  const [balances, setBalances] = useState<Balance[] | null>(null)

  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Union[] }>('/unions')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => {
    void load()
    void api.get<{ data: Entity[] }>('/legal-entities?per_page=100').then((r) => setEntities(r.data)).catch(onError)
  }, [load, onError])

  const create = async () => {
    try {
      await api.post('/unions', { ...form, dues_amount: form.dues_calculation === 'fixed' ? form.dues_amount || null : null, dues_percentage: form.dues_calculation === 'percentage' ? form.dues_percentage || null : null })
      setForm({ ...form, name: '', registry_number: '', dues_amount: '', dues_percentage: '' })
      onDone(t('sin.created'))
      await load()
    } catch (e) { onError(e) }
  }
  const archive = async (id: string) => {
    try { await api.post(`/unions/${id}/archive`); onDone(t('sin.archived')); await load() } catch (e) { onError(e) }
  }
  const loadDues = async () => {
    try { setDues((await api.get<{ data: Dues }>(`/unions/${selected}/dues-report?period=${period}`)).data) } catch (e) { onError(e) }
  }
  const loadBalances = async (id: string) => {
    try { setBalances((await api.get<{ data: Balance[] }>(`/unions/${id}/leave-balances`)).data) } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('unions.unions.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('sin.new_union')}</h2>
          <div><label className="form-label" htmlFor="su-entity">{t('sin.company')}</label>
            <select id="su-entity" className="form-control" value={form.legal_entity_id} onChange={(e) => setForm({ ...form, legal_entity_id: e.target.value })}>
              <option value="">{t('sin.choose')}</option>
              {entities.map((e) => <option key={e.id} value={e.id}>{e.name}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="su-name">{t('sin.name')}</label>
            <input id="su-name" className="form-control" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="su-reg">{t('sin.registry_number')}</label>
            <input id="su-reg" className="form-control" value={form.registry_number} onChange={(e) => setForm({ ...form, registry_number: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="su-calc">{t('sin.dues_calculation')}</label>
            <select id="su-calc" className="form-control" value={form.dues_calculation} onChange={(e) => setForm({ ...form, dues_calculation: e.target.value })}>
              <option value="fixed">{t('sin.dues_fixed')}</option><option value="percentage">{t('sin.dues_percentage')}</option>
            </select></div>
          {form.dues_calculation === 'fixed' ? (
            <div><label className="form-label" htmlFor="su-amount">{t('sin.dues_amount')}</label>
              <input id="su-amount" inputMode="decimal" className="form-control" value={form.dues_amount} onChange={(e) => setForm({ ...form, dues_amount: e.target.value })} /></div>
          ) : (
            <div><label className="form-label" htmlFor="su-pct">{t('sin.dues_percentage_value')}</label>
              <input id="su-pct" inputMode="decimal" className="form-control" value={form.dues_percentage} onChange={(e) => setForm({ ...form, dues_percentage: e.target.value })} /></div>
          )}
          <button type="button" className="btn btn-primary" onClick={() => void create()}>{t('sin.create')}</button>
        </section>
      )}
      {rows.length === 0 ? <EmptyState title={t('sin.no_unions')} text={t('sin.no_unions_text')} /> : (
        <table className="table table-sm">
          <thead><tr><th>{t('sin.name')}</th><th>{t('sin.company')}</th><th>{t('sin.dues')}</th><th>{t('sin.status')}</th><th /></tr></thead>
          <tbody>{rows.map((u) => (
            <tr key={u.id}>
              <td>{u.name}{u.registry_number && <div className="muted">{u.registry_number}</div>}</td>
              <td>{u.legal_entity_name}</td>
              <td>{u.dues_calculation === 'fixed' ? (u.dues_amount ? formatMoney(locale, u.dues_amount) : '—') : `${u.dues_percentage ?? '—'} %`}</td>
              <td><StatusBadge tone={u.status === 'active' ? 'ok' : 'gr'}>{t(`sin.union_${u.status}`)}</StatusBadge></td>
              <td style={{ display: 'flex', gap: 4 }}>
                {can('unions.unions.manage_leaves') && <button type="button" className="btn btn-tertiary" onClick={() => void loadBalances(u.id)}>{t('sin.leave_balances')}</button>}
                {can('unions.memberships.view') && <button type="button" className="btn btn-tertiary" onClick={() => setSelected(u.id)}>{t('sin.dues_report')}</button>}
                {u.status === 'active' && can('unions.unions.archive') && <button type="button" className="btn btn-tertiary" onClick={() => void archive(u.id)}>{t('sin.archive')}</button>}
              </td>
            </tr>
          ))}</tbody>
        </table>
      )}
      {selected !== '' && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('sin.dues_report')}</h2>
          <div style={{ display: 'flex', gap: 8, alignItems: 'end' }}>
            <div><label className="form-label" htmlFor="su-period">{t('sin.period')}</label>
              <input id="su-period" type="month" className="form-control" value={period} onChange={(e) => setPeriod(e.target.value)} /></div>
            <button type="button" className="btn btn-secondary" disabled={period === ''} onClick={() => void loadDues()}>{t('sin.show')}</button>
            {period !== '' && <ExportButton resource="union_dues" filters={{ union_id: selected, period }} />}
          </div>
          {dues && (dues.items.length === 0 ? <p className="muted">{t('sin.no_dues')}</p> : (
            <table className="table table-sm">
              <tbody>{dues.items.map((i) => <tr key={i.employment_id}><td>{i.employee_name}</td><td>{formatMoney(locale, i.amount)}</td></tr>)}</tbody>
              {dues.total && <tfoot><tr><th>{t('sin.total')}</th><th>{formatMoney(locale, dues.total)}</th></tr></tfoot>}
            </table>
          ))}
        </section>
      )}
      {balances && (
        <section className="card" style={{ padding: 16 }}>
          <h2>{t('sin.leave_balances')}</h2>
          <Notice tone="info">{t('sin.leave_note')}</Notice>
          <table className="table table-sm">
            <thead><tr><th>{t('sin.representative')}</th><th>{t('sin.granted')}</th><th>{t('sin.used')}</th><th>{t('sin.remaining')}</th></tr></thead>
            <tbody>{balances.map((b) => (
              <tr key={b.id}><td>{b.employee_name}</td><td>{b.granted_days}</td><td>{b.used_days}</td>
                <td>{b.exceeded ? <StatusBadge tone="er">{b.remaining_days}</StatusBadge> : b.remaining_days}</td></tr>
            ))}</tbody>
          </table>
        </section>
      )}
    </div>
  )
}

function MembersTab({ onError, onDone }: Props) {
  const { t } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Membership[]>([])
  const [unions, setUnions] = useState<Option[]>([])
  const [person, setPerson] = useState<Person | null>(null)
  const [form, setForm] = useState({ union_id: '', valid_from: '', dues_authorized: false, authorization_document_id: '', is_representative: false, representative_role: '' })
  const [end, setEnd] = useState<Record<string, { valid_to: string; end_reason: string }>>({})

  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Membership[] }>('/union-memberships')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => {
    void load()
    void loadOptions('/unions?status=active').then(setUnions).catch(onError)
  }, [load, onError])

  const create = async () => {
    try {
      await api.post('/union-memberships', { ...form, employment_id: person?.id, authorization_document_id: form.authorization_document_id || null, representative_role: form.representative_role || null })
      setPerson(null)
      onDone(t('sin.member_created'))
      await load()
    } catch (e) { onError(e) }
  }
  const finish = async (id: string) => {
    try { await api.request(`/union-memberships/${id}`, 'PATCH', end[id]); onDone(t('sin.member_ended')); await load() } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <Notice tone="warn">{t('sin.sensitive_note')}</Notice>
      {can('unions.memberships.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('sin.new_member')}</h2>
          <div><label className="form-label" htmlFor="sm-union">{t('sin.union')}</label>
            <select id="sm-union" className="form-control" value={form.union_id} onChange={(e) => setForm({ ...form, union_id: e.target.value })}>
              <option value="">{t('sin.choose')}</option>
              {unions.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </select></div>
          <PersonPicker label={t('sin.worker')} value={person} onChange={setPerson} search={searchEmployments} />
          <div><label className="form-label" htmlFor="sm-from">{t('sin.valid_from')}</label>
            <input id="sm-from" type="date" className="form-control" value={form.valid_from} onChange={(e) => setForm({ ...form, valid_from: e.target.value })} /></div>
          <label><input type="checkbox" checked={form.dues_authorized} onChange={(e) => setForm({ ...form, dues_authorized: e.target.checked })} /> {t('sin.dues_authorized')}</label>
          {form.dues_authorized && (
            <div><label className="form-label" htmlFor="sm-doc">{t('sin.authorization_document')}</label>
              <input id="sm-doc" className="form-control" value={form.authorization_document_id} onChange={(e) => setForm({ ...form, authorization_document_id: e.target.value })} /></div>
          )}
          <label><input type="checkbox" checked={form.is_representative} onChange={(e) => setForm({ ...form, is_representative: e.target.checked })} /> {t('sin.is_representative')}</label>
          {form.is_representative && (
            <div><label className="form-label" htmlFor="sm-role">{t('sin.representative_role')}</label>
              <input id="sm-role" className="form-control" value={form.representative_role} onChange={(e) => setForm({ ...form, representative_role: e.target.value })} /></div>
          )}
          <button type="button" className="btn btn-primary" disabled={!person} onClick={() => void create()}>{t('sin.register')}</button>
        </section>
      )}
      {rows.length === 0 ? <EmptyState title={t('sin.no_members')} text={t('sin.no_members_text')} /> : (
        <table className="table table-sm">
          <thead><tr><th>{t('sin.worker')}</th><th>{t('sin.union')}</th><th>{t('sin.validity')}</th><th>{t('sin.dues_authorized')}</th><th>{t('sin.status')}</th><th /></tr></thead>
          <tbody>{rows.map((m) => (
            <tr key={m.id}>
              <td>{m.employee_name}{m.is_representative && <div className="muted">{m.representative_role ?? t('sin.is_representative')}</div>}</td>
              <td>{m.union_name}</td>
              <td>{m.valid_from} → {m.valid_to ?? t('sin.open')}</td>
              <td>{m.dues_authorized ? t('sin.yes') : t('sin.no')}</td>
              <td><StatusBadge tone={m.state === 'current' ? 'ok' : m.state === 'future' ? 'in' : 'gr'}>{t(`sin.state_${m.state}`)}</StatusBadge></td>
              <td>{m.valid_to === null && can('unions.memberships.update') && (
                <div style={{ display: 'flex', gap: 4 }}>
                  <input type="date" aria-label={t('sin.valid_to')} className="form-control" value={end[m.id]?.valid_to ?? ''} onChange={(e) => setEnd({ ...end, [m.id]: { valid_to: e.target.value, end_reason: end[m.id]?.end_reason ?? '' } })} />
                  <input aria-label={t('sin.end_reason')} placeholder={t('sin.end_reason')} className="form-control" value={end[m.id]?.end_reason ?? ''} onChange={(e) => setEnd({ ...end, [m.id]: { valid_to: end[m.id]?.valid_to ?? '', end_reason: e.target.value } })} />
                  <button type="button" className="btn btn-tertiary" onClick={() => void finish(m.id)}>{t('sin.end')}</button>
                </div>
              )}</td>
            </tr>
          ))}</tbody>
        </table>
      )}
    </div>
  )
}

function AgreementsTab({ onError, onDone }: Props) {
  const { t } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Agreement[]>([])
  const [unions, setUnions] = useState<Option[]>([])
  const [concepts, setConcepts] = useState<Option[]>([])
  const [form, setForm] = useState({ union_id: '', title: '', valid_from: '', valid_to: '', coverage: 'members_only' })
  const [clause, setClause] = useState({ title: '', kind: 'economic', payroll_concept_id: '', amount: '', leave_days_per_year: '' })

  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Agreement[] }>('/collective-agreements')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => {
    void load()
    void loadOptions('/unions?status=active').then(setUnions).catch(onError)
    void loadOptions('/payroll-concepts').then(setConcepts).catch(() => setConcepts([]))
  }, [load, onError])

  const create = async () => {
    const clauses = clause.title.trim() === '' ? [] : [{ title: clause.title, kind: clause.kind,
      ...(clause.kind === 'economic' ? { payroll_concept_id: clause.payroll_concept_id, amount: { amount: clause.amount, currency: 'PEN' } } : {}),
      ...(clause.kind === 'leave' ? { leave_days_per_year: clause.leave_days_per_year } : {}) }]
    try {
      await api.post('/collective-agreements', { ...form, valid_to: form.valid_to || null, clauses })
      setForm({ ...form, title: '', valid_from: '', valid_to: '' })
      setClause({ title: '', kind: 'economic', payroll_concept_id: '', amount: '', leave_days_per_year: '' })
      onDone(t('sin.agreement_created'))
      await load()
    } catch (e) { onError(e) }
  }
  const act = async (fn: () => Promise<unknown>) => {
    try { await fn(); onDone(t('sin.done')); await load() } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('unions.agreements.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('sin.new_agreement')}</h2>
          <div><label className="form-label" htmlFor="sa-union">{t('sin.union')}</label>
            <select id="sa-union" className="form-control" value={form.union_id} onChange={(e) => setForm({ ...form, union_id: e.target.value })}>
              <option value="">{t('sin.choose')}</option>
              {unions.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="sa-title">{t('sin.agreement_title')}</label>
            <input id="sa-title" className="form-control" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="sa-from">{t('sin.valid_from')}</label>
            <input id="sa-from" type="date" className="form-control" value={form.valid_from} onChange={(e) => setForm({ ...form, valid_from: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="sa-to">{t('sin.valid_to')}</label>
            <input id="sa-to" type="date" className="form-control" value={form.valid_to} onChange={(e) => setForm({ ...form, valid_to: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="sa-cov">{t('sin.coverage')}</label>
            <select id="sa-cov" className="form-control" value={form.coverage} onChange={(e) => setForm({ ...form, coverage: e.target.value })}>
              <option value="members_only">{t('sin.coverage_members_only')}</option><option value="all_workers">{t('sin.coverage_all_workers')}</option>
            </select></div>
          <h3 style={{ width: '100%' }}>{t('sin.first_clause')}</h3>
          <div><label className="form-label" htmlFor="sc-title">{t('sin.clause_title')}</label>
            <input id="sc-title" className="form-control" value={clause.title} onChange={(e) => setClause({ ...clause, title: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="sc-kind">{t('sin.clause_kind')}</label>
            <select id="sc-kind" className="form-control" value={clause.kind} onChange={(e) => setClause({ ...clause, kind: e.target.value })}>
              {['economic', 'working_conditions', 'leave', 'other'].map((k) => <option key={k} value={k}>{t(`sin.kind_${k}`)}</option>)}
            </select></div>
          {clause.kind === 'economic' && (<>
            <div><label className="form-label" htmlFor="sc-concept">{t('sin.concept')}</label>
              <select id="sc-concept" className="form-control" value={clause.payroll_concept_id} onChange={(e) => setClause({ ...clause, payroll_concept_id: e.target.value })}>
                <option value="">{t('sin.choose')}</option>
                {concepts.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="sc-amount">{t('sin.amount')}</label>
              <input id="sc-amount" inputMode="decimal" className="form-control" value={clause.amount} onChange={(e) => setClause({ ...clause, amount: e.target.value })} /></div>
          </>)}
          {clause.kind === 'leave' && (
            <div><label className="form-label" htmlFor="sc-days">{t('sin.leave_days')}</label>
              <input id="sc-days" inputMode="decimal" className="form-control" value={clause.leave_days_per_year} onChange={(e) => setClause({ ...clause, leave_days_per_year: e.target.value })} /></div>
          )}
          <button type="button" className="btn btn-primary" onClick={() => void create()}>{t('sin.create')}</button>
        </section>
      )}
      {rows.length === 0 ? <EmptyState title={t('sin.no_agreements')} text={t('sin.no_agreements_text')} /> : (
        <table className="table table-sm">
          <thead><tr><th>{t('sin.agreement_title')}</th><th>{t('sin.union')}</th><th>{t('sin.validity')}</th><th>{t('sin.status')}</th><th /></tr></thead>
          <tbody>{rows.map((a) => (
            <tr key={a.id}>
              <td>{a.title}{a.continuity_decision && <div className="muted">{t(`sin.decision_${a.continuity_decision}`)}</div>}</td>
              <td>{a.union_name}</td>
              <td>{a.valid_from} → {a.valid_to ?? t('sin.open')}</td>
              <td><StatusBadge tone={a.status === 'active' ? 'ok' : a.status === 'negotiating' ? 'in' : 'gr'}>{t(`sin.agreement_${a.status}`)}</StatusBadge></td>
              <td style={{ display: 'flex', gap: 4 }}>
                {a.allowed_actions.includes('activate') && can('unions.agreements.activate') && <button type="button" className="btn btn-secondary" onClick={() => void act(() => api.post(`/collective-agreements/${a.id}/activate`))}>{t('sin.activate')}</button>}
                {a.allowed_actions.includes('decide_continuity') && can('unions.agreements.update') && (
                  <select aria-label={t('sin.continuity')} className="form-control" value="" onChange={(e) => void act(() => api.request(`/collective-agreements/${a.id}`, 'PATCH', { continuity_decision: e.target.value }))}>
                    <option value="">{t('sin.continuity')}</option>
                    {['new_agreement', 'extended_by_agreement', 'ended'].map((d) => <option key={d} value={d}>{t(`sin.decision_${d}`)}</option>)}
                  </select>
                )}
              </td>
            </tr>
          ))}</tbody>
        </table>
      )}
    </div>
  )
}
