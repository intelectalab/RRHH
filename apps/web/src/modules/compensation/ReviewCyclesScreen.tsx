'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { notifyLoadError } from '@/lib/loadErrors'
import { formatDate, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { ask, askText } from '@/ui/dialogs'
import { EntitySelect, useEntityField } from '@/modules/session/EntitySelect'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { useToast } from '@/ui/components/Toast'
import { money } from './SalaryBandsScreen'
import { CYCLE_ACTIONS, CYCLE_TONE, PROPOSAL_TONE, type BudgetLine, type Proposal, type ReviewCycle } from './types'

type Option = { id: string; name: string }

const EMPTY = { name: '', fiscal_year: String(new Date().getFullYear()), legal_entity_id: '', effective_on: '', proposals_due_on: '' }

/**
 * Compensación → Revisión salarial (COM-4 a COM-6): campañas con presupuesto por unidad, propuestas del jefe con
 * justificación cuando exceden el presupuesto o la banda, etapas de aprobación y aplicación. La API calcula el
 * presupuesto disponible, las marcas de exceso y qué acciones proceden; la pantalla solo las muestra.
 */
export function ReviewCyclesScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const [cycles, setCycles] = useState<ReviewCycle[]>([])
  const [units, setUnits] = useState<Option[]>([])
  const [form, setForm] = useState(EMPTY)
  const company = useEntityField(form.legal_entity_id, (id) => setForm((f) => ({ ...f, legal_entity_id: id })))
  const [current, setCurrent] = useState<ReviewCycle | null>(null)
  const [proposals, setProposals] = useState<Proposal[]>([])
  const [budget, setBudget] = useState<BudgetLine[]>([])
  const [budgetDraft, setBudgetDraft] = useState({ org_unit_id: '', amount: '' })
  const hrView = can('compensation.cycles.view')

  const fail = (e: unknown) => setError(e instanceof Error ? e.message : t('com.error'))

  const load = useCallback(async () => {
    try {
      if (hrView) setCycles((await api.get<{ data: ReviewCycle[] }>('/compensation-cycles')).data)
      else {
        // El jefe llega por sus propuestas: arma la lista de campañas desde ellas.
        const ps = (await api.get<{ data: Proposal[] }>('/compensation-proposals?per_page=200')).data
        const ids = [...new Set(ps.map((p) => p.cycle_id))]
        setCycles(ids.map((id) => ({ id, name: t('com.cycle'), fiscal_year: 0, legal_entity_id: null, effective_on: '', proposals_due_on: null, status: 'open', allowed_actions: [], counts: {} })))
      }
      setError(null)
    } catch (e) { setError(e instanceof Error ? e.message : t('com.error')) }
  }, [hrView, t])

  useEffect(() => { void load() }, [load])
  useEffect(() => {
    if (!can('compensation.cycles.create') && !can('compensation.cycles.update')) return
    void (async () => {
      try {
        setUnits((await api.get<{ data: Option[] }>('/org-units?per_page=200')).data)
      } catch (e) { notifyLoadError(e) }
    })()
  }, [can])

  const open = async (id: string) => {
    try {
      const team = (await api.get<{ data: { cycle: ReviewCycle; proposals: Proposal[]; budget: BudgetLine[] } }>(`/compensation-cycles/${id}/team`)).data
      setCurrent(hrView ? (await api.get<{ data: ReviewCycle }>(`/compensation-cycles/${id}`)).data : team.cycle)
      setProposals(team.proposals)
      setBudget(team.budget)
    } catch (e) { fail(e) }
  }

  const create = async () => {
    try {
      const r = await api.post<{ data: ReviewCycle }>('/compensation-cycles', {
        name: form.name, fiscal_year: Number(form.fiscal_year), legal_entity_id: form.legal_entity_id, effective_on: form.effective_on, proposals_due_on: form.proposals_due_on || undefined,
      })
      setForm((f) => ({ ...EMPTY, legal_entity_id: f.legal_entity_id })); toast(t('com.cycle_created')); await load(); await open(r.data.id)
    } catch (e) { fail(e) }
  }

  const saveBudget = async () => {
    if (!current) return
    try {
      const lines = budget.filter((b) => b.budget && b.org_unit_id !== budgetDraft.org_unit_id).map((b) => ({ org_unit_id: b.org_unit_id, budget: { amount: b.budget?.amount ?? '0' } }))
      lines.push({ org_unit_id: budgetDraft.org_unit_id, budget: { amount: budgetDraft.amount } })
      await api.request(`/compensation-cycles/${current.id}/budgets`, 'PUT', { budgets: lines })
      setBudgetDraft({ org_unit_id: '', amount: '' }); toast(t('com.budget_saved')); await open(current.id)
    } catch (e) { fail(e) }
  }

  const act = async (path: string, action: string) => {
    if (!current) return
    const body: Record<string, unknown> = {}
    if (action === 'return' || action === 'cancel') {
      const reason = await askText(t('com.prompt_reason'))
      if (!reason) return
      body.reason = reason
    }
    if (action === 'approve') {
      const v = await ask({ title: t('com.confirm_out_of_band'), fields: [{ name: 'out', label: t('com.confirm_out_of_band'), type: 'select',
        options: [{ value: 'no', label: t('com.out_of_band_no') }, { value: 'yes', label: t('com.out_of_band_yes') }] }] })
      if (!v) return
      if (v.out === 'yes') body.confirm_out_of_band = true
    }
    try { await api.post(`/compensation-cycles/${current.id}/${path}`, body); toast(t('com.done')); await load(); await open(current.id) } catch (e) { fail(e) }
  }

  const editProposal = async (p: Proposal) => {
    const v = await ask({ title: t('com.edit'), fields: [
      { name: 'pct', label: t('com.prompt_increase_pct'), type: 'number', min: 0, value: p.increase_pct ?? '' },
      { name: 'justification', label: t('com.prompt_justification'), type: 'textarea', value: p.justification ?? '', optional: true },
    ] })
    if (!v) return
    try {
      await api.request(`/compensation-proposals/${p.id}`, 'PATCH', { increase_pct: v.pct, justification: v.justification || undefined })
      if (current) await open(current.id)
    } catch (e) { fail(e) }
  }

  const proposalAction = async (p: Proposal, action: 'submit' | 'approve' | 'reject') => {
    const body: Record<string, unknown> = {}
    if (action === 'reject') {
      const reason = await askText(t('com.prompt_reason'))
      if (!reason) return
      body.reason = reason
    }
    try { await api.post(`/compensation-proposals/${p.id}/${action}`, body); toast(t('com.done')); if (current) await open(current.id) } catch (e) { fail(e) }
  }

  return (
    <>
      <PageHeader title={t('com.review_title')} sub={t('com.review_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        {can('compensation.cycles.create') && (
          <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
            <h2>{t('com.new_cycle')}</h2>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <div><label className="form-label" htmlFor="rc-name">{t('com.f_name')}</label><input id="rc-name" className="form-control" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="rc-year">{t('com.fiscal_year')}</label><input id="rc-year" type="number" className="form-control" value={form.fiscal_year} onChange={(e) => setForm({ ...form, fiscal_year: e.target.value })} /></div>
              <EntitySelect id="rc-entity" label={t('com.legal_entity')} choice={company} placeholder={t('com.choose')} />
              <div><label className="form-label" htmlFor="rc-eff">{t('com.effective_on')}</label><input id="rc-eff" type="date" className="form-control" value={form.effective_on} onChange={(e) => setForm({ ...form, effective_on: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="rc-due">{t('com.proposals_due_on')}</label><input id="rc-due" type="date" className="form-control" value={form.proposals_due_on} onChange={(e) => setForm({ ...form, proposals_due_on: e.target.value })} /></div>
            </div>
            <div><button type="button" className="btn btn-primary" disabled={!form.name || !form.legal_entity_id || !form.effective_on} onClick={() => void create()}>{t('com.create')}</button></div>
          </section>
        )}
        <section className="card">
          {cycles.length === 0 ? <EmptyState title={t('com.cycles_empty_title')} text={t('com.cycles_empty_text')} /> : (
            <div className="tabla-wrap">
              <table className="table">
                <thead><tr><th>{t('com.cycle')}</th><th>{t('com.effective_on')}</th><th>{t('com.status')}</th><th /></tr></thead>
                <tbody>
                  {cycles.map((c) => (
                    <tr key={c.id}>
                      <td><b>{c.name}</b>{c.fiscal_year > 0 && <div className="sub2">{c.fiscal_year}</div>}</td>
                      <td>{c.effective_on ? formatDate(locale, c.effective_on) : '—'}</td>
                      <td>{hrView ? <StatusBadge tone={CYCLE_TONE[c.status] ?? 'gr'}>{t(`com.cycle_${c.status}`)}</StatusBadge> : '—'}</td>
                      <td><button type="button" className="btn btn-ter btn-sm" onClick={() => void open(c.id)}>{t('com.open')}</button></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
        {current && (
          <>
            <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
              <h2>{current.name} <StatusBadge tone={CYCLE_TONE[current.status] ?? 'gr'}>{t(`com.cycle_${current.status}`)}</StatusBadge></h2>
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                {CYCLE_ACTIONS.filter((a) => current.allowed_actions.includes(a.action) && can(a.permission)).map((a) => (
                  <button key={a.action} type="button" className={a.action === 'cancel' || a.action === 'return' ? 'btn btn-ter' : 'btn btn-primary'} onClick={() => void act(a.path, a.action)}>{t(`com.action_${a.action}`)}</button>
                ))}
              </div>
            </section>
            <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
              <h2>{t('com.budget')}</h2>
              {budget.length === 0 ? <p className="sub2">{t('com.budget_empty')}</p> : (
                <div className="tabla-wrap">
                  <table className="table">
                    <thead><tr><th>{t('com.unit')}</th><th>{t('com.assigned')}</th><th>{t('com.proposed')}</th><th>{t('com.available')}</th><th /></tr></thead>
                    <tbody>{budget.map((b) => (
                      <tr key={b.org_unit_id}>
                        <td>{b.org_unit_name ?? '—'}</td><td>{money(b.budget, locale)}</td><td>{money(b.proposed, locale)}</td><td>{money(b.available, locale)}</td>
                        <td>{b.exceeded && <StatusBadge tone="er">{t('com.over_budget', { n: b.proposals_over_budget })}</StatusBadge>}</td>
                      </tr>
                    ))}</tbody>
                  </table>
                </div>
              )}
              {can('compensation.cycles.update') && ['draft', 'open'].includes(current.status) && (
                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
                  <div><label className="form-label" htmlFor="rc-unit">{t('com.unit')}</label>
                    <select id="rc-unit" className="form-control" value={budgetDraft.org_unit_id} onChange={(e) => setBudgetDraft({ ...budgetDraft, org_unit_id: e.target.value })}>
                      <option value="">{t('com.choose')}</option>
                      {units.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
                    </select></div>
                  <div><label className="form-label" htmlFor="rc-amount">{t('com.assigned')}</label><input id="rc-amount" type="number" className="form-control" value={budgetDraft.amount} onChange={(e) => setBudgetDraft({ ...budgetDraft, amount: e.target.value })} /></div>
                  <button type="button" className="btn btn-sec" disabled={!budgetDraft.org_unit_id || !budgetDraft.amount} onClick={() => void saveBudget()}>{t('com.save_budget')}</button>
                </div>
              )}
            </section>
            <section className="card">
              {proposals.length === 0 ? <EmptyState title={t('com.proposals_empty_title')} text={t('com.proposals_empty_text')} /> : (
                <div className="tabla-wrap">
                  <table className="table">
                    <thead><tr><th>{t('com.person')}</th><th>{t('com.current')}</th><th>{t('com.proposed')}</th><th>{t('com.increase')}</th><th>{t('com.compa_ratio')}</th><th>{t('com.status')}</th><th /></tr></thead>
                    <tbody>
                      {proposals.map((p) => (
                        <tr key={p.id}>
                          <td>{p.full_name ?? '—'}<div className="sub2">{p.employee_code ?? ''}{p.guideline_pct ? ` · ${t('com.guideline', { pct: formatNumber(locale, p.guideline_pct) })}` : ''}</div></td>
                          <td>{money(p.current, locale)}</td>
                          <td>{money(p.proposed, locale)}{p.justification && <div className="sub2">{p.justification}</div>}</td>
                          <td>{p.increase_pct !== null ? `${formatNumber(locale, p.increase_pct)} %` : '—'}</td>
                          <td>{p.compa_ratio ? formatNumber(locale, p.compa_ratio) : '—'}</td>
                          <td>
                            <StatusBadge tone={PROPOSAL_TONE[p.status] ?? 'gr'}>{t(`com.proposal_${p.status}`)}</StatusBadge>
                            {p.exceeds_budget && <div><StatusBadge tone="wa">{t('com.flag_budget')}</StatusBadge></div>}
                            {p.out_of_band && <div><StatusBadge tone="wa">{t('com.flag_band')}</StatusBadge></div>}
                          </td>
                          <td style={{ whiteSpace: 'nowrap' }}>
                            {p.status === 'draft' && current.status === 'open' && can('compensation.proposals.update') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void editProposal(p)}>{t('com.edit')}</button>}
                            {p.allowed_actions.includes('submit') && current.status === 'open' && can('compensation.proposals.submit') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void proposalAction(p, 'submit')}>{t('com.submit')}</button>}
                            {p.allowed_actions.includes('approve') && current.status === 'hr_review' && can('compensation.proposals.approve') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void proposalAction(p, 'approve')}>{t('com.approve')}</button>}
                            {p.allowed_actions.includes('reject') && current.status === 'hr_review' && can('compensation.proposals.reject') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void proposalAction(p, 'reject')}>{t('com.reject')}</button>}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </section>
          </>
        )}
        {toastNode}
      </main>
    </>
  )
}
