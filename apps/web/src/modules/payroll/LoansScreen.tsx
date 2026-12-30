'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatMoney } from '@/lib/format'
import { useT } from '@/lib/useT'
import { EmploymentPicker } from '@/modules/people/EmploymentPicker'
import { ask, askText } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'

type Money = { amount: string; currency: string }
type Installment = { id: string; installment_number: number; due_on: string; period: string | null; amount: Money; deducted_amount: Money | null; status: string; notes: string | null; balance_after: Money }
type Loan = { id: string; number: string; employment_id: string; employee_name?: string; principal?: Money; balance?: Money; installments: number; status: string; schedule?: Installment[]; allowed_actions: string[] }
type Payout = { status: 'pending' | 'confirmed' | 'rejected'; provider: string | null; account: string | null; failure_reason: string | null }
type Advance = { id: string; employment_id: string; amount?: Money; period_code: string; status: string; channel: 'bank' | 'wallet'; approved_by_policy?: boolean; payout?: Payout | null; allowed_actions: string[] }
type Balance = { loans_balance: Money; advances_pending: Money; total: Money }

/**
 * Nómina → Préstamos y adelantos (PRE-1 a PRE-3). Préstamos con su cronograma (cuotas, periodo de descuento y
 * saldo), refinanciación y pago anticipado; adelantos con el periodo en que se descuentan y el saldo pendiente del
 * trabajador. El cronograma, los topes y los saldos los calcula la API.
 */
