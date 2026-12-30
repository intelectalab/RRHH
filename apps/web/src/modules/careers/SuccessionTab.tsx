'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askConfirm, askText } from '@/ui/dialogs'
import { ExportButton } from '@/modules/exports/ExportButton'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { loadOptions, searchEmployments, type Option } from './careers'
import { LEVELS, READINESS, READINESS_TONE, type Matrix, type SuccessionPlan } from './types'

/**
 * CAR-4 · CAR-5 · Posiciones críticas con sus sucesores (confidencial: solo RRHH; cada lectura queda registrada) y matriz
 * de sucesión por unidad. Las posiciones sin sucesor «preparado ahora» se resaltan (RN-CAR-05); el riesgo lo da la API.
 */
export function SuccessionTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (msg: string) => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [plans, setPlans] = useState<SuccessionPlan[]>([])
  const [matrix, setMatrix] = useState<Matrix | null>(null)
  const [units, setUnits] = useState<Option[]>([])
  const [positions, setPositions] = useState<Option[]>([])
  const [unit, setUnit] = useState('')
  const [form, setForm] = useState({ position_id: '', criticality: 'high', vacancy_risk: 'medium' })
  const [open, setOpen] = useState<SuccessionPlan | null>(null)
  const [person, setPerson] = useState<Person | null>(null)
  const [readiness, setReadiness] = useState('one_year')

  const load = useCallback(async () => {
    try {
      setPlans((await api.get<{ data: SuccessionPlan[] }>('/succession-plans')).data)
      setMatrix((await api.get<{ data: Matrix }>(`/succession-matrix${unit ? `?org_unit_id=${unit}` : ''}`)).data)
    } catch (e) { onError(e) }
  }, [unit, onError])

  useEffect(() => { void load() }, [load])
  useEffect(() => {
    loadOptions('/org-units').then(setUnits).catch(onError)
    loadOptions('/positions', 'title').then(setPositions).catch(onError)
  }, [onError])

  const refresh = async (id: string) => { setOpen((await api.get<{ data: SuccessionPlan }>(`/succession-plans/${id}`)).data); await load() }

  const create = async () => {
    try {
      const r = await api.post<{ data: SuccessionPlan }>('/succession-plans', form)
      setForm({ position_id: '', criticality: 'high', vacancy_risk: 'medium' }); setOpen(r.data); onDone(t('car.succession_created')); await load()
    } catch (e) { onError(e) }
  }

  const addCandidate = async () => {
    if (!open || !person) return
    try {
      await api.post(`/succession-plans/${open.id}/candidates`, { employment_id: person.id, readiness })
      setPerson(null); await refresh(open.id)
    } catch (e) { onError(e) }
  }

  const candidateAction = async (candidateId: string, action: 'disclose' | 'remove') => {
    if (!open) return
    try {
      const body: Record<string, unknown> = {}
      if (action === 'remove') {
        const reason = await askText(t('car.prompt_remove'))
        if (!reason) return
        body.reason = reason
      } else if (!(await askConfirm(t('car.confirm_disclose')))) return
      await api.post(`/succession-plans/${open.id}/candidates/${candidateId}/${action}`, body)
      await refresh(open.id)
    } catch (e) { onError(e) }
  }

  const changeReadiness = async (candidateId: string, value: string) => {
    if (!open) return
    try { await api.request(`/succession-plans/${open.id}/candidates/${candidateId}`, 'PATCH', { readiness: value }); await refresh(open.id) } catch (e) { onError(e) }
  }

  const planAction = async (p: SuccessionPlan, a: string) => {
    try {
      const comment = a === 'mark-reviewed' ? await askText(t('car.prompt_review'), { optional: true }) : ''
      if (comment === null) return
      const body = comment ? { comment } : {}
      await api.post(`/succession-plans/${p.id}/${a}`, body)
      onDone(t('car.done'))
      if (a === 'archive') { setOpen(null); await load() } else await refresh(p.id)
    } catch (e) { onError(e) }
  }

  const update = can('careers.succession_plans.update')

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <Notice tone="info">{t('car.confidential')}</Notice>
      {can('careers.succession_plans.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('car.succession_new')}</h2>
          <div><label className="form-label" htmlFor="sp-pos">{t('car.position')}</label>
            <select id="sp-pos" className="form-control" value={form.position_id} onChange={(e) => setForm({ ...form, position_id: e.target.value })}>
              <option value="">{t('car.choose')}</option>
              {positions.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="sp-crit">{t('car.criticality')}</label>
            <select id="sp-crit" className="form-control" value={form.criticality} onChange={(e) => setForm({ ...form, criticality: e.target.value })}>
              {LEVELS.map((l) => <option key={l} value={l}>{t(`car.level_${l}`)}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="sp-risk">{t('car.vacancy_risk')}</label>
            <select id="sp-risk" className="form-control" value={form.vacancy_risk} onChange={(e) => setForm({ ...form, vacancy_risk: e.target.value })}>
              {LEVELS.map((l) => <option key={l} value={l}>{t(`car.level_${l}`)}</option>)}
            </select></div>
          <button type="button" className="btn btn-primary" disabled={!form.position_id} onClick={() => void create()}>{t('car.succession_create')}</button>
        </section>
      )}

      <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
        <h2>{t('car.matrix_title')}</h2>
        <div style={{ display: 'flex', gap: 8, alignItems: 'end', flexWrap: 'wrap' }}>
          <div><label className="form-label" htmlFor="sp-unit">{t('car.org_unit')}</label>
            <select id="sp-unit" className="form-control" value={unit} onChange={(e) => setUnit(e.target.value)}>
              <option value="">{t('car.all')}</option>
              {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </select></div>
          <ExportButton resource="succession_matrix" filters={unit ? { org_unit_id: unit } : {}} onError={(m) => onError(new Error(m))} />
        </div>
        {matrix && (
          <>
            <p>{t('car.matrix_summary', { total: matrix.summary.critical_positions, at_risk: matrix.summary.at_risk, without: matrix.summary.without_successor, review: matrix.summary.under_review })}</p>
            {matrix.positions.length === 0 ? <EmptyState title={t('car.matrix_empty_title')} text={t('car.matrix_empty_text')} /> : (
              <table className="table">
                <thead><tr><th>{t('car.position')}</th><th>{t('car.incumbent')}</th>{READINESS.map((r) => <th key={r}>{t(`car.readiness_${r}`)}</th>)}</tr></thead>
                <tbody>
                  {matrix.positions.map((p) => (
                    <tr key={p.succession_plan_id} style={p.at_risk ? { background: 'var(--wa-50)' } : undefined}>
                      <td>{p.position_code} · {p.position_title}<div className="sub2">{p.org_unit_name}</div>{p.at_risk && <StatusBadge tone="wa">{t('car.at_risk')}</StatusBadge>}</td>
                      <td>{p.incumbent_name ?? t('car.vacant')}</td>
                      {READINESS.map((r) => <td key={r}>{p.coverage[r].map((c) => c.name).join(', ') || '—'}</td>)}
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </>
        )}
      </section>

      {plans.length > 0 && (
        <table className="table">
          <thead><tr><th>{t('car.position')}</th><th>{t('car.criticality')}</th><th>{t('car.status')}</th><th>{t('car.ready_now')}</th><th /></tr></thead>
          <tbody>
            {plans.map((p) => (
              <tr key={p.id}>
                <td>{p.position_code} · {p.position_title}<div className="sub2">{p.incumbent_name ?? t('car.vacant')}</div></td>
                <td>{t(`car.level_${p.criticality}`)}</td>
                <td><StatusBadge tone={p.status === 'under_review' ? 'wa' : p.status === 'active' ? 'ok' : 'gr'}>{t(`car.succession_status_${p.status}`)}</StatusBadge></td>
                <td>{p.ready_now_count}</td>
                <td><button type="button" className="btn btn-sm" onClick={() => void refresh(p.id).catch(onError)}>{t('car.open')}</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {open && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }} aria-label={open.position_title ?? ''}>
          <h2>{open.position_code} · {open.position_title}</h2>
          {open.status === 'under_review' && <Notice tone="warn">{open.review_reason}</Notice>}
          <table className="table">
            <thead><tr><th>{t('car.successor')}</th><th>{t('car.readiness')}</th><th>{t('car.disclosed')}</th><th /></tr></thead>
            <tbody>
              {(open.successors ?? []).map((c) => (
                <tr key={c.id}>
                  <td>{c.name}{c.notes && <div className="sub2">{c.notes}</div>}</td>
                  <td>{update ? (
                    <select aria-label={t('car.readiness')} className="form-control" value={c.readiness} onChange={(e) => void changeReadiness(c.id, e.target.value)}>
                      {READINESS.map((r) => <option key={r} value={r}>{t(`car.readiness_${r}`)}</option>)}
                    </select>
                  ) : <StatusBadge tone={READINESS_TONE[c.readiness]}>{t(`car.readiness_${c.readiness}`)}</StatusBadge>}</td>
                  <td>{c.disclosed_at ? formatDate(locale, c.disclosed_at) : t('car.not_disclosed')}</td>
                  <td style={{ display: 'flex', gap: 4 }}>
                    {update && !c.disclosed_at && <button type="button" className="btn btn-sm" onClick={() => void candidateAction(c.id, 'disclose')}>{t('car.disclose')}</button>}
                    {update && <button type="button" className="btn btn-sm" onClick={() => void candidateAction(c.id, 'remove')}>{t('car.remove')}</button>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {update && open.status !== 'archived' && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
              <PersonPicker label={t('car.successor')} value={person} onChange={setPerson} search={searchEmployments} />
              <div><label className="form-label" htmlFor="sp-ready">{t('car.readiness')}</label>
                <select id="sp-ready" className="form-control" value={readiness} onChange={(e) => setReadiness(e.target.value)}>
                  {READINESS.map((r) => <option key={r} value={r}>{t(`car.readiness_${r}`)}</option>)}
                </select></div>
              <button type="button" className="btn" disabled={!person} onClick={() => void addCandidate()}>{t('car.successor_add')}</button>
            </div>
          )}
          <div style={{ display: 'flex', gap: 8 }}>
            {open.allowed_actions.filter((a) => can(`careers.succession_plans.${a === 'archive' ? 'archive' : 'update'}`)).map((a) => {
              const path = a === 'mark_reviewed' ? 'mark-reviewed' : a
              return <button key={a} type="button" className="btn" onClick={() => void planAction(open, path)}>{t(`car.succession_action_${a}`)}</button>
            })}
            <button type="button" className="btn" onClick={() => setOpen(null)}>{t('car.close_panel')}</button>
          </div>
        </section>
      )}
    </div>
  )
}
