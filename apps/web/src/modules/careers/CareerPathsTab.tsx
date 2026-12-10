'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { loadOptions, searchEmployments, type Option } from './careers'
import type { CareerGaps, CareerPath } from './types'

type StepDraft = { from_job_profile_id: string; job_profile_id: string; typical_months: string; is_lateral: boolean; requirements: string }
const EMPTY_STEP: StepDraft = { from_job_profile_id: '', job_profile_id: '', typical_months: '', is_lateral: false, requirements: '' }

/**
 * CAR-2 · CAR-3 · Rutas de carrera sobre perfiles de puesto (con bifurcaciones y pasos laterales) y brecha de una persona
 * frente a un puesto destino con acciones sugeridas. La ruta informa requisitos; no promete promociones (RN-CAR-03).
 */
export function CareerPathsTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (msg: string) => void }) {
  const { t } = useT()
  const { can } = useSession()
  const [paths, setPaths] = useState<CareerPath[]>([])
  const [profiles, setProfiles] = useState<Option[]>([])
  const [name, setName] = useState('')
  const [steps, setSteps] = useState<StepDraft[]>([{ ...EMPTY_STEP }])
  const [person, setPerson] = useState<Person | null>(null)
  const [target, setTarget] = useState('')
  const [gaps, setGaps] = useState<CareerGaps | null>(null)

  const load = useCallback(async () => {
    try {
      setPaths((await api.get<{ data: CareerPath[] }>('/career-paths')).data)
      setProfiles(await loadOptions('/job-profiles'))
    } catch (e) { onError(e) }
  }, [onError])

  useEffect(() => { void load() }, [load])

  const setStep = (i: number, patch: Partial<StepDraft>) => setSteps(steps.map((s, j) => (j === i ? { ...s, ...patch } : s)))

  const create = async () => {
    try {
      await api.post('/career-paths', {
        name,
        steps: steps.filter((s) => s.job_profile_id).map((s, i) => ({
          from_job_profile_id: s.from_job_profile_id || null, job_profile_id: s.job_profile_id, step_order: i + 1,
          typical_months: s.typical_months ? Number(s.typical_months) : undefined, is_lateral: s.is_lateral, requirements: s.requirements || undefined,
        })),
      })
      setName(''); setSteps([{ ...EMPTY_STEP }]); onDone(t('car.path_created')); await load()
    } catch (e) { onError(e) }
  }

  const toggle = async (p: CareerPath) => {
    try { await api.post(`/career-paths/${p.id}/${p.status === 'active' ? 'archive' : 'restore'}`); await load() } catch (e) { onError(e) }
  }

  const compare = async () => {
    if (!person || !target) return
    try { setGaps((await api.get<{ data: CareerGaps }>(`/employments/${person.id}/career-gaps?target_job_profile_id=${target}`)).data) } catch (e) { onError(e) }
  }

  const profileSelect = (id: string, value: string, onChange: (v: string) => void, empty: string) => (
    <select id={id} className="form-control" value={value} onChange={(e) => onChange(e.target.value)}>
      <option value="">{empty}</option>
      {profiles.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
    </select>
  )

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('careers.paths.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('car.path_new')}</h2>
          <div><label className="form-label" htmlFor="cp-name">{t('car.name')}</label><input id="cp-name" className="form-control" value={name} onChange={(e) => setName(e.target.value)} /></div>
          {steps.map((s, i) => (
            <div key={i} style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
              <div><label className="form-label" htmlFor={`cp-from-${i}`}>{t('car.step_from')}</label>{profileSelect(`cp-from-${i}`, s.from_job_profile_id, (v) => setStep(i, { from_job_profile_id: v }), t('car.step_start'))}</div>
              <div><label className="form-label" htmlFor={`cp-to-${i}`}>{t('car.step_to')}</label>{profileSelect(`cp-to-${i}`, s.job_profile_id, (v) => setStep(i, { job_profile_id: v }), t('car.choose'))}</div>
              <div><label className="form-label" htmlFor={`cp-m-${i}`}>{t('car.typical_months')}</label><input id={`cp-m-${i}`} inputMode="numeric" className="form-control" value={s.typical_months} onChange={(e) => setStep(i, { typical_months: e.target.value })} /></div>
              <div><label className="form-label" htmlFor={`cp-r-${i}`}>{t('car.requirements')}</label><input id={`cp-r-${i}`} className="form-control" value={s.requirements} onChange={(e) => setStep(i, { requirements: e.target.value })} /></div>
              <label style={{ display: 'flex', gap: 6 }}><input type="checkbox" checked={s.is_lateral} onChange={(e) => setStep(i, { is_lateral: e.target.checked })} />{t('car.lateral')}</label>
            </div>
          ))}
          <div style={{ display: 'flex', gap: 8 }}>
            <button type="button" className="btn" onClick={() => setSteps([...steps, { ...EMPTY_STEP }])}>{t('car.step_add')}</button>
            <button type="button" className="btn btn-primary" disabled={!name || !steps.some((s) => s.job_profile_id)} onClick={() => void create()}>{t('car.path_create')}</button>
          </div>
        </section>
      )}

      {paths.length === 0 ? <EmptyState title={t('car.paths_empty_title')} text={t('car.paths_empty_text')} /> : paths.map((p) => (
        <section key={p.id} className="card" style={{ padding: 16 }}>
          <h2>{p.name} <StatusBadge tone={p.status === 'active' ? 'ok' : 'gr'}>{t(`car.path_status_${p.status}`)}</StatusBadge></h2>
          <ul>
            {p.steps.map((s) => (
              <li key={s.id}>
                {s.from_job_profile_name ? t('car.step_line', { from: s.from_job_profile_name, to: s.job_profile_name }) : s.job_profile_name}
                {s.is_lateral && <> · {t('car.lateral')}</>}
                {s.typical_months !== null && <> · {t('car.months', { value: s.typical_months })}</>}
                {s.requirements && <div className="sub2">{s.requirements}</div>}
              </li>
            ))}
          </ul>
          {p.allowed_actions.length > 0 && can('careers.paths.archive') && (
            <button type="button" className="btn btn-sm" onClick={() => void toggle(p)}>{t(p.status === 'active' ? 'car.archive' : 'car.restore')}</button>
          )}
        </section>
      ))}

      {can('careers.development_plans.view') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('car.compare_title')}</h2>
          <PersonPicker label={t('car.employee')} value={person} onChange={setPerson} search={searchEmployments} />
          <div><label className="form-label" htmlFor="cp-target">{t('car.target_profile')}</label>{profileSelect('cp-target', target, setTarget, t('car.choose'))}</div>
          <div><button type="button" className="btn" disabled={!person || !target} onClick={() => void compare()}>{t('car.compare')}</button></div>
          {gaps && <GapsTable gaps={gaps} />}
        </section>
      )}
    </div>
  )
}

/** Brecha frente al puesto destino con las acciones sugeridas (las calcula la API). */
export function GapsTable({ gaps }: { gaps: CareerGaps }) {
  const { t } = useT()
  return (
    <>
      <p className="sub2">{gaps.notice}</p>
      <p>{t('car.gap_summary', { meets: gaps.summary.meets, below: gaps.summary.below, not_assessed: gaps.summary.not_assessed })}</p>
      <table className="table">
        <thead><tr><th>{t('car.competency')}</th><th>{t('car.levels')}</th><th>{t('car.status')}</th><th>{t('car.suggested')}</th></tr></thead>
        <tbody>
          {gaps.competencies.map((g) => (
            <tr key={g.competency_id}>
              <td>{g.competency_name}</td>
              <td>{t('car.gap_levels', { current: g.current_level ?? '—', required: g.required_level })}</td>
              <td><StatusBadge tone={g.status === 'below' ? 'wa' : g.status === 'meets' ? 'ok' : 'gr'}>{t(`car.gap_${g.status}`)}</StatusBadge></td>
              <td>{(g.suggested_actions ?? []).map((s) => <div key={s.action_kind} className="sub2">{s.description}</div>)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </>
  )
}
