'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { loadOptions, searchEmployments, type Option } from '@/modules/careers/careers'
import { useSession } from '@/modules/session/SessionProvider'
import { useCurrency } from '@/modules/session/useCurrency'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { CATEGORIES, ENROLLMENT_TONE, money, type Benefit, type Enrollment, type EnrollmentWindow, type UnitCost } from './types'

type Props = { onError: (e: unknown) => void; onDone: (msg: string) => void }

/**
 * Talento → Beneficios (BNF-1 a BNF-5): catálogo con costos, concepto de planilla y reglas de elegibilidad; inscripciones
 * con aprobación; ventanas de inscripción y costo por unidad. Elegibilidad, prorrateos y cargos de planilla los calcula
 * la API; cada pestaña aparece con su permiso y el servidor lo vuelve a validar.
 */
export function BenefitsScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('bnf.error')), [t])
  const onDone = useCallback((msg: string) => { setError(null); toast(msg) }, [toast])

  const items: TabItem[] = []
  if (can('benefits.benefits.view')) items.push({ id: 'catalog', label: t('bnf.tab_catalog'), content: <CatalogTab onError={onError} onDone={onDone} /> })
  if (can('benefits.enrollments.view')) items.push({ id: 'enrollments', label: t('bnf.tab_enrollments'), content: <EnrollmentsTab onError={onError} onDone={onDone} /> })
  if (can('benefits.benefits.view')) items.push({ id: 'windows', label: t('bnf.tab_windows'), content: <WindowsTab onError={onError} onDone={onDone} /> })
  if (can('benefits.benefits.cost.view')) items.push({ id: 'costs', label: t('bnf.tab_costs'), content: <CostsTab onError={onError} /> })
  const [tab, setTab] = useState(items[0]?.id ?? 'catalog')

  return (
    <>
      <PageHeader title={t('bnf.title')} sub={t('bnf.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length > 0 && <Tabs items={items} value={tab} onChange={setTab} label={t('bnf.title')} />}
        {toastNode}
      </main>
    </>
  )
}

const EMPTY = { code: '', name: '', category: 'health_plan', provider_name: '', cost_employee: '', cost_employer: '', currency: '', payroll_concept_id: '', employer_payroll_concept_id: '', requires_approval: false, allows_dependents: false, max_dependents: '', usage_instructions: '', org_unit_id: '' }

function CatalogTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Benefit[]>([])
  const [showArchived, setShowArchived] = useState(false)
  const currency = useCurrency()
  const [form, setForm] = useState({ ...EMPTY, currency })
  const [units, setUnits] = useState<Option[]>([])
  const [concepts, setConcepts] = useState<Array<Option & { kind: string }>>([])

  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Benefit[] }>(`/benefits${showArchived ? '?filter[status]=archived' : ''}`)).data) } catch (e) { onError(e) }
  }, [showArchived, onError])
  useEffect(() => { void load() }, [load])
  useEffect(() => {
    if (!can('benefits.benefits.create')) return
    loadOptions('/org-units').then(setUnits).catch(onError)
    api.get<{ data: Array<{ id: string; code: string; name: string; kind: string }> }>('/payroll-concepts?per_page=200')
      .then((r) => setConcepts(r.data.map((c) => ({ id: c.id, name: `${c.code} · ${c.name}`, kind: c.kind })))).catch(loadFailed(() => setConcepts([])))
  }, [can, onError])

  const create = async () => {
    const amount = (v: string) => (v ? { amount: v, currency: form.currency } : null)
    try {
      await api.post('/benefits', {
        code: form.code, name: form.name, category: form.category, provider_name: form.provider_name || null, currency: form.currency,
        cost_employee: amount(form.cost_employee), cost_employer: amount(form.cost_employer),
        payroll_concept_id: form.payroll_concept_id || null, employer_payroll_concept_id: form.employer_payroll_concept_id || null,
        requires_approval: form.requires_approval, allows_dependents: form.allows_dependents,
        max_dependents: form.max_dependents ? Number.parseInt(form.max_dependents, 10) : null, usage_instructions: form.usage_instructions || null,
        rules: form.org_unit_id ? [{ org_unit_id: form.org_unit_id, include_subunits: true }] : [],
      })
      setForm({ ...EMPTY, currency }); onDone(t('bnf.created')); await load()
    } catch (e) { onError(e) }
  }

  const act = async (b: Benefit, action: 'archive' | 'restore') => {
    const body: Record<string, string> = {}
    if (action === 'archive') {
      const reason = await askText(t('bnf.prompt_archive'))
      if (!reason) return
      body.reason = reason
    }
    try { await api.post(`/benefits/${b.id}/${action}`, body); onDone(t('bnf.done')); await load() } catch (e) { onError(e) }
  }

  const field = (k: keyof typeof EMPTY, label: string, type = 'text') => (
    <div><label className="form-label" htmlFor={`bnf-${k}`}>{label}</label>
      <input id={`bnf-${k}`} className="form-control" type={type} value={String(form[k])} onChange={(e) => setForm({ ...form, [k]: e.target.value })} /></div>
  )

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('benefits.benefits.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('bnf.new')}</h2>
          {field('code', t('bnf.code'))}
          {field('name', t('bnf.name'))}
          <div><label className="form-label" htmlFor="bnf-category">{t('bnf.category')}</label>
            <select id="bnf-category" className="form-control" value={form.category} onChange={(e) => setForm({ ...form, category: e.target.value })}>
              {CATEGORIES.map((c) => <option key={c} value={c}>{t(`bnf.cat_${c}`)}</option>)}
            </select></div>
          {field('provider_name', t('bnf.provider'))}
          {field('currency', t('bnf.currency'))}
          {field('cost_employee', t('bnf.cost_employee'))}
          {field('cost_employer', t('bnf.cost_employer'))}
          <div><label className="form-label" htmlFor="bnf-ded">{t('bnf.concept_employee')}</label>
            <select id="bnf-ded" className="form-control" value={form.payroll_concept_id} onChange={(e) => setForm({ ...form, payroll_concept_id: e.target.value })}>
              <option value="">{t('bnf.none')}</option>
              {concepts.filter((c) => c.kind === 'deduction').map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="bnf-ear">{t('bnf.concept_employer')}</label>
            <select id="bnf-ear" className="form-control" value={form.employer_payroll_concept_id} onChange={(e) => setForm({ ...form, employer_payroll_concept_id: e.target.value })}>
              <option value="">{t('bnf.none')}</option>
              {concepts.filter((c) => c.kind !== 'deduction').map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="bnf-unit">{t('bnf.rule_unit')}</label>
            <select id="bnf-unit" className="form-control" value={form.org_unit_id} onChange={(e) => setForm({ ...form, org_unit_id: e.target.value })}>
              <option value="">{t('bnf.everyone')}</option>
              {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </select></div>
          <label><input type="checkbox" checked={form.requires_approval} onChange={(e) => setForm({ ...form, requires_approval: e.target.checked })} /> {t('bnf.requires_approval')}</label>
          <label><input type="checkbox" checked={form.allows_dependents} onChange={(e) => setForm({ ...form, allows_dependents: e.target.checked })} /> {t('bnf.allows_dependents')}</label>
          {form.allows_dependents && field('max_dependents', t('bnf.max_dependents'), 'number')}
          {field('usage_instructions', t('bnf.usage'))}
          <button type="button" className="btn btn-primary" disabled={!form.code || !form.name} onClick={() => void create()}>{t('bnf.create')}</button>
          <p className="sub2" style={{ width: '100%' }}>{t('bnf.payroll_note')}</p>
        </section>
      )}
      <label><input type="checkbox" checked={showArchived} onChange={(e) => setShowArchived(e.target.checked)} /> {t('bnf.show_archived')}</label>
      {rows.length === 0 ? <EmptyState title={t('bnf.empty_title')} text={t('bnf.empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('bnf.name')}</th><th>{t('bnf.category')}</th><th>{t('bnf.cost_employee')}</th><th>{t('bnf.cost_employer')}</th><th>{t('bnf.enrolled')}</th><th>{t('bnf.status')}</th><th /></tr></thead>
          <tbody>
            {rows.map((b) => (
              <tr key={b.id}>
                <td>{b.code} · {b.name}{b.provider_name && <div className="sub2">{b.provider_name}</div>}</td>
                <td>{t(`bnf.cat_${b.category}`)}</td>
                <td>{money(locale, b.cost_employee)}</td>
                <td>{b.cost_employer === undefined ? t('bnf.restricted') : money(locale, b.cost_employer)}</td>
                <td>{b.enrolled_count}</td>
                <td><StatusBadge tone={b.status === 'active' ? 'ok' : 'gr'}>{t(`bnf.status_${b.status}`)}</StatusBadge></td>
                <td>{can('benefits.benefits.archive') && b.allowed_actions.map((a) => (a === 'archive' || a === 'restore') && (
                  <button key={a} type="button" className="btn btn-tertiary" onClick={() => void act(b, a)}>{t(`bnf.action_${a}`)}</button>
                ))}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  )
}

function EnrollmentsTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Enrollment[]>([])
  const [status, setStatus] = useState('requested')
  const [benefits, setBenefits] = useState<Option[]>([])
  const [person, setPerson] = useState<Person | null>(null)
  const [benefit, setBenefit] = useState('')

  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Enrollment[] }>(`/benefit-enrollments${status ? `?filter[status]=${status}` : ''}`)).data) } catch (e) { onError(e) }
  }, [status, onError])
  useEffect(() => { void load() }, [load])
  useEffect(() => { loadOptions('/benefits').then(setBenefits).catch(onError) }, [onError])

  const enroll = async () => {
    if (!person || !benefit) return
    const exception = await askText(t('bnf.prompt_exception'), { optional: true })
    if (exception === null) return
    try {
      await api.post('/benefit-enrollments', { benefit_id: benefit, employment_id: person.id, accept_cost: true, exception_reason: exception || undefined })
      setPerson(null); onDone(t('bnf.enrolled_done')); await load()
    } catch (e) { onError(e) }
  }

  const act = async (e: Enrollment, action: string) => {
    const body: Record<string, string> = {}
    if (action === 'reject' || action === 'end') {
      const reason = await askText(t(`bnf.prompt_${action}`))
      if (!reason) return
      body.reason = reason
    }
    try { await api.post(`/benefit-enrollments/${e.id}/${action}`, body); onDone(t('bnf.done')); await load() } catch (err) { onError(err) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('benefits.enrollments.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('bnf.enroll_title')}</h2>
          <PersonPicker label={t('bnf.person')} value={person} onChange={setPerson} search={searchEmployments} />
          <div><label className="form-label" htmlFor="bnf-enroll-benefit">{t('bnf.benefit')}</label>
            <select id="bnf-enroll-benefit" className="form-control" value={benefit} onChange={(e) => setBenefit(e.target.value)}>
              <option value="">{t('bnf.choose')}</option>
              {benefits.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select></div>
          <button type="button" className="btn btn-primary" disabled={!person || !benefit} onClick={() => void enroll()}>{t('bnf.enroll')}</button>
          <p className="sub2" style={{ width: '100%' }}>{t('bnf.enroll_note')}</p>
        </section>
      )}
      <div><label className="form-label" htmlFor="bnf-status">{t('bnf.status')}</label>
        <select id="bnf-status" className="form-control" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">{t('bnf.all')}</option>
          {(['requested', 'active', 'rejected', 'ended', 'cancelled'] as const).map((s) => <option key={s} value={s}>{t(`bnf.enr_${s}`)}</option>)}
        </select></div>
      {rows.length === 0 ? <EmptyState title={t('bnf.enr_empty_title')} text={t('bnf.enr_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('bnf.person')}</th><th>{t('bnf.benefit')}</th><th>{t('bnf.starts_on')}</th><th>{t('bnf.cost_employee')}</th><th>{t('bnf.status')}</th><th /></tr></thead>
          <tbody>
            {rows.map((e) => (
              <tr key={e.id}>
                <td>{e.person_name ?? e.employee_code}{e.outside_window && <div className="sub2">{t('bnf.outside_window', { reason: e.exception_reason ?? '' })}</div>}</td>
                <td>{e.benefit_name}{e.plan_name && <div className="sub2">{e.plan_name}</div>}{e.dependents.length > 0 && <div className="sub2">{t('bnf.dependents_count', { count: e.dependents.length })}</div>}</td>
                <td>{formatDate(locale, e.starts_on)}{e.ends_on && ` – ${formatDate(locale, e.ends_on)}`}</td>
                <td>{money(locale, e.cost_employee)}</td>
                <td><StatusBadge tone={ENROLLMENT_TONE[e.status]}>{t(`bnf.enr_${e.status}`)}</StatusBadge></td>
                <td>{e.allowed_actions.filter((a) => can(`benefits.enrollments.${a}`)).map((a) => (
                  <button key={a} type="button" className="btn btn-tertiary" onClick={() => void act(e, a)}>{t(`bnf.action_${a}`)}</button>
                ))}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  )
}

function WindowsTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<EnrollmentWindow[]>([])
  const [form, setForm] = useState({ name: '', opens_on: localToday(), closes_on: localToday() })

  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: EnrollmentWindow[] }>('/benefit-enrollment-windows')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])

  const create = async () => {
    try { await api.post('/benefit-enrollment-windows', form); setForm({ ...form, name: '' }); onDone(t('bnf.window_created')); await load() } catch (e) { onError(e) }
  }
  const archive = async (w: EnrollmentWindow) => {
    const reason = await askText(t('bnf.prompt_archive'))
    if (!reason) return
    try { await api.post(`/benefit-enrollment-windows/${w.id}/archive`, { reason }); onDone(t('bnf.done')); await load() } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <Notice tone="info">{t('bnf.windows_note')}</Notice>
      {can('benefits.benefits.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <div><label className="form-label" htmlFor="bnf-w-name">{t('bnf.name')}</label>
            <input id="bnf-w-name" className="form-control" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="bnf-w-open">{t('bnf.opens_on')}</label>
            <input id="bnf-w-open" type="date" className="form-control" value={form.opens_on} onChange={(e) => setForm({ ...form, opens_on: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="bnf-w-close">{t('bnf.closes_on')}</label>
            <input id="bnf-w-close" type="date" className="form-control" value={form.closes_on} onChange={(e) => setForm({ ...form, closes_on: e.target.value })} /></div>
          <button type="button" className="btn btn-primary" disabled={!form.name} onClick={() => void create()}>{t('bnf.window_create')}</button>
        </section>
      )}
      {rows.length === 0 ? <EmptyState title={t('bnf.windows_empty_title')} text={t('bnf.windows_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('bnf.name')}</th><th>{t('bnf.benefit')}</th><th>{t('bnf.opens_on')}</th><th>{t('bnf.closes_on')}</th><th>{t('bnf.status')}</th><th /></tr></thead>
          <tbody>
            {rows.map((w) => (
              <tr key={w.id}>
                <td>{w.name}</td>
                <td>{w.benefit_name ?? t('bnf.all_benefits')}</td>
                <td>{formatDate(locale, w.opens_on)}</td>
                <td>{formatDate(locale, w.closes_on)}</td>
                <td><StatusBadge tone={w.is_open ? 'ok' : 'gr'}>{w.is_open ? t('bnf.window_open') : t('bnf.window_closed')}</StatusBadge></td>
                <td>{can('benefits.benefits.archive') && w.allowed_actions.includes('archive') && (
                  <button type="button" className="btn btn-tertiary" onClick={() => void archive(w)}>{t('bnf.action_archive')}</button>
                )}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  )
}

function CostsTab({ onError }: { onError: (e: unknown) => void }) {
  const { t, locale } = useT()
  const [asOf, setAsOf] = useState(localToday())
  const [data, setData] = useState<UnitCost | null>(null)

  useEffect(() => {
    api.get<{ data: UnitCost }>(`/benefit-costs?as_of=${asOf}`).then((r) => setData(r.data)).catch(onError)
  }, [asOf, onError])

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <div><label className="form-label" htmlFor="bnf-asof">{t('bnf.as_of')}</label>
        <input id="bnf-asof" type="date" className="form-control" value={asOf} onChange={(e) => setAsOf(e.target.value)} /></div>
      {data && (data.units.length === 0 ? <EmptyState title={t('bnf.costs_empty_title')} text={t('bnf.costs_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('bnf.unit')}</th><th>{t('bnf.people')}</th><th>{t('bnf.cost_employer')}</th><th>{t('bnf.cost_employee')}</th></tr></thead>
          <tbody>
            {data.units.map((u) => (
              <tr key={`${u.org_unit_id}-${u.employer_cost.currency}`}>
                <td>{u.org_unit_name}</td><td>{u.people}</td><td>{money(locale, u.employer_cost)}</td><td>{money(locale, u.employee_cost)}</td>
              </tr>
            ))}
          </tbody>
          <tfoot><tr><th>{t('bnf.total')}</th><th /><th>{data.totals.employer_cost.map((m) => money(locale, m)).join(' · ')}</th><th /></tr></tfoot>
        </table>
      ))}
    </div>
  )
}
