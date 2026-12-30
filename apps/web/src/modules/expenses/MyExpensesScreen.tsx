'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askConfirm, askText } from '@/ui/dialogs'
import { useCurrency } from '@/modules/session/useCurrency'
import { Card } from '@/ui/components/Card'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { ADVANCE_TONE, REPORT_TONE, money, type ExpenseCategory, type ExpenseReport, type Suggestion, type TravelAdvance } from './types'

const NEW_ITEM = { expense_category_id: '', expense_date: '', amount: '', currency: '', merchant: '', merchant_tax_id: '', receipt_series: '', receipt_number: '', justification: '', late_exception: '' }
const NEW_TRIP = { purpose: '', destination: '', destination_zone: '', starts_on: '', ends_on: '' }

/**
 * Portal → Mis gastos y viáticos (GAS-1, GAS-4, GAS-5): registro de gastos con la foto del comprobante, envío y estado de
 * cada informe; solicitud de viáticos con el monto sugerido por la política, rendición y autorización de descuento.
 */
export function MyExpensesScreen() {
  const { t, locale } = useT()
  const [reports, setReports] = useState<ExpenseReport[]>([])
  const [advances, setAdvances] = useState<TravelAdvance[]>([])
  const [cats, setCats] = useState<ExpenseCategory[]>([])
  const [open, setOpen] = useState<ExpenseReport | null>(null)
  const [title, setTitle] = useState('')
  const currency = useCurrency()
  const [item, setItem] = useState({ ...NEW_ITEM, currency, expense_date: localToday() })
  const [trip, setTrip] = useState(NEW_TRIP)
  const [sim, setSim] = useState<Suggestion | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)

  const fail = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('gas.error')), [t])
  const load = useCallback(async () => {
    try {
      setReports((await api.get<{ data: ExpenseReport[] }>('/expense-reports?queue=mine')).data)
      setAdvances((await api.get<{ data: TravelAdvance[] }>('/travel-advances?queue=mine')).data)
      setCats((await api.get<{ data: ExpenseCategory[] }>('/expense-categories')).data)
      setError(null)
    } catch (e) { fail(e) }
  }, [fail])
  useEffect(() => { void load() }, [load])

  const refresh = async (id: string) => { setOpen((await api.get<{ data: ExpenseReport }>(`/expense-reports/${id}`)).data); await load() }

  const create = async (advance?: TravelAdvance) => {
    try {
      const r = await api.post<{ data: ExpenseReport }>('/expense-reports', advance ? { title: t('gas.settlement_title', { destination: advance.destination }), travel_advance_id: advance.id } : { title })
      setTitle(''); setOpen(r.data); await load()
    } catch (e) { fail(e) }
  }
  const addItem = async () => {
    if (!open) return
    try {
      const body: Record<string, unknown> = { expense_category_id: item.expense_category_id, expense_date: item.expense_date, amount: { amount: item.amount, currency: item.currency } }
      for (const k of ['merchant', 'merchant_tax_id', 'receipt_series', 'receipt_number', 'justification', 'late_exception'] as const) if (item[k]) body[k] = item[k]
      const r = await api.post<{ data: ExpenseReport }>(`/expense-reports/${open.id}/items`, body)
      setOpen(r.data); setItem({ ...NEW_ITEM, currency, expense_date: localToday() })
    } catch (e) { fail(e) }
  }
  const upload = async (itemId: string, file: File | undefined) => {
    if (!open || !file) return
    try { setOpen((await api.upload<{ data: ExpenseReport }>(`/expense-reports/${open.id}/items/${itemId}/receipt`, file, file.name)).data) } catch (e) { fail(e) }
  }
  const justify = async (itemId: string, field: 'justification' | 'late_exception') => {
    if (!open) return
    const text = await askText(t(`gas.prompt_${field}`))
    if (!text) return
    try { setOpen((await api.request<{ data: ExpenseReport }>(`/expense-reports/${open.id}/items/${itemId}`, 'PATCH', { [field]: text })).data) } catch (e) { fail(e) }
  }
  const remove = async (itemId: string) => {
    if (!open) return
    try { setOpen((await api.request<{ data: ExpenseReport }>(`/expense-reports/${open.id}/items/${itemId}`, 'DELETE')).data) } catch (e) { fail(e) }
  }
  const act = async (r: ExpenseReport, action: 'submit' | 'cancel') => {
    if (action === 'cancel' && !(await askConfirm(t('gas.confirm_cancel')))) return
    try { await api.post(`/expense-reports/${r.id}/${action}`); setDone(t(action === 'submit' ? 'gas.submitted' : 'gas.done')); await refresh(r.id) } catch (e) { fail(e) }
  }

  const simulate = async () => {
    try { setSim((await api.post<{ data: Suggestion }>('/travel-advances/simulate', { ...trip, destination_zone: trip.destination_zone || null })).data) } catch (e) { fail(e) }
  }
  const request = async () => {
    try { await api.post('/travel-advances', { ...trip, destination_zone: trip.destination_zone || null }); setTrip(NEW_TRIP); setSim(null); setDone(t('gas.advance_requested')); await load() } catch (e) { fail(e) }
  }
  const authorize = async (a: TravelAdvance) => {
    if (!(await askConfirm(t('gas.confirm_deduction', { amount: money(locale, a.balance) })))) return
    try { await api.post(`/travel-advances/${a.id}/authorize-deduction`); setDone(t('gas.done')); await load() } catch (e) { fail(e) }
  }

  const input = (k: keyof typeof NEW_ITEM, label: string, type = 'text') => (
    <div><label className="form-label" htmlFor={`my-gas-${k}`}>{label}</label>
      <input id={`my-gas-${k}`} className="form-control" type={type} value={item[k]} onChange={(e) => setItem({ ...item, [k]: e.target.value })} /></div>
  )
  const tripInput = (k: keyof typeof NEW_TRIP, label: string, type = 'text') => (
    <div><label className="form-label" htmlFor={`my-trip-${k}`}>{label}</label>
      <input id={`my-trip-${k}`} className="form-control" type={type} value={trip[k]} onChange={(e) => { setTrip({ ...trip, [k]: e.target.value }); setSim(null) }} /></div>
  )

  return (
    <>
      <PageHeader title={t('gas.my_title')} sub={t('gas.my_sub')} />
      <main className="main portal-main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {done && <Notice tone="ok" onDismiss={() => setDone(null)}>{done}</Notice>}

        <h2>{t('gas.my_reports')}</h2>
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, alignItems: 'end' }}>
          <div><label className="form-label" htmlFor="my-gas-title">{t('gas.report_title')}</label>
            <input id="my-gas-title" className="form-control" value={title} onChange={(e) => setTitle(e.target.value)} /></div>
          <button type="button" className="btn btn-primary" disabled={!title.trim()} onClick={() => void create()}>{t('gas.new_report')}</button>
        </section>
        {reports.length === 0 ? <EmptyState title={t('gas.my_empty_title')} text={t('gas.my_empty_text')} /> : (
          <div className="portal-cards">
            {reports.map((r) => (
              <Card key={r.id} title={`${r.number} · ${r.title}`}>
                <p><StatusBadge tone={REPORT_TONE[r.status]}>{t(`gas.st_${r.status}`)}</StatusBadge> {money(locale, r.total)}</p>
                {r.observation && r.status === 'observed' && <p className="sub2">{r.observation}</p>}
                {r.decision_reason && <p className="sub2">{r.decision_reason}</p>}
                {r.paid_on && <p className="sub2">{t('gas.paid_on', { date: formatDate(locale, r.paid_on) })}</p>}
                <button type="button" className="btn btn-tertiary" onClick={() => void refresh(r.id)}>{t('gas.open')}</button>
              </Card>
            ))}
          </div>
        )}

        {open && (
          <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
            <h2>{open.number} · {open.title}</h2>
            <p>{t('gas.total')}: {money(locale, open.total)} · {t('gas.reimbursable')}: {money(locale, open.reimbursable)}{open.advance && ` · ${t('gas.advance_applied', { amount: money(locale, open.advance) })}`}</p>
            {(open.items ?? []).map((i) => (
              <div key={i.id} style={{ borderTop: '1px solid var(--line)', paddingTop: 8 }}>
                <b>{formatDate(locale, i.expense_date)} · {i.category_name}</b> {money(locale, i.amount)}
                {i.converted && i.converted.currency !== i.amount.currency && <span className="sub2"> ({money(locale, i.converted)})</span>}
                {i.excess && <p className="sub2">{t('gas.over_limit', { limit: money(locale, i.policy_limit), excess: money(locale, i.excess) })}</p>}
                {i.possible_duplicate && <StatusBadge tone="wa">{t('gas.duplicate')}</StatusBadge>}
                {open.allowed_actions.includes('submit') && (
                  <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                    {i.receipt_required && !i.has_receipt && <label className="btn btn-secondary">{t('gas.attach_receipt')}<input type="file" accept="image/*,application/pdf,.xml" hidden onChange={(e) => void upload(i.id, e.target.files?.[0])} /></label>}
                    {i.has_receipt && <StatusBadge tone="ok">{t('gas.receipt_ok')}</StatusBadge>}
                    {i.policy_violation === 'over_limit' && !i.justification && <button type="button" className="btn btn-tertiary" onClick={() => void justify(i.id, 'justification')}>{t('gas.justify')}</button>}
                    {i.late && !i.late_exception && <button type="button" className="btn btn-tertiary" onClick={() => void justify(i.id, 'late_exception')}>{t('gas.explain_late')}</button>}
                    <button type="button" className="btn btn-tertiary" onClick={() => void remove(i.id)}>{t('gas.remove')}</button>
                  </div>
                )}
              </div>
            ))}
            {open.allowed_actions.includes('submit') && (
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
                <div><label className="form-label" htmlFor="my-gas-cat">{t('gas.category')}</label>
                  <select id="my-gas-cat" className="form-control" value={item.expense_category_id} onChange={(e) => setItem({ ...item, expense_category_id: e.target.value })}>
                    <option value="">{t('gas.choose')}</option>{cats.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                  </select></div>
                {input('expense_date', t('gas.date'), 'date')}
                {input('amount', t('gas.amount'))}
                {input('currency', t('gas.currency'))}
                {input('merchant', t('gas.merchant'))}
                {input('merchant_tax_id', t('gas.merchant_tax_id'))}
                {input('receipt_series', t('gas.receipt_series'))}
                {input('receipt_number', t('gas.receipt_number'))}
                <button type="button" className="btn btn-secondary" disabled={!item.expense_category_id || !item.amount} onClick={() => void addItem()}>{t('gas.add_item')}</button>
              </div>
            )}
            <div style={{ display: 'flex', gap: 8 }}>
              <button type="button" className="btn btn-secondary" onClick={() => setOpen(null)}>{t('gas.close')}</button>
              {open.allowed_actions.includes('cancel') && <button type="button" className="btn btn-tertiary" onClick={() => void act(open, 'cancel')}>{t('gas.action_cancel')}</button>}
              {open.allowed_actions.includes('submit') && <button type="button" className="btn btn-primary" onClick={() => void act(open, 'submit')}>{t('gas.action_submit')}</button>}
            </div>
          </section>
        )}

        <h2>{t('gas.my_advances')}</h2>
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          {tripInput('purpose', t('gas.purpose'))}
          {tripInput('destination', t('gas.destination'))}
          {tripInput('destination_zone', t('gas.zone'))}
          {tripInput('starts_on', t('gas.starts_on'), 'date')}
          {tripInput('ends_on', t('gas.ends_on'), 'date')}
          <button type="button" className="btn btn-secondary" disabled={!trip.starts_on || !trip.ends_on} onClick={() => void simulate()}>{t('gas.simulate')}</button>
          {sim && (
            <div style={{ width: '100%' }}>
              <p>{t('gas.suggestion', { amount: money(locale, sim.suggested), days: sim.days })}</p>
              <ul>{sim.lines.map((l) => <li key={l.category_name}>{l.category_name}: {money(locale, l.amount)}</li>)}</ul>
              <button type="button" className="btn btn-primary" disabled={!trip.purpose || !trip.destination} onClick={() => void request()}>{t('gas.request_advance')}</button>
            </div>
          )}
        </section>
        {advances.length === 0 ? <p className="sub2">{t('gas.my_advances_empty')}</p> : (
          <div className="portal-cards">
            {advances.map((a) => (
              <Card key={a.id} title={`${a.destination} · ${formatDate(locale, a.starts_on)}`}>
                <p><StatusBadge tone={ADVANCE_TONE[a.status]}>{t(`gas.adv_${a.status}`)}</StatusBadge> {money(locale, a.amount)}</p>
                {a.due_on && <p className="sub2">{t('gas.settle_by', { date: formatDate(locale, a.due_on) })}</p>}
                {a.balance && <p>{t(`gas.outcome_${a.settlement_outcome ?? 'none'}`)}: {money(locale, a.balance)}</p>}
                {['paid', 'pending_settlement', 'overdue'].includes(a.status) && !a.expense_report_id && <button type="button" className="btn btn-primary" onClick={() => void create(a)}>{t('gas.settle')}</button>}
                {a.allowed_actions.includes('authorize-deduction') && <button type="button" className="btn btn-secondary" onClick={() => void authorize(a)}>{t('gas.action_authorize_deduction')}</button>}
              </Card>
            ))}
          </div>
        )}
      </main>
    </>
  )
}
