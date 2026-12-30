'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate, formatDateTime, formatMoney, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { useCurrency } from '@/modules/session/useCurrency'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { money, numOrNull, searchEmployments, useOrgOptions } from './learning'
import { PLAN_TONE, type Comparison, type ComparisonRow, type Course, type Money, type Session, type Suggestions, type TrainingPlan } from './types'

const MONTHS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]

/**
 * Aprendizaje → Plan anual (LMS-7 · LMS-8): plan por año con presupuesto, partidas por curso y unidad, sugerencias
 * (obligatorios pendientes y brechas de competencias), aprobación, sesiones con asistencia y sustento, y el
 * comparativo planificado vs ejecutado. Totales, saldo y desvíos los calcula la API.
 */
export function TrainingPlanScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const opts = useOrgOptions()
  const [tab, setTab] = useState('plan')
  const [error, setError] = useState<string | null>(null)
  const [plans, setPlans] = useState<TrainingPlan[]>([])
  const [plan, setPlan] = useState<TrainingPlan | null>(null)
  const [courses, setCourses] = useState<Course[]>([])
  const ownCurrency = useCurrency()
  const [newPlan, setNewPlan] = useState({ name: '', fiscal_year: String(new Date().getFullYear() + 1), legal_entity_id: '', budget: '', currency: ownCurrency })
  const [item, setItem] = useState({ title: '', course_id: '', org_unit_id: '', planned_participants: '', planned_hours: '', planned_cost: '', planned_month: '' })
  const [suggest, setSuggest] = useState<Suggestions | null>(null)
  const [cmp, setCmp] = useState<Comparison | null>(null)
  const [sessions, setSessions] = useState<Session[]>([])
  const [session, setSession] = useState<Session | null>(null)
  const [newSession, setNewSession] = useState({ course_id: '', training_plan_item_id: '', title: '', starts_at: '', ends_at: '', location_text: '', instructor_name: '', capacity: '', cost: '' })
  const [roster, setRoster] = useState<Array<{ employment_id: string; name: string; attended: boolean; hours: string }>>([])
  const [person, setPerson] = useState<Person | null>(null)

  const fail = useCallback((e: unknown) => {
    const f = formErrors(e, t)
    setError(f.general ?? Object.values(f.fields)[0] ?? t('lms.error'))
  }, [t])

  const loadPlans = useCallback(async () => {
    try {
      setPlans((await api.get<{ data: TrainingPlan[] }>('/training-plans')).data)
      setCourses((await api.get<{ data: Course[] }>('/courses?filter[status]=published&per_page=200')).data)
      setError(null)
    } catch (e) { fail(e) }
  }, [fail])

  const openPlan = useCallback(async (id: string) => {
    try {
      setPlan((await api.get<{ data: TrainingPlan }>(`/training-plans/${id}`)).data)
      setSuggest(null)
      setCmp(null)
    } catch (e) { fail(e) }
  }, [fail])

  const loadSessions = useCallback(async () => {
    try { setSessions((await api.get<{ data: Session[] }>('/training-sessions')).data) } catch (e) { fail(e) }
  }, [fail])

  useEffect(() => { void loadPlans() }, [loadPlans])
  useEffect(() => { if (tab === 'sessions') void loadSessions() }, [tab, loadSessions])
  useEffect(() => {
    if (tab === 'comparison' && plan) void api.get<{ data: Comparison }>(`/training-plans/${plan.id}/comparison`).then((r) => setCmp(r.data)).catch(fail)
  }, [tab, plan, fail])

  const act = async (fn: () => Promise<unknown>, ok: string, after?: () => Promise<void>) => {
    try {
      await fn()
      toast(t(ok))
      if (after) await after()
    } catch (e) { fail(e) }
  }

  const refreshPlan = async () => { if (plan) await openPlan(plan.id); await loadPlans() }
  const fmtMoney = (m: Money | null | undefined) => (m ? formatMoney(locale, m) : '—')
  const currency = plan?.budget_amount?.currency ?? plan?.totals.planned_cost.currency ?? ownCurrency
  const draft = plan?.status === 'draft' && can('learning.training_plans.update')

  const planTab = (
    <>
      {can('learning.training_plans.create') && (
        <details className="card" style={{ padding: 16 }}>
          <summary><b>{t('lms.new_plan')}</b></summary>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end', marginTop: 8 }}>
            <div style={{ flex: 1, minWidth: 220 }}><label className="form-label" htmlFor="p-name">{t('lms.plan_name')}</label><input id="p-name" className="form-control" value={newPlan.name} onChange={(e) => setNewPlan({ ...newPlan, name: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="p-year">{t('lms.fiscal_year')}</label><input id="p-year" inputMode="numeric" className="form-control" style={{ maxWidth: 100 }} value={newPlan.fiscal_year} onChange={(e) => setNewPlan({ ...newPlan, fiscal_year: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="p-le">{t('lms.target_legal_entity')}</label>
              <select id="p-le" className="form-control" value={newPlan.legal_entity_id} onChange={(e) => setNewPlan({ ...newPlan, legal_entity_id: e.target.value })}>
                <option value="">{t('lms.all')}</option>{opts.legal_entity.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="p-budget">{t('lms.budget')}</label><input id="p-budget" inputMode="decimal" className="form-control" style={{ maxWidth: 140 }} value={newPlan.budget} onChange={(e) => setNewPlan({ ...newPlan, budget: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="p-cur">{t('lms.currency')}</label><input id="p-cur" className="form-control" style={{ maxWidth: 80 }} maxLength={3} value={newPlan.currency} onChange={(e) => setNewPlan({ ...newPlan, currency: e.target.value.toUpperCase() })} /></div>
            <button type="button" className="btn btn-primary" disabled={!newPlan.name || !newPlan.fiscal_year} onClick={() => void act(async () => {
              const r = await api.post<{ data: TrainingPlan }>('/training-plans', { name: newPlan.name, fiscal_year: Number(newPlan.fiscal_year), legal_entity_id: newPlan.legal_entity_id || undefined, budget_amount: money(newPlan.budget, newPlan.currency) })
              setNewPlan({ ...newPlan, name: '', budget: '' })
              await openPlan(r.data.id)
            }, 'lms.plan_created', loadPlans)}>{t('lms.create_plan')}</button>
          </div>
        </details>
      )}
      <section className="card">
        {plans.length === 0 ? <EmptyState title={t('lms.no_plans_title')} text={t('lms.no_plans_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('lms.plan_name')}</th><th>{t('lms.fiscal_year')}</th><th>{t('lms.budget')}</th><th>{t('lms.planned_cost')}</th><th>{t('lms.status')}</th><th /></tr></thead>
              <tbody>
                {plans.map((p) => (
                  <tr key={p.id} aria-selected={plan?.id === p.id}>
                    <td><b>{p.name}</b><div className="sub2">{p.legal_entity_name ?? ''}</div></td>
                    <td>{p.fiscal_year}</td>
                    <td>{fmtMoney(p.budget_amount)}</td>
                    <td>{fmtMoney(p.totals.planned_cost)}</td>
                    <td><StatusBadge tone={PLAN_TONE[p.status]}>{t(`lms.plan_status_${p.status}`)}</StatusBadge></td>
                    <td><button type="button" className="btn btn-ter btn-sm" onClick={() => void openPlan(p.id)}>{t('lms.open')}</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
      {plan && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }}>
          <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
            <h2 style={{ margin: 0 }}>{plan.name} · {plan.fiscal_year}</h2>
            <StatusBadge tone={PLAN_TONE[plan.status]}>{t(`lms.plan_status_${plan.status}`)}</StatusBadge>
            <span style={{ flex: 1 }} />
            {plan.allowed_actions.includes('approve') && can('learning.training_plans.approve') && (
              <button type="button" className="btn btn-primary btn-sm" onClick={() => void act(() => api.post(`/training-plans/${plan.id}/approve`), 'lms.plan_approved', refreshPlan)}>{t('lms.approve')}</button>
            )}
            {plan.allowed_actions.includes('close') && can('learning.training_plans.close') && (
              <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(() => api.post(`/training-plans/${plan.id}/close`), 'lms.plan_closed', refreshPlan)}>{t('lms.close_plan')}</button>
            )}
          </div>
          <div className="portal-cards">
            <section className="card" style={{ padding: 12 }}><div className="sub2">{t('lms.budget')}</div><b>{fmtMoney(plan.budget_amount)}</b></section>
            <section className="card" style={{ padding: 12 }}><div className="sub2">{t('lms.planned_cost')}</div><b>{fmtMoney(plan.totals.planned_cost)}</b></section>
            <section className="card" style={{ padding: 12 }}><div className="sub2">{t('lms.available_budget')}</div><b>{fmtMoney(plan.totals.available_budget)}</b></section>
            <section className="card" style={{ padding: 12 }}><div className="sub2">{t('lms.planned_participants')}</div><b>{plan.totals.planned_participants}</b></section>
            <section className="card" style={{ padding: 12 }}><div className="sub2">{t('lms.planned_hours')}</div><b>{formatNumber(locale, plan.totals.planned_hours)}</b></section>
          </div>
          {plan.totals.available_budget && plan.totals.available_budget.amount.startsWith('-') && <Notice tone="warn">{t('lms.over_budget')}</Notice>}

          <h3>{t('lms.items')}</h3>
          {(plan.items ?? []).length === 0 ? <p className="sub2">{t('lms.no_items')}</p> : (
            <div className="tabla-wrap">
              <table className="table">
                <thead><tr><th>{t('lms.item')}</th><th>{t('lms.group_org_unit')}</th><th>{t('lms.month')}</th><th>{t('lms.planned_participants')}</th><th>{t('lms.planned_hours')}</th><th>{t('lms.planned_cost')}</th><th>{t('lms.status')}</th><th /></tr></thead>
                <tbody>
                  {(plan.items ?? []).map((i) => (
                    <tr key={i.id}>
                      <td>{i.course_title ?? i.title}{i.course_title && i.title && i.title !== i.course_title ? <div className="sub2">{i.title}</div> : null}</td>
                      <td>{i.org_unit_name ?? '—'}</td>
                      <td>{i.planned_month ? t(`lms.month_${i.planned_month}`) : '—'}</td>
                      <td>{i.planned_participants ?? '—'}</td>
                      <td>{i.planned_hours ? formatNumber(locale, i.planned_hours) : '—'}</td>
                      <td>{fmtMoney(i.planned_cost)}</td>
                      <td>{t(`lms.item_status_${i.status}`)}</td>
                      <td>{i.status !== 'cancelled' && i.status !== 'executed' && can('learning.training_plans.update') && plan.status !== 'closed' && (
                        <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(() => api.post(`/training-plans/${plan.id}/items/${i.id}/cancel`, {}), 'lms.item_cancelled', refreshPlan)}>{t('lms.cancel')}</button>
                      )}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          {draft && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
              <div><label className="form-label" htmlFor="i-course">{t('lms.course')}</label>
                <select id="i-course" className="form-control" value={item.course_id} onChange={(e) => setItem({ ...item, course_id: e.target.value })}>
                  <option value="">{t('lms.none')}</option>{courses.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor="i-title">{t('lms.item_title')}</label><input id="i-title" className="form-control" value={item.title} onChange={(e) => setItem({ ...item, title: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="i-unit">{t('lms.group_org_unit')}</label>
                <select id="i-unit" className="form-control" value={item.org_unit_id} onChange={(e) => setItem({ ...item, org_unit_id: e.target.value })}>
                  <option value="">{t('lms.all')}</option>{opts.org_unit.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor="i-month">{t('lms.month')}</label>
                <select id="i-month" className="form-control" value={item.planned_month} onChange={(e) => setItem({ ...item, planned_month: e.target.value })}>
                  <option value="">—</option>{MONTHS.map((m) => <option key={m} value={m}>{t(`lms.month_${m}`)}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor="i-part">{t('lms.planned_participants')}</label><input id="i-part" inputMode="numeric" className="form-control" style={{ maxWidth: 100 }} value={item.planned_participants} onChange={(e) => setItem({ ...item, planned_participants: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="i-hours">{t('lms.planned_hours')}</label><input id="i-hours" inputMode="decimal" className="form-control" style={{ maxWidth: 100 }} value={item.planned_hours} onChange={(e) => setItem({ ...item, planned_hours: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="i-cost">{t('lms.planned_cost_in', { currency })}</label><input id="i-cost" inputMode="decimal" className="form-control" style={{ maxWidth: 130 }} value={item.planned_cost} onChange={(e) => setItem({ ...item, planned_cost: e.target.value })} /></div>
              <button type="button" className="btn btn-sec" disabled={!item.course_id && !item.title} onClick={() => void act(async () => {
                await api.post(`/training-plans/${plan.id}/items`, {
                  title: item.title || undefined, course_id: item.course_id || undefined, org_unit_id: item.org_unit_id || undefined,
                  planned_participants: numOrNull(item.planned_participants), planned_hours: item.planned_hours || null, planned_cost: money(item.planned_cost, currency) ?? null,
                  planned_month: numOrNull(item.planned_month),
                })
                setItem({ title: '', course_id: '', org_unit_id: '', planned_participants: '', planned_hours: '', planned_cost: '', planned_month: '' })
              }, 'lms.item_added', refreshPlan)}>{t('lms.add_item')}</button>
              <button type="button" className="btn btn-ter" onClick={() => void api.get<{ data: Suggestions }>(`/training-plans/${plan.id}/suggestions`).then((r) => setSuggest(r.data)).catch(fail)}>{t('lms.suggestions')}</button>
            </div>
          )}
          {suggest && (
            <div style={{ display: 'grid', gap: 8 }}>
              <h3>{t('lms.suggestions_title', { n: suggest.population })}</h3>
              {suggest.mandatory.length === 0 && suggest.competency_gaps.length === 0 && <p className="sub2">{t('lms.no_suggestions')}</p>}
              <ul>
                {suggest.mandatory.map((m) => (
                  <li key={`m-${m.course_id}`}>{t('lms.suggest_mandatory', { course: m.course_title, n: m.pending_people })}{' '}
                    <button type="button" className="btn btn-ter btn-sm" onClick={() => setItem({ ...item, course_id: m.course_id, planned_participants: String(m.pending_people), planned_hours: m.suggested_hours ?? '' })}>{t('lms.use_suggestion')}</button></li>
                ))}
                {suggest.competency_gaps.map((g) => (
                  <li key={`g-${g.course_id}`}>{t('lms.suggest_gap', { course: g.course_title, competency: g.competency_name ?? '—', level: g.target_level, n: g.people_below })}{' '}
                    <button type="button" className="btn btn-ter btn-sm" onClick={() => setItem({ ...item, course_id: g.course_id, planned_participants: String(g.people_below) })}>{t('lms.use_suggestion')}</button></li>
                ))}
              </ul>
            </div>
          )}
          {plan.totals.by_org_unit.length > 0 && (
            <>
              <h3>{t('lms.budget_by_unit')}</h3>
              <ul>{plan.totals.by_org_unit.map((b) => <li key={b.key ?? 'none'}>{b.name ?? t('lms.unassigned')}: {formatMoney(locale, { amount: b.planned_cost, currency })} ({t('lms.n_items', { n: b.items })})</li>)}</ul>
            </>
          )}
        </section>
      )}
    </>
  )

  const row = (r: ComparisonRow, label: string, key: string) => (
    <tr key={key}>
      <td>{label}</td>
      <td>{r.planned.participants} / {r.executed.participants}</td>
      <td>{formatNumber(locale, r.planned.hours)} / {formatNumber(locale, r.executed.hours)}</td>
      <td>{formatNumber(locale, r.planned.cost)} / {formatNumber(locale, r.executed.cost)}</td>
      <td>{r.deviation.cost_pct === null ? '—' : <StatusBadge tone={r.deviation.cost.startsWith('-') ? 'ok' : r.deviation.cost === '0.00' ? 'gr' : 'wa'}>{formatNumber(locale, r.deviation.cost_pct)}%</StatusBadge>}</td>
    </tr>
  )
  const comparisonTab = !plan ? <EmptyState title={t('lms.choose_plan_title')} text={t('lms.choose_plan_text')} /> : !cmp ? <p className="sub2">{t('common.loading')}</p> : (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
      <h2>{t('lms.comparison_of', { name: plan.name })}</h2>
      <p className="sub2">{t('lms.comparison_help', { currency: cmp.currency })}</p>
      <div className="tabla-wrap">
        <table className="table">
          <thead><tr><th /><th>{t('lms.participants_pe')}</th><th>{t('lms.hours_pe')}</th><th>{t('lms.cost_pe')}</th><th>{t('lms.deviation')}</th></tr></thead>
          <tbody>
            {row({ planned: cmp.totals.planned, executed: cmp.totals.executed, deviation: cmp.totals.deviation }, t('lms.total'), 'total')}
            {cmp.items.map((r) => row(r, r.course_title ?? r.title ?? '—', r.item_id ?? ''))}
          </tbody>
        </table>
      </div>
      <h3>{t('lms.by_course')}</h3>
      <div className="tabla-wrap"><table className="table"><tbody>{cmp.by_course.map((r) => row(r, r.name ?? t('lms.unassigned'), `c-${r.key ?? 'none'}`))}</tbody></table></div>
      <h3>{t('lms.by_unit')}</h3>
      <div className="tabla-wrap"><table className="table"><tbody>{cmp.by_org_unit.map((r) => row(r, r.name ?? t('lms.unassigned'), `u-${r.key ?? 'none'}`))}</tbody></table></div>
    </section>
  )

  const openSession = async (id: string) => {
    try {
      const s = (await api.get<{ data: Session }>(`/training-sessions/${id}`)).data
      setSession(s)
      setRoster((s.attendees ?? []).map((a) => ({ employment_id: a.employment_id, name: a.person_name ?? a.employment_id, attended: a.attended, hours: a.hours ?? '' })))
    } catch (e) { fail(e) }
  }
  const sessionAct = (fn: () => Promise<{ data: Session }>, ok: string) => void act(async () => {
    const r = await fn()
    setSession(r.data)
  }, ok, loadSessions)

  const sessionsTab = (
    <>
      {can('learning.enrollments.create') && (
        <details className="card" style={{ padding: 16 }}>
          <summary><b>{t('lms.new_session')}</b></summary>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end', marginTop: 8 }}>
            <div><label className="form-label" htmlFor="s-course">{t('lms.course')}</label>
              <select id="s-course" className="form-control" value={newSession.course_id} onChange={(e) => setNewSession({ ...newSession, course_id: e.target.value })}>
                <option value="">{t('lms.choose')}</option>{courses.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
              </select></div>
            {plan && (plan.items ?? []).length > 0 && (
              <div><label className="form-label" htmlFor="s-item">{t('lms.plan_item')}</label>
                <select id="s-item" className="form-control" value={newSession.training_plan_item_id} onChange={(e) => setNewSession({ ...newSession, training_plan_item_id: e.target.value })}>
                  <option value="">{t('lms.none')}</option>{(plan.items ?? []).filter((i) => i.status !== 'cancelled').map((i) => <option key={i.id} value={i.id}>{i.course_title ?? i.title}</option>)}
                </select></div>
            )}
            <div><label className="form-label" htmlFor="s-title">{t('lms.item_title')}</label><input id="s-title" className="form-control" value={newSession.title} onChange={(e) => setNewSession({ ...newSession, title: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="s-start">{t('lms.starts_at')}</label><input id="s-start" type="datetime-local" className="form-control" value={newSession.starts_at} onChange={(e) => setNewSession({ ...newSession, starts_at: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="s-end">{t('lms.ends_at')}</label><input id="s-end" type="datetime-local" className="form-control" value={newSession.ends_at} onChange={(e) => setNewSession({ ...newSession, ends_at: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="s-loc">{t('lms.location')}</label><input id="s-loc" className="form-control" value={newSession.location_text} onChange={(e) => setNewSession({ ...newSession, location_text: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="s-ins">{t('lms.instructor')}</label><input id="s-ins" className="form-control" value={newSession.instructor_name} onChange={(e) => setNewSession({ ...newSession, instructor_name: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="s-cap">{t('lms.capacity')}</label><input id="s-cap" inputMode="numeric" className="form-control" style={{ maxWidth: 90 }} value={newSession.capacity} onChange={(e) => setNewSession({ ...newSession, capacity: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="s-cost">{t('lms.cost_in', { currency })}</label><input id="s-cost" inputMode="decimal" className="form-control" style={{ maxWidth: 120 }} value={newSession.cost} onChange={(e) => setNewSession({ ...newSession, cost: e.target.value })} /></div>
            <button type="button" className="btn btn-primary" disabled={!newSession.course_id || !newSession.starts_at || !newSession.ends_at} onClick={() => void act(async () => {
              const r = await api.post<{ data: Session }>('/training-sessions', {
                course_id: newSession.course_id, training_plan_item_id: newSession.training_plan_item_id || undefined, title: newSession.title || undefined,
                starts_at: new Date(newSession.starts_at).toISOString(), ends_at: new Date(newSession.ends_at).toISOString(),
                location_text: newSession.location_text || undefined, instructor_name: newSession.instructor_name || undefined,
                capacity: numOrNull(newSession.capacity) ?? undefined, cost: money(newSession.cost, currency),
              })
              setNewSession({ course_id: '', training_plan_item_id: '', title: '', starts_at: '', ends_at: '', location_text: '', instructor_name: '', capacity: '', cost: '' })
              await openSession(r.data.id)
            }, 'lms.session_created', loadSessions)}>{t('lms.create_session')}</button>
          </div>
        </details>
      )}
      <section className="card">
        {sessions.length === 0 ? <EmptyState title={t('lms.no_sessions_title')} text={t('lms.no_sessions_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('lms.course')}</th><th>{t('lms.starts_at')}</th><th>{t('lms.location')}</th><th>{t('lms.attended')}</th><th>{t('lms.status')}</th><th /></tr></thead>
              <tbody>
                {sessions.map((s) => (
                  <tr key={s.id}>
                    <td>{s.course_title ?? '—'}{s.title ? <div className="sub2">{s.title}</div> : null}</td>
                    <td>{formatDateTime(locale, s.starts_at)}</td>
                    <td>{s.location_text ?? s.meeting_url ?? '—'}</td>
                    <td>{s.attended_count}</td>
                    <td><StatusBadge tone={s.status === 'held' ? 'ok' : s.status === 'cancelled' ? 'gr' : 'in'}>{t(`lms.session_status_${s.status}`)}</StatusBadge></td>
                    <td><button type="button" className="btn btn-ter btn-sm" onClick={() => void openSession(s.id)}>{t('lms.open')}</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
      {session && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{session.course_title} · {formatDate(locale, session.starts_at)}</h2>
          <p className="sub2">{session.evidence_file_id ? t('lms.evidence_ok') : t('lms.evidence_missing')}</p>
          {roster.length === 0 ? <p className="sub2">{t('lms.no_attendees')}</p> : (
            <div className="tabla-wrap">
              <table className="table">
                <thead><tr><th>{t('lms.person')}</th><th>{t('lms.attended')}</th><th>{t('lms.hours')}</th><th /></tr></thead>
                <tbody>
                  {roster.map((a, i) => (
                    <tr key={a.employment_id}>
                      <td>{a.name}</td>
                      <td><input type="checkbox" aria-label={t('lms.attended_of', { name: a.name })} disabled={session.status !== 'scheduled'} checked={a.attended} onChange={(e) => setRoster(roster.map((x, j) => (j === i ? { ...x, attended: e.target.checked } : x)))} /></td>
                      <td><input aria-label={t('lms.hours_of', { name: a.name })} inputMode="decimal" className="form-control" style={{ maxWidth: 90 }} disabled={session.status !== 'scheduled'} value={a.hours} onChange={(e) => setRoster(roster.map((x, j) => (j === i ? { ...x, hours: e.target.value } : x)))} /></td>
                      <td>{session.status === 'scheduled' && <button type="button" className="btn btn-ter btn-sm" onClick={() => setRoster(roster.filter((_, j) => j !== i))}>{t('lms.remove')}</button>}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          {session.status === 'scheduled' && can('learning.enrollments.update') && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
              <div style={{ minWidth: 240 }}><PersonPicker label={t('lms.add_attendee')} value={person} onChange={(p) => {
                setPerson(null)
                if (p && !roster.some((r) => r.employment_id === p.id)) setRoster([...roster, { employment_id: p.id, name: p.name, attended: true, hours: '' }])
              }} search={searchEmployments} /></div>
              <button type="button" className="btn btn-sec" disabled={roster.length === 0} onClick={() => sessionAct(() => api.post<{ data: Session }>(`/training-sessions/${session.id}/attendance`, {
                attendees: roster.map((r) => ({ employment_id: r.employment_id, attended: r.attended, hours: r.hours === '' ? null : r.hours })),
              }), 'lms.attendance_saved')}>{t('lms.save_attendance')}</button>
              <label className="btn btn-ter">{t('lms.upload_evidence')}
                <input type="file" hidden accept="application/pdf,image/*" onChange={(e) => {
                  const f = e.target.files?.[0]
                  if (f) sessionAct(() => api.upload<{ data: Session }>(`/training-sessions/${session.id}/evidence`, f, f.name), 'lms.evidence_uploaded')
                }} />
              </label>
              <button type="button" className="btn btn-primary" onClick={() => sessionAct(() => api.post<{ data: Session }>(`/training-sessions/${session.id}/hold`), 'lms.session_held')}>{t('lms.hold')}</button>
              <button type="button" className="btn btn-ter" onClick={() => sessionAct(() => api.post<{ data: Session }>(`/training-sessions/${session.id}/cancel`, {}), 'lms.session_cancelled')}>{t('lms.cancel')}</button>
            </div>
          )}
        </section>
      )}
    </>
  )

  return (
    <>
      <PageHeader title={t('lms.plan_title')} sub={t('lms.plan_sub')} />
      <main className="main" id="contenido" tabIndex={-1} style={{ display: 'grid', gap: 12 }}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        <Tabs label={t('lms.plan_title')} value={tab} onChange={setTab} items={[
          { id: 'plan', label: t('lms.tab_plan'), content: planTab },
          { id: 'comparison', label: t('lms.tab_comparison'), content: comparisonTab },
          { id: 'sessions', label: t('lms.tab_sessions'), content: sessionsTab },
        ]} />
      </main>
      {toastNode}
    </>
  )
}
