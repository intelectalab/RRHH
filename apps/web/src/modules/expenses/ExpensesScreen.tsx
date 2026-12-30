'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { ask, askConfirm, askText } from '@/ui/dialogs'
import { loadOptions, type Option } from '@/modules/careers/careers'
import { EntitySelect, useEntityChoice } from '@/modules/session/EntitySelect'
import { useSession } from '@/modules/session/SessionProvider'
import { useCurrency } from '@/modules/session/useCurrency'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { ADVANCE_TONE, REPORT_TONE, money, type ExpenseCategory, type ExpensePolicy, type ExpenseReport, type TravelAdvance } from './types'

type Props = { onError: (e: unknown) => void; onDone: (msg: string) => void }

/**
 * Nómina → Gastos y viáticos (GAS-2 a GAS-6): bandeja del jefe y de finanzas con las alertas de política, anticipos de
 * viáticos, lotes de reembolso, asiento contable y políticas con topes. Topes, conversión, saldos y asientos los calcula
 * la API; cada pestaña aparece con su permiso y el servidor lo vuelve a validar.
 */
export function ExpensesScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('gas.error')), [t])
  const onDone = useCallback((msg: string) => { setError(null); toast(msg) }, [toast])

  const items: TabItem[] = []
  if (can('expenses.reports.approve')) items.push({ id: 'manager', label: t('gas.tab_manager'), content: <ReportsTab queue="manager" onError={onError} onDone={onDone} /> })
  if (can('expenses.reports.review')) items.push({ id: 'finance', label: t('gas.tab_finance'), content: <ReportsTab queue="finance" onError={onError} onDone={onDone} /> })
  if (can('expenses.reports.view')) items.push({ id: 'all', label: t('gas.tab_all'), content: <ReportsTab queue="" onError={onError} onDone={onDone} /> })
  if (can('expenses.advances.view')) items.push({ id: 'advances', label: t('gas.tab_advances'), content: <AdvancesTab onError={onError} onDone={onDone} /> })
  if (can('expenses.reports.mark_paid') || can('expenses.reports.review')) items.push({ id: 'payments', label: t('gas.tab_payments'), content: <PaymentsTab onError={onError} onDone={onDone} /> })
  if (can('expenses.policies.view')) items.push({ id: 'policies', label: t('gas.tab_policies'), content: <PoliciesTab onError={onError} onDone={onDone} /> })
  const [tab, setTab] = useState(items[0]?.id ?? 'all')

  return (
    <>
      <PageHeader title={t('gas.title')} sub={t('gas.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length > 0 && <Tabs items={items} value={tab} onChange={setTab} label={t('gas.title')} />}
        {toastNode}
      </main>
    </>
  )
}

function ReportsTab({ queue, onError, onDone }: Props & { queue: string }) {
  const { t, locale } = useT()
  const [rows, setRows] = useState<ExpenseReport[]>([])
  const [open, setOpen] = useState<ExpenseReport | null>(null)

  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: ExpenseReport[] }>(`/expense-reports${queue ? `?queue=${queue}` : ''}`)).data) } catch (e) { onError(e) }
  }, [queue, onError])
  useEffect(() => { void load() }, [load])

  const show = async (r: ExpenseReport) => {
    try { setOpen((await api.get<{ data: ExpenseReport }>(`/expense-reports/${r.id}`)).data) } catch (e) { onError(e) }
  }

  const act = async (r: ExpenseReport, action: string) => {
    const body: Record<string, unknown> = {}
    if (action === 'observe' || action === 'reject') {
      const reason = await askText(t('gas.prompt_reason'))
      if (!reason) return
      body.reason = reason
    }
    if (action === 'finance-approve') {
      const v = await ask({ title: t('gas.payment_channel'), fields: [{ name: 'channel', label: t('gas.payment_channel'), type: 'select',
        options: [{ value: 'payroll', label: t('gas.channel_payroll') }, { value: 'treasury', label: t('gas.channel_treasury') }] }] })
      if (!v) return
      body.payment_channel = v.channel
      if (r.alerts.possible_duplicates > 0) {
        if (!(await askConfirm(t('gas.confirm_duplicates')))) return
        body.confirm_duplicates = true
      }
    }
    if (action === 'mark-paid') body.paid_on = localToday()
    try { await api.post(`/expense-reports/${r.id}/${action}`, body); setOpen(null); onDone(t('gas.done')); await load() } catch (e) { onError(e) }
  }

  const alerts = (r: ExpenseReport) => {
    const out: string[] = []
    if (r.alerts.over_limit) out.push(t('gas.alert_over_limit', { count: r.alerts.over_limit }))
    if (r.alerts.possible_duplicates) out.push(t('gas.alert_duplicates', { count: r.alerts.possible_duplicates }))
    if (r.alerts.late) out.push(t('gas.alert_late', { count: r.alerts.late }))
    if (r.alerts.missing_receipts) out.push(t('gas.alert_receipts', { count: r.alerts.missing_receipts }))
    return out
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {rows.length === 0 ? <EmptyState title={t('gas.reports_empty_title')} text={t('gas.reports_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('gas.number')}</th><th>{t('gas.employee')}</th><th>{t('gas.total')}</th><th>{t('gas.reimbursable')}</th><th>{t('gas.alerts')}</th><th>{t('gas.status')}</th><th /></tr></thead>
          <tbody>{rows.map((r) => (
            <tr key={r.id}>
              <td>{r.number}<div className="sub2">{r.title}</div></td><td>{r.employee_name}</td><td>{money(locale, r.total)}</td><td>{money(locale, r.reimbursable)}</td>
              <td>{alerts(r).map((a) => <StatusBadge key={a} tone="wa">{a}</StatusBadge>)}</td>
              <td><StatusBadge tone={REPORT_TONE[r.status]}>{t(`gas.st_${r.status}`)}</StatusBadge></td>
              <td><button type="button" className="btn btn-tertiary" onClick={() => void show(r)}>{t('gas.open')}</button></td>
            </tr>
          ))}</tbody>
        </table>
      )}
      {open && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{open.number} · {open.title}</h2>
          <p className="sub2">{open.employee_name}{open.advance && ` · ${t('gas.advance_applied', { amount: money(locale, open.advance) })}`}</p>
          <table className="table">
            <thead><tr><th>{t('gas.date')}</th><th>{t('gas.category')}</th><th>{t('gas.amount')}</th><th>{t('gas.limit')}</th><th>{t('gas.excess')}</th><th>{t('gas.notes')}</th></tr></thead>
            <tbody>{(open.items ?? []).map((i) => (
              <tr key={i.id}>
                <td>{formatDate(locale, i.expense_date)}</td><td>{i.category_name}{i.merchant && <div className="sub2">{i.merchant}</div>}</td>
                <td>{money(locale, i.amount)}{i.converted && i.converted.currency !== i.amount.currency && <div className="sub2">{money(locale, i.converted)}</div>}</td>
                <td>{money(locale, i.policy_limit)}</td><td>{money(locale, i.excess)}</td>
                <td>
                  {i.justification && <div>{i.justification}</div>}
                  {i.late_exception && <div className="sub2">{i.late_exception}</div>}
                  {i.possible_duplicate && <StatusBadge tone="er">{t('gas.duplicate')}</StatusBadge>}
                  {!i.has_receipt && i.receipt_required && <StatusBadge tone="wa">{t('gas.no_receipt')}</StatusBadge>}
                  {i.has_receipt && <a href={`/api/v1/expense-reports/${open.id}/items/${i.id}/receipt`}>{t('gas.receipt')}</a>}
                </td>
              </tr>
            ))}</tbody>
          </table>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <button type="button" className="btn btn-secondary" onClick={() => setOpen(null)}>{t('gas.close')}</button>
            {open.allowed_actions.filter((a) => a !== 'submit' && a !== 'cancel').map((a) => (
              <button key={a} type="button" className="btn btn-primary" onClick={() => void act(open, a)}>{t(`gas.action_${a.replaceAll('-', '_')}`)}</button>
            ))}
          </div>
        </section>
      )}
    </div>
  )
}

function AdvancesTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const [rows, setRows] = useState<TravelAdvance[]>([])
  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: TravelAdvance[] }>('/travel-advances')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])

  const act = async (a: TravelAdvance, action: string) => {
    const body: Record<string, unknown> = {}
    if (action === 'reject') {
      const reason = await askText(t('gas.prompt_reason'))
      if (!reason) return
      body.reason = reason
    }
    if (action === 'deliver') body.paid_on = localToday()
    if (action === 'close' && a.settlement_outcome === 'return_to_company') {
      const v = await ask({ title: t('gas.settle_title'), fields: [{ name: 'how', label: t('gas.settle_title'), type: 'select',
        options: [{ value: 'returned', label: t('gas.settle_returned') }, { value: 'deduct', label: t('gas.settle_deduct') }] }] })
      if (!v) return
      if (v.how === 'returned') body.resolution = 'returned'
    }
    try { await api.post(`/travel-advances/${a.id}/${action}`, body); onDone(t('gas.done')); await load() } catch (e) { onError(e) }
  }

  return rows.length === 0 ? <EmptyState title={t('gas.advances_empty_title')} text={t('gas.advances_empty_text')} /> : (
    <table className="table">
      <thead><tr><th>{t('gas.employee')}</th><th>{t('gas.trip')}</th><th>{t('gas.amount')}</th><th>{t('gas.due_on')}</th><th>{t('gas.balance')}</th><th>{t('gas.status')}</th><th /></tr></thead>
      <tbody>{rows.map((a) => (
        <tr key={a.id}>
          <td>{a.employee_name}</td>
          <td>{a.destination}<div className="sub2">{formatDate(locale, a.starts_on)} – {formatDate(locale, a.ends_on)} · {a.purpose}</div></td>
          <td>{money(locale, a.amount)}{a.suggested && <div className="sub2">{t('gas.suggested', { amount: money(locale, a.suggested) })}</div>}</td>
          <td>{a.due_on ? formatDate(locale, a.due_on) : '—'}</td>
          <td>{money(locale, a.balance)}{a.settlement_outcome && <div className="sub2">{t(`gas.outcome_${a.settlement_outcome}`)}</div>}</td>
          <td><StatusBadge tone={ADVANCE_TONE[a.status]}>{t(`gas.adv_${a.status}`)}</StatusBadge></td>
          <td style={{ display: 'flex', gap: 4 }}>{a.allowed_actions.filter((x) => x !== 'authorize-deduction').map((x) => (
            <button key={x} type="button" className="btn btn-tertiary" onClick={() => void act(a, x)}>{t(`gas.action_${x.replaceAll('-', '_')}`)}</button>
          ))}</td>
        </tr>
      ))}</tbody>
    </table>
  )
}

