'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { Card } from '@/ui/components/Card'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { GapsTable } from './CareerPathsTab'
import { PLAN_TONE, READINESS_TONE, type CareerGaps, type DevelopmentPlan, type MyPaths, type Nomination } from './types'

/**
 * Portal → Mi desarrollo (CAR-1 · CAR-2 · CAR-3 · CAR-4): mis planes (doy mi conformidad y registro mi avance), las rutas
 * posibles desde mi puesto con la brecha frente a cada destino, y las posiciones para las que RRHH me comunicó que soy
 * sucesor (RN-CAR-02). Brechas y avance los calcula la API.
 */
export function MyDevelopmentScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const [plans, setPlans] = useState<DevelopmentPlan[]>([])
  const [paths, setPaths] = useState<MyPaths | null>(null)
  const [nominations, setNominations] = useState<Nomination[]>([])
  const [gaps, setGaps] = useState<CareerGaps | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [done, setDone] = useState<string | null>(null)

  const fail = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('car.error')), [t])

  const load = useCallback(async () => {
    try {
      setPlans((await api.get<{ data: DevelopmentPlan[] }>('/me/development-plans')).data)
      setNominations((await api.get<{ data: Nomination[] }>('/me/succession-nominations')).data)
      if (can('careers.paths.view')) setPaths((await api.get<{ data: MyPaths }>('/me/career-paths')).data)
      setError(null)
    } catch (e) { fail(e) }
  }, [can, fail])

  useEffect(() => { void load() }, [load])

  const agree = async (p: DevelopmentPlan) => {
    try {
      const comment = await askText(t('car.prompt_agree'), { optional: true })
      if (comment === null) return
      await api.post(`/me/development-plans/${p.id}/agree`, comment ? { comment } : {})
      setDone(t('car.agreed')); await load()
    } catch (e) { fail(e) }
  }

  const progress = async (actionId: string) => {
    const value = await askText(t('car.prompt_progress'), { type: 'number', integer: true, min: 0, max: 100 })
    if (value === null) return
    try { await api.post(`/me/development-plan-actions/${actionId}/progress`, { progress_pct: Number(value) }); await load() } catch (e) { fail(e) }
  }

  const compare = async (target: string) => {
    if (!paths?.employment_id) return
    try { setGaps((await api.get<{ data: CareerGaps }>(`/employments/${paths.employment_id}/career-gaps?target_job_profile_id=${target}`)).data) } catch (e) { fail(e) }
  }

  return (
    <>
      <PageHeader title={t('car.my_title')} sub={t('car.my_sub')} />
      <main className="main portal-main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        {done && <Notice tone="ok" onDismiss={() => setDone(null)}>{done}</Notice>}

        <h2>{t('car.my_plans')}</h2>
        {plans.length === 0 ? <EmptyState title={t('car.my_plans_empty_title')} text={t('car.my_plans_empty_text')} /> : (
          <div className="portal-cards">
            {plans.map((p) => (
              <Card key={p.id} title={p.title}>
                <p><StatusBadge tone={PLAN_TONE[p.status]}>{t(`car.plan_status_${p.status}`)}</StatusBadge> {t('car.pct', { value: p.progress_pct })}</p>
                {p.due_on && <p className="sub2">{t('car.due', { date: formatDate(locale, p.due_on) })}</p>}
                <ul className="portal-list">
                  {p.actions.map((a) => (
                    <li key={a.id}>
                      {t(`car.kind_${a.action_kind}`)} · {a.description} · {t('car.pct', { value: a.progress_pct })}
                      {p.status === 'active' && a.status !== 'done' && a.status !== 'dropped' && (
                        <> <button type="button" className="btn btn-sm" onClick={() => void progress(a.id)}>{t('car.progress_register')}</button></>
                      )}
                    </li>
                  ))}
                </ul>
                {p.allowed_actions.includes('agree') && <button type="button" className="btn btn-primary" onClick={() => void agree(p)}>{t('car.agree')}</button>}
                {p.employee_agreed_at && <p className="sub2">{t('car.agreed_on', { date: formatDate(locale, p.employee_agreed_at) })}</p>}
              </Card>
            ))}
          </div>
        )}

        {paths && (
          <>
            <h2>{t('car.my_paths', { profile: paths.job_profile_name ?? '—' })}</h2>
            <p className="sub2">{paths.notice}</p>
            {paths.next_steps.length === 0 ? <EmptyState title={t('car.my_paths_empty_title')} text={t('car.my_paths_empty_text')} /> : (
              <div className="portal-cards">
                {paths.next_steps.map((s) => (
                  <Card key={`${s.career_path_name}-${s.job_profile_id}`} title={s.job_profile_name}>
                    <p className="sub2">{s.career_path_name}{s.is_lateral && <> · {t('car.lateral')}</>}{s.typical_months !== null && <> · {t('car.months', { value: s.typical_months })}</>}</p>
                    {s.requirements && <p>{s.requirements}</p>}
                    <button type="button" className="btn btn-sm" onClick={() => void compare(s.job_profile_id)}>{t('car.my_compare')}</button>
                  </Card>
                ))}
              </div>
            )}
            {gaps && <Card title={t('car.gap_to', { profile: gaps.target_job_profile_name ?? '' })}><GapsTable gaps={gaps} /></Card>}
          </>
        )}

        {nominations.length > 0 && (
          <>
            <h2>{t('car.my_nominations')}</h2>
            <ul className="portal-list">
              {nominations.map((n) => (
                <li key={n.id}>{n.position_title} <StatusBadge tone={READINESS_TONE[n.readiness]}>{t(`car.readiness_${n.readiness}`)}</StatusBadge></li>
              ))}
            </ul>
          </>
        )}
      </main>
    </>
  )
}
