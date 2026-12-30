'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askConfirm } from '@/ui/dialogs'
import { Card } from '@/ui/components/Card'
import { Modal } from '@/ui/components/Modal'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { ENROLLMENT_TONE, money, type AvailableBenefit, type Enrollment, type MyBenefits } from './types'

/**
 * Portal → Mis beneficios (BNF-4): lo que tengo activo y cómo usarlo, mis solicitudes, lo disponible para mí (la API
 * evalúa la elegibilidad) e inscribirme eligiendo plan y derechohabientes registrados, aceptando el copago.
 */
export function MyBenefitsScreen() {
  const { t, locale } = useT()
  const [data, setData] = useState<MyBenefits | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)
  const [choose, setChoose] = useState<{ employment: MyBenefits['employments'][number]; benefit: AvailableBenefit } | null>(null)
  const [plan, setPlan] = useState('')
  const [deps, setDeps] = useState<string[]>([])
  const [accept, setAccept] = useState(false)

  const fail = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('bnf.error')), [t])
  const load = useCallback(async () => {
    try { setData((await api.get<{ data: MyBenefits }>('/me/benefits')).data); setError(null) } catch (e) { fail(e) }
  }, [fail])
  useEffect(() => { void load() }, [load])

  const open = (employment: MyBenefits['employments'][number], benefit: AvailableBenefit) => {
    setChoose({ employment, benefit }); setPlan(benefit.plans[0]?.id ?? ''); setDeps([]); setAccept(false)
  }

  const enroll = async () => {
    if (!choose) return
    try {
      await api.post('/me/benefit-enrollments', { benefit_id: choose.benefit.id, benefit_plan_id: plan || undefined, dependent_ids: deps, accept_cost: accept })
      setChoose(null); setDone(t('bnf.my_enrolled')); await load()
    } catch (e) { fail(e) }
  }

  const cancel = async (e: Enrollment) => {
    if (!(await askConfirm(t('bnf.confirm_cancel')))) return
    try { await api.post(`/me/benefit-enrollments/${e.id}/cancel`); setDone(t('bnf.my_cancelled')); await load() } catch (err) { fail(err) }
  }

  const cost = choose ? (choose.benefit.plans.find((p) => p.id === plan)?.cost_employee ?? choose.benefit.cost_employee) : null
  const enrollment = (e: Enrollment) => (
    <Card key={e.id} title={e.benefit_name}>
      <p><StatusBadge tone={ENROLLMENT_TONE[e.status]}>{t(`bnf.enr_${e.status}`)}</StatusBadge> {e.plan_name}</p>
      <p className="sub2">{t('bnf.since', { date: formatDate(locale, e.starts_on) })}{e.ends_on && ` · ${t('bnf.until', { date: formatDate(locale, e.ends_on) })}`}</p>
      {e.cost_employee && <p>{t('bnf.my_cost', { amount: money(locale, e.cost_employee) })}</p>}
      {e.cost_employer && <p className="sub2">{t('bnf.company_pays', { amount: money(locale, e.cost_employer) })}</p>}
      {e.dependents.length > 0 && <p className="sub2">{t('bnf.covers', { names: e.dependents.map((d) => d.full_name ?? t(`bnf.rel_${d.relationship}`)).join(', ') })}</p>}
      {e.usage_instructions && e.status === 'active' && <p>{e.usage_instructions}</p>}
      {e.decision_reason && <p className="sub2">{e.decision_reason}</p>}
      {e.allowed_actions.includes('cancel') && <button type="button" className="btn btn-tertiary" onClick={() => void cancel(e)}>{t('bnf.action_cancel')}</button>}
    </Card>
  )

  return (
    <>
      <PageHeader title={t('bnf.my_title')} sub={t('bnf.my_sub')} />
      <main className="main portal-main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {done && <Notice tone="ok" onDismiss={() => setDone(null)}>{done}</Notice>}
        {data && data.employments.length === 0 && <EmptyState title={t('bnf.my_none_title')} text={t('bnf.my_none_text')} />}
        {data?.employments.map((emp) => (
          <section key={emp.employment_id} style={{ display: 'grid', gap: 12 }}>
            {data.employments.length > 1 && <h2>{emp.legal_entity_name}</h2>}
            <h2>{t('bnf.my_active')}</h2>
            {emp.active.length === 0 ? <p className="sub2">{t('bnf.my_active_empty')}</p> : <div className="portal-cards">{emp.active.map(enrollment)}</div>}
            {emp.requested.length > 0 && (<><h2>{t('bnf.my_requested')}</h2><div className="portal-cards">{emp.requested.map(enrollment)}</div></>)}
            <h2>{t('bnf.my_available')}</h2>
            {!emp.window_open && <Notice tone="info">{t('bnf.my_window_closed')}</Notice>}
            {emp.available.length === 0 ? <p className="sub2">{t('bnf.my_available_empty')}</p> : (
              <div className="portal-cards">
                {emp.available.map((b) => (
                  <Card key={b.id} title={b.name}>
                    <p className="sub2">{t(`bnf.cat_${b.category}`)}{b.provider_name && ` · ${b.provider_name}`}</p>
                    {b.description && <p>{b.description}</p>}
                    <p>{b.cost_employee ? t('bnf.my_cost', { amount: money(locale, b.cost_employee) }) : t('bnf.no_cost')}</p>
                    {b.cost_employer && <p className="sub2">{t('bnf.company_pays', { amount: money(locale, b.cost_employer) })}</p>}
                    {b.requires_approval && <p className="sub2">{t('bnf.needs_approval')}</p>}
                    <button type="button" className="btn btn-primary" disabled={!emp.window_open} onClick={() => open(emp, b)}>{t('bnf.enroll')}</button>
                  </Card>
                ))}
              </div>
            )}
            {emp.history.length > 0 && (<><h2>{t('bnf.my_history')}</h2><div className="portal-cards">{emp.history.map(enrollment)}</div></>)}
          </section>
        ))}

        {choose && (
          <Modal title={t('bnf.enroll_in', { name: choose.benefit.name })} onClose={() => setChoose(null)} footer={(
            <>
              <button type="button" className="btn btn-secondary" onClick={() => setChoose(null)}>{t('bnf.close')}</button>
              <button type="button" className="btn btn-primary" disabled={cost !== null && !accept} onClick={() => void enroll()}>{t('bnf.confirm_enroll')}</button>
            </>
          )}>
            {choose.benefit.plans.length > 0 && (
              <div><label className="form-label" htmlFor="my-bnf-plan">{t('bnf.plan')}</label>
                <select id="my-bnf-plan" className="form-control" value={plan} onChange={(e) => setPlan(e.target.value)}>
                  {choose.benefit.plans.map((p) => <option key={p.id} value={p.id}>{p.name} · {money(locale, p.cost_employee)}</option>)}
                </select></div>
            )}
            {choose.benefit.allows_dependents && (
              <fieldset>
                <legend className="form-label">{t('bnf.dependents', { max: choose.benefit.max_dependents ?? '—' })}</legend>
                {choose.employment.dependents.length === 0 ? <p className="sub2">{t('bnf.no_dependents')}</p> : choose.employment.dependents.map((d) => (
                  <label key={d.id} style={{ display: 'block' }}>
                    <input type="checkbox" checked={deps.includes(d.id)} onChange={(e) => setDeps(e.target.checked ? [...deps, d.id] : deps.filter((x) => x !== d.id))} /> {d.full_name} · {t(`bnf.rel_${d.relationship}`)}
                  </label>
                ))}
              </fieldset>
            )}
            {cost && (
              <label style={{ display: 'block', marginTop: 12 }}>
                <input type="checkbox" checked={accept} onChange={(e) => setAccept(e.target.checked)} /> {t('bnf.accept_cost', { amount: money(locale, cost) })}
              </label>
            )}
          </Modal>
        )}
      </main>
    </>
  )
}