export function LoansScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState<'loans' | 'advances'>('loans')
  const [loans, setLoans] = useState<Loan[]>([])
  const [advances, setAdvances] = useState<Advance[]>([])
  const [loan, setLoan] = useState<Loan | null>(null)
  const [balance, setBalance] = useState<Balance | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [form, setForm] = useState({ employment_id: '', amount: '', installments: '6', period_code: new Date().toISOString().slice(0, 7) })
  const money = (m?: Money | null) => (m ? formatMoney(locale, m) : '—')
  const fail = (e: unknown) => toast(e instanceof Error ? e.message : t('loan.error'), 'error')

  const load = useCallback(async () => {
    try {
      setError(null)
      if (tab === 'loans') setLoans((await api.get<{ data: Loan[] }>('/loans')).data)
      else setAdvances((await api.get<{ data: Advance[] }>('/salary-advances')).data)
    } catch (e) { setError(e instanceof Error ? e.message : t('loan.error')) }
  }, [tab, t])

  useEffect(() => { void load() }, [load])

  const open = async (id: string) => {
    try {
      const l = (await api.get<{ data: Loan }>(`/loans/${id}`)).data
      setLoan(l)
      setBalance((await api.get<{ data: Balance }>(`/employments/${l.employment_id}/advance-balance`)).data)
    } catch (e) { fail(e) }
  }

  const create = async () => {
    try {
      if (tab === 'loans') await api.post('/loans', { employment_id: form.employment_id, principal: form.amount, installments: Number(form.installments) })
      else await api.post('/salary-advances', { employment_id: form.employment_id, amount: form.amount, period_code: form.period_code, kind: 'scheduled_advance' })
      toast(t('loan.created'))
      await load()
    } catch (e) { fail(e) }
  }

  const loanAction = async (action: string) => {
    if (!loan) return
    try {
      const body: Record<string, unknown> = {}
      if (action === 'reject' || action === 'cancel') {
        const reason = await askText(t('loan.reason_prompt'))
        if (!reason) return
        body.reason = reason
      }
      if (action === 'refinance') {
        const v = await ask({ title: t('loan.action_refinance'), fields: [
          { name: 'installments', label: t('loan.installments_prompt'), type: 'number', integer: true, min: 1 }, { name: 'reason', label: t('loan.reason_prompt'), type: 'textarea' },
        ] })
        if (!v) return
        body.installments = Number(v.installments)
        body.reason = v.reason
      }
      if (action === 'prepay') {
        const reference = await askText(t('loan.reference_prompt'), { type: 'text' })
        if (!reference) return
        body.payment_reference = reference
      }
      const r = await api.post<{ data: Loan }>(`/loans/${loan.id}/${action}`, body)
      toast(t('loan.done'))
      await open(r.data.id)
      await load()
    } catch (e) { fail(e) }
  }

  const advanceAction = async (a: Advance, action: string) => {
    try {
      const body: Record<string, unknown> = {}
      if (action === 'reject' || action === 'cancel') {
        const reason = await askText(t('loan.reason_prompt'))
        if (!reason) return
        body.reason = reason
      }
      // PRE-5 · Por billetera, el pago lo ordena la API y lo confirma el proveedor: no se pide referencia.
      if (action === 'pay' && a.channel !== 'wallet') {
        const reference = await askText(t('loan.reference_prompt'), { type: 'text' })
        if (!reference) return
        body.payment_reference = reference
      }
      await api.post(`/salary-advances/${a.id}/${action}`, body)
      toast(t('loan.done'))
      await load()
    } catch (e) { fail(e) }
  }

  const canCreate = tab === 'loans' ? can('payroll.loans.create') : can('payroll.salary_advances.create')

  return (
    <>
      <PageHeader title={t('loan.title')} sub={t('loan.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <div className="tabs" role="tablist">
          {(['loans', 'advances'] as const).map((k) => <button key={k} type="button" role="tab" aria-selected={tab === k} className={`tab${tab === k ? ' on' : ''}`} onClick={() => { setTab(k); setLoan(null) }}>{t(`loan.tab_${k}`)}</button>)}
        </div>
        {error && <Notice tone="error">{error}</Notice>}
        {canCreate && (
          <div className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
            <EmploymentPicker label={t('loan.employment_id')} value={form.employment_id} onChange={(id) => setForm((f) => ({ ...f, employment_id: id }))} required />
            <div><label className="form-label" htmlFor="loan-amount">{t('loan.amount')}</label><input id="loan-amount" inputMode="decimal" className="form-control" value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} /></div>
            {tab === 'loans'
              ? <div><label className="form-label" htmlFor="loan-inst">{t('loan.installments')}</label><input id="loan-inst" type="number" min={1} max={120} className="form-control" value={form.installments} onChange={(e) => setForm({ ...form, installments: e.target.value })} /></div>
              : <div><label className="form-label" htmlFor="loan-period">{t('loan.period')}</label><input id="loan-period" type="month" className="form-control" value={form.period_code} onChange={(e) => setForm({ ...form, period_code: e.target.value })} /></div>}
            <button type="button" className="btn btn-pri" disabled={!form.employment_id || !form.amount} onClick={() => void create()}>{t(tab === 'loans' ? 'loan.new_loan' : 'loan.new_advance')}</button>
          </div>
        )}

        {tab === 'loans' && !loan && (
          <section className="card">
            {loans.length === 0 ? <EmptyState title={t('loan.no_loans_title')} text={t('loan.no_loans_text')} /> : (
              <table className="table">
                <thead><tr><th>{t('loan.col_number')}</th><th>{t('loan.col_person')}</th><th>{t('loan.amount')}</th><th>{t('loan.installments')}</th><th>{t('loan.col_balance')}</th><th>{t('loan.col_status')}</th><th /></tr></thead>
                <tbody>
                  {loans.map((l) => (
                    <tr key={l.id}><td>{l.number}</td><td>{l.employee_name}</td><td>{money(l.principal)}</td><td>{l.installments}</td><td>{money(l.balance)}</td><td>{t(`loan.status_${l.status}`)}</td>
                      <td><button type="button" className="btn btn-ter" onClick={() => void open(l.id)}>{t('loan.schedule')}</button></td></tr>
                  ))}
                </tbody>
              </table>
            )}
          </section>
        )}

        {tab === 'loans' && loan && (
          <section className="card" style={{ padding: 16 }}>
            <button type="button" className="btn btn-ter" onClick={() => setLoan(null)}>{t('loan.back')}</button>
            <h2>{loan.number} · {loan.employee_name} · {t(`loan.status_${loan.status}`)}</h2>
            {balance && <p className="sub2">{t('loan.pending_balance', { loans: money(balance.loans_balance), advances: money(balance.advances_pending) })}</p>}
            <table className="table">
              <thead><tr><th>#</th><th>{t('loan.col_due')}</th><th>{t('loan.period')}</th><th>{t('loan.amount')}</th><th>{t('loan.col_deducted')}</th><th>{t('loan.col_balance')}</th><th>{t('loan.col_status')}</th></tr></thead>
              <tbody>
                {(loan.schedule ?? []).map((i) => (
                  <tr key={i.id}><td>{i.installment_number}</td><td>{formatDate(locale, i.due_on)}</td><td>{i.period ?? '—'}</td><td>{money(i.amount)}</td><td>{money(i.deducted_amount)}</td><td>{money(i.balance_after)}</td>
                    <td>{t(`loan.inst_${i.status}`)}{i.notes && <div className="sub2">{i.notes}</div>}</td></tr>
                ))}
              </tbody>
            </table>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              {loan.allowed_actions.filter((a) => ['approve', 'reject', 'disburse', 'cancel', 'refinance', 'prepay'].includes(a)).map((a) => (
                <button key={a} type="button" className="btn btn-sec" onClick={() => void loanAction(a)}>{t(`loan.action_${a}`)}</button>
              ))}
            </div>
          </section>
        )}

        {tab === 'advances' && (
          <section className="card">
            {advances.length === 0 ? <EmptyState title={t('loan.no_advances_title')} text={t('loan.no_advances_text')} /> : (
              <table className="table">
                <thead><tr><th>{t('loan.employment_id')}</th><th>{t('loan.amount')}</th><th>{t('loan.period')}</th><th>{t('loan.col_channel')}</th><th>{t('loan.col_status')}</th><th /></tr></thead>
                <tbody>
                  {advances.map((a) => (
                    <tr key={a.id}><td>{a.employment_id.slice(0, 8)}</td><td>{money(a.amount)}</td><td>{a.period_code}</td>
                      <td>{t(`loan.channel_${a.channel}`)}{a.payout?.account && <div className="sub2">{a.payout.account}</div>}</td>
                      <td>{t(`loan.adv_${a.status}`)}
                        {a.approved_by_policy && <div className="sub2">{t('loan.by_policy')}</div>}
                        {a.payout && <div className="sub2">{t(`loan.payout_${a.payout.status}`)}</div>}
                      </td>
                      <td>{a.allowed_actions.map((x) => <button key={x} type="button" className="btn btn-ter" onClick={() => void advanceAction(a, x)}>{t(`loan.action_${x}`)}</button>)}</td></tr>
                  ))}
                </tbody>
              </table>
            )}
          </section>
        )}
        {toastNode}
      </main>
    </>
  )
}