type Batch = { id: string; status: string; bank_code?: string; total?: { amount: string; currency: string }; items_count: number; payment_date?: string; allowed_actions: string[] }

function PaymentsTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [batches, setBatches] = useState<Batch[]>([])
  const company = useEntityChoice()
  const entity = company.value
  const [period, setPeriod] = useState(localToday().slice(0, 7))

  const load = useCallback(async () => {
    if (!can('expenses.reports.mark_paid')) return
    try { setBatches((await api.get<{ data: Batch[] }>('/expense-payment-batches')).data) } catch (e) { onError(e) }
  }, [can, onError])
  useEffect(() => { void load() }, [load])

  const create = async () => {
    try { await api.post('/expense-payment-batches', { legal_entity_id: entity, payment_date: localToday() }); onDone(t('gas.batch_created')); await load() } catch (e) { onError(e) }
  }
  const act = async (b: Batch, action: string) => {
    const body: Record<string, string> = {}
    if (action === 'confirm') {
      const ref = await askText(t('gas.prompt_reference'), { type: 'text' })
      if (!ref) return
      body.external_reference = ref
    }
    if (action === 'cancel') {
      const reason = await askText(t('gas.prompt_reason'))
      if (!reason) return
      body.reason = reason
    }
    try { await api.post(`/expense-payment-batches/${b.id}/${action}`, body); onDone(t('gas.done')); await load() } catch (e) { onError(e) }
  }
  const download = async (b: Batch) => {
    try {
      const { blob, filename } = await api.download(`/expense-payment-batches/${b.id}/file`)
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a'); a.href = url; a.download = filename; a.click(); URL.revokeObjectURL(url)
    } catch (e) { onError(e) }
  }
  const entry = async () => {
    try { await api.post('/expense-accounting-entries', { legal_entity_id: entity, period_code: period }); onDone(t('gas.entry_created')) } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <EntitySelect id="gas-entity" label={t('gas.legal_entity')} choice={company} />
        {can('expenses.reports.mark_paid') && <button type="button" className="btn btn-primary" disabled={!entity} onClick={() => void create()}>{t('gas.create_batch')}</button>}
        {can('expenses.reports.review') && (
          <>
            <div><label className="form-label" htmlFor="gas-period">{t('gas.period')}</label>
              <input id="gas-period" className="form-control" type="month" value={period} onChange={(e) => setPeriod(e.target.value)} /></div>
            <button type="button" className="btn btn-secondary" disabled={!entity} onClick={() => void entry()}>{t('gas.create_entry')}</button>
          </>
        )}
        <p className="sub2" style={{ width: '100%' }}>{t('gas.payments_note')}</p>
      </section>
      {batches.length === 0 ? <EmptyState title={t('gas.batches_empty_title')} text={t('gas.batches_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('gas.bank')}</th><th>{t('gas.items')}</th><th>{t('gas.total')}</th><th>{t('gas.payment_date')}</th><th>{t('gas.status')}</th><th /></tr></thead>
          <tbody>{batches.map((b) => (
            <tr key={b.id}>
              <td>{b.bank_code ?? '—'}</td><td className="num">{b.items_count}</td><td>{money(locale, b.total)}</td><td>{b.payment_date ? formatDate(locale, b.payment_date) : '—'}</td>
              <td>{t(`gas.batch_${b.status}`)}</td>
              <td style={{ display: 'flex', gap: 4 }}>
                {b.allowed_actions.map((x) => <button key={x} type="button" className="btn btn-tertiary" onClick={() => void act(b, x)}>{t(`gas.batch_action_${x}`)}</button>)}
                {b.status !== 'draft' && <button type="button" className="btn btn-tertiary" onClick={() => void download(b)}>{t('gas.download')}</button>}
              </td>
            </tr>
          ))}</tbody>
        </table>
      )}
    </div>
  )
}

function PoliciesTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [cats, setCats] = useState<ExpenseCategory[]>([])
  const [policies, setPolicies] = useState<ExpensePolicy[]>([])
  const [cat, setCat] = useState({ code: '', name: '', requires_receipt: true, is_per_diem: false })
  const currency = useCurrency()
  const [pol, setPol] = useState({ name: '', currency, valid_from: localToday(), excess_handling: 'justify', submission_deadline_days: '30' })
  const [limit, setLimit] = useState({ policy: '', expense_category_id: '', limit_period: 'per_item', amount: '' })

  const load = useCallback(async () => {
    try {
      setCats((await api.get<{ data: ExpenseCategory[] }>('/expense-categories?include_archived=1')).data)
      setPolicies((await api.get<{ data: ExpensePolicy[] }>('/expense-policies')).data)
    } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])

  const createCat = async () => {
    try { await api.post('/expense-categories', cat); setCat({ code: '', name: '', requires_receipt: true, is_per_diem: false }); onDone(t('gas.created')); await load() } catch (e) { onError(e) }
  }
  const toggleCat = async (c: ExpenseCategory) => {
    try { await api.post(`/expense-categories/${c.id}/${c.status === 'active' ? 'archive' : 'restore'}`); onDone(t('gas.done')); await load() } catch (e) { onError(e) }
  }
  const createPol = async () => {
    try {
      await api.post('/expense-policies', { ...pol, submission_deadline_days: pol.submission_deadline_days ? Number.parseInt(pol.submission_deadline_days, 10) : null })
      onDone(t('gas.created')); await load()
    } catch (e) { onError(e) }
  }
  const addLimit = async () => {
    const p = policies.find((x) => x.id === limit.policy)
    if (!p) return
    const limits = [...p.limits.map((l) => ({ expense_category_id: l.expense_category_id, limit_period: l.limit_period, limit_amount: l.limit_amount, destination_zone: l.destination_zone ?? null })),
      { expense_category_id: limit.expense_category_id, limit_period: limit.limit_period, limit_amount: { amount: limit.amount, currency: p.currency } }]
    try { await api.request(`/expense-policies/${p.id}`, 'PATCH', { limits }); onDone(t('gas.done')); await load() } catch (e) { onError(e) }
  }
  const archive = async (p: ExpensePolicy) => {
    const reason = await askText(t('gas.prompt_reason'))
    if (!reason) return
    try { await api.post(`/expense-policies/${p.id}/archive`, { reason }); onDone(t('gas.done')); await load() } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('expenses.policies.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('gas.new_category')}</h2>
          <div><label className="form-label" htmlFor="gas-ccode">{t('gas.code')}</label><input id="gas-ccode" className="form-control" value={cat.code} onChange={(e) => setCat({ ...cat, code: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="gas-cname">{t('gas.name')}</label><input id="gas-cname" className="form-control" value={cat.name} onChange={(e) => setCat({ ...cat, name: e.target.value })} /></div>
          <label><input type="checkbox" checked={cat.requires_receipt} onChange={(e) => setCat({ ...cat, requires_receipt: e.target.checked })} /> {t('gas.requires_receipt')}</label>
          <label><input type="checkbox" checked={cat.is_per_diem} onChange={(e) => setCat({ ...cat, is_per_diem: e.target.checked })} /> {t('gas.per_diem')}</label>
          <button type="button" className="btn btn-secondary" disabled={!cat.code || !cat.name} onClick={() => void createCat()}>{t('gas.create')}</button>
          <h2 style={{ width: '100%' }}>{t('gas.new_policy')}</h2>
          <div><label className="form-label" htmlFor="gas-pname">{t('gas.name')}</label><input id="gas-pname" className="form-control" value={pol.name} onChange={(e) => setPol({ ...pol, name: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="gas-pcur">{t('gas.currency')}</label><input id="gas-pcur" className="form-control" value={pol.currency} onChange={(e) => setPol({ ...pol, currency: e.target.value.toUpperCase() })} /></div>
          <div><label className="form-label" htmlFor="gas-pfrom">{t('gas.valid_from')}</label><input id="gas-pfrom" className="form-control" type="date" value={pol.valid_from} onChange={(e) => setPol({ ...pol, valid_from: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="gas-pexc">{t('gas.excess_handling')}</label>
            <select id="gas-pexc" className="form-control" value={pol.excess_handling} onChange={(e) => setPol({ ...pol, excess_handling: e.target.value })}>
              <option value="justify">{t('gas.excess_justify')}</option><option value="cap">{t('gas.excess_cap')}</option>
            </select></div>
          <div><label className="form-label" htmlFor="gas-pdays">{t('gas.deadline_days')}</label><input id="gas-pdays" className="form-control" type="number" value={pol.submission_deadline_days} onChange={(e) => setPol({ ...pol, submission_deadline_days: e.target.value })} /></div>
          <button type="button" className="btn btn-primary" disabled={!pol.name} onClick={() => void createPol()}>{t('gas.create')}</button>
        </section>
      )}
      <h2>{t('gas.categories')}</h2>
      <table className="table">
        <thead><tr><th>{t('gas.code')}</th><th>{t('gas.name')}</th><th>{t('gas.requires_receipt')}</th><th>{t('gas.per_diem')}</th><th>{t('gas.status')}</th><th /></tr></thead>
        <tbody>{cats.map((c) => (
          <tr key={c.id}><td>{c.code}</td><td>{c.name}</td><td>{c.requires_receipt ? t('gas.yes') : t('gas.no')}</td><td>{c.is_per_diem ? t('gas.yes') : t('gas.no')}</td>
            <td>{t(`gas.cat_${c.status}`)}</td>
            <td>{can('expenses.policies.archive') && <button type="button" className="btn btn-tertiary" onClick={() => void toggleCat(c)}>{t(c.status === 'active' ? 'gas.action_archive' : 'gas.action_restore')}</button>}</td></tr>
        ))}</tbody>
      </table>
      <h2>{t('gas.policies')}</h2>
      {policies.length === 0 ? <EmptyState title={t('gas.policies_empty_title')} text={t('gas.policies_empty_text')} /> : policies.map((p) => (
        <section key={p.id} className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h3>{p.name} · {p.currency} · {t('gas.since', { date: formatDate(locale, p.valid_from) })}</h3>
          <p className="sub2">{t(p.excess_handling === 'cap' ? 'gas.excess_cap' : 'gas.excess_justify')}</p>
          <ul>{p.limits.map((l, i) => <li key={l.id ?? i}>{l.category_name}: {money(locale, l.limit_amount)} {t(`gas.period_${l.limit_period}`)}{l.destination_zone && ` · ${l.destination_zone}`}</li>)}</ul>
          {can('expenses.policies.update') && p.status === 'active' && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
              <div><label className="form-label" htmlFor={`gas-lc-${p.id}`}>{t('gas.category')}</label>
                <select id={`gas-lc-${p.id}`} className="form-control" value={limit.policy === p.id ? limit.expense_category_id : ''} onChange={(e) => setLimit({ ...limit, policy: p.id, expense_category_id: e.target.value })}>
                  <option value="">{t('gas.choose')}</option>{cats.filter((c) => c.status === 'active').map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor={`gas-lp-${p.id}`}>{t('gas.limit_period')}</label>
                <select id={`gas-lp-${p.id}`} className="form-control" value={limit.limit_period} onChange={(e) => setLimit({ ...limit, policy: p.id, limit_period: e.target.value })}>
                  {['per_item', 'per_day', 'per_trip', 'per_month'].map((x) => <option key={x} value={x}>{t(`gas.period_${x}`)}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor={`gas-la-${p.id}`}>{t('gas.limit')}</label>
                <input id={`gas-la-${p.id}`} className="form-control" value={limit.policy === p.id ? limit.amount : ''} onChange={(e) => setLimit({ ...limit, policy: p.id, amount: e.target.value })} /></div>
              <button type="button" className="btn btn-secondary" disabled={limit.policy !== p.id || !limit.expense_category_id || !limit.amount} onClick={() => void addLimit()}>{t('gas.add_limit')}</button>
              {can('expenses.policies.archive') && <button type="button" className="btn btn-tertiary" onClick={() => void archive(p)}>{t('gas.action_archive')}</button>}
            </div>
          )}
        </section>
      ))}
    </div>
  )
}
