'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { searchEmployments } from './careers'
import { ACTION_KINDS, PLAN_TONE, type DevelopmentPlan, type Gap } from './types'

/**
 * CAR-1 · Planes de desarrollo: se arman desde las brechas frente al puesto (CMP-4), el colaborador da su conformidad en
 * el portal y recién entonces el jefe o RRHH lo activa. El avance del plan lo calcula la API.
 */
export function DevelopmentPlansTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (msg: string) => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [plans, setPlans] = useState<DevelopmentPlan[]>([])
  const [status, setStatus] = useState('')
  const [person, setPerson] = useState<Person | null>(null)
  const [gaps, setGaps] = useState<Gap[]>([])
  const [picked, setPicked] = useState<string[]>([])
  const [form, setForm] = useState({ title: '', starts_on: '', due_on: '' })
  const [open, setOpen] = useState<DevelopmentPlan | null>(null)
  const [action, setAction] = useState({ action_kind: 'project', description: '', due_on: '' })

  const load = useCallback(async () => {
    try {
      const q = status ? `?filter[status]=${status}` : ''
      setPlans((await api.get<{ data: DevelopmentPlan[] }>(`/development-plans${q}`)).data)
    } catch (e) { onError(e) }
  }, [status, onError])

  useEffect(() => { void load() }, [load])

  useEffect(() => {
    setPicked([])
    if (!person) { setGaps([]); return }
    api.get<{ data: Gap[] }>(`/employments/${person.id}/development-gaps`).then((r) => setGaps(r.data)).catch(onError)
  }, [person, onError])

  const create = async () => {
    if (!person) return
    try {
      const r = await api.post<{ data: DevelopmentPlan }>('/development-plans', {
        employment_id: person.id, title: form.title, origin: 'manager', starts_on: form.starts_on || undefined, due_on: form.due_on || undefined, gap_competency_ids: picked,
      })
      setForm({ title: '', starts_on: '', due_on: '' }); setPerson(null); setOpen(r.data)
      onDone(t('car.plan_created')); await load()
    } catch (e) { onError(e) }
  }

  const transition = async (p: DevelopmentPlan, a: string) => {
    try {
      const body: Record<string, unknown> = {}
      if (a === 'cancel') {
        const reason = await askText(t('car.prompt_cancel'))
        if (!reason) return
        body.reason = reason
      }
      if (a === 'complete') {
        const notes = await askText(t('car.prompt_closing'), { optional: true })
        if (notes === null) return
        if (notes) body.closing_notes = notes
      }
      const r = await api.post<{ data: DevelopmentPlan }>(`/development-plans/${p.id}/${a}`, body)
      setOpen(r.data); onDone(t('car.done')); await load()
    } catch (e) { onError(e) }
  }

  const addAction = async () => {
    if (!open) return
    try {
      const r = await api.post<{ data: DevelopmentPlan }>(`/development-plans/${open.id}/actions`, { ...action, due_on: action.due_on || undefined })
      setOpen(r.data); setAction({ action_kind: 'project', description: '', due_on: '' }); await load()
    } catch (e) { onError(e) }
  }

  const progress = async (actionId: string) => {
    if (!open) return
    const value = await askText(t('car.prompt_progress'), { type: 'number', integer: true, min: 0, max: 100 })
    if (value === null) return
    try {
      const r = await api.post<{ data: DevelopmentPlan }>(`/development-plans/${open.id}/actions/${actionId}/progress`, { progress_pct: Number(value) })
      setOpen(r.data); await load()
    } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('careers.development_plans.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('car.plan_new')}</h2>
          <PersonPicker label={t('car.employee')} value={person} onChange={setPerson} search={searchEmployments} required />
          {person && (gaps.length === 0 ? <p className="sub2">{t('car.no_gaps')}</p> : (
            <fieldset style={{ border: 0, padding: 0, display: 'grid', gap: 4 }}>
              <legend className="form-label">{t('car.gaps_pick')}</legend>
              {gaps.map((g) => (
                <label key={g.competency_id} style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                  <input type="checkbox" disabled={g.status === 'meets'} checked={picked.includes(g.competency_id)}
                    onChange={(e) => setPicked(e.target.checked ? [...picked, g.competency_id] : picked.filter((x) => x !== g.competency_id))} />
                  <span>{g.competency_name}</span>
                  <StatusBadge tone={g.status === 'below' ? 'wa' : g.status === 'meets' ? 'ok' : 'gr'}>{t(`car.gap_${g.status}`)}</StatusBadge>
                  <span className="sub2">{t('car.gap_levels', { current: g.current_level ?? '—', required: g.required_level })}</span>
                </label>
              ))}
            </fieldset>
          ))}
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <div><label className="form-label" htmlFor="car-title">{t('car.title')}</label><input id="car-title" className="form-control" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="car-start">{t('car.starts_on')}</label><input id="car-start" type="date" className="form-control" value={form.starts_on} onChange={(e) => setForm({ ...form, starts_on: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="car-due">{t('car.due_on')}</label><input id="car-due" type="date" className="form-control" value={form.due_on} onChange={(e) => setForm({ ...form, due_on: e.target.value })} /></div>
          </div>
          <div><button type="button" className="btn btn-primary" disabled={!person || !form.title} onClick={() => void create()}>{t('car.plan_create')}</button></div>
        </section>
      )}

      <div>
        <label className="form-label" htmlFor="car-status">{t('car.status')}</label>
        <select id="car-status" className="form-control" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">{t('car.all')}</option>
          {(['draft', 'active', 'completed', 'cancelled'] as const).map((s) => <option key={s} value={s}>{t(`car.plan_status_${s}`)}</option>)}
        </select>
      </div>
      {plans.length === 0 ? <EmptyState title={t('car.plans_empty_title')} text={t('car.plans_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('car.employee')}</th><th>{t('car.title')}</th><th>{t('car.status')}</th><th>{t('car.progress')}</th><th>{t('car.agreement')}</th><th /></tr></thead>
          <tbody>
            {plans.map((p) => (
              <tr key={p.id}>
                <td>{p.employee_name}<div className="sub2">{p.org_unit_name}</div></td>
                <td>{p.title}{p.due_on && <div className="sub2">{t('car.due', { date: formatDate(locale, p.due_on) })}</div>}</td>
                <td><StatusBadge tone={PLAN_TONE[p.status]}>{t(`car.plan_status_${p.status}`)}</StatusBadge></td>
                <td>{t('car.pct', { value: p.progress_pct })}</td>
                <td>{p.employee_agreed_at ? formatDate(locale, p.employee_agreed_at) : t('car.agreement_pending')}</td>
                <td><button type="button" className="btn btn-sm" onClick={() => setOpen(p)}>{t('car.open')}</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {open && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }} aria-label={open.title}>
          <h2>{open.title} · {open.employee_name}</h2>
          <p><StatusBadge tone={PLAN_TONE[open.status]}>{t(`car.plan_status_${open.status}`)}</StatusBadge> {t('car.pct', { value: open.progress_pct })}</p>
          {open.employee_agreement_comment && <p className="sub2">{t('car.agreement_comment', { comment: open.employee_agreement_comment })}</p>}
          <table className="table">
            <thead><tr><th>{t('car.action')}</th><th>{t('car.competency')}</th><th>{t('car.due_on')}</th><th>{t('car.progress')}</th><th /></tr></thead>
            <tbody>
              {open.actions.map((a) => (
                <tr key={a.id}>
                  <td>{t(`car.kind_${a.action_kind}`)} · {a.description}{a.course_title && <div className="sub2">{a.course_title}</div>}{a.mentor_name && <div className="sub2">{t('car.mentor', { name: a.mentor_name })}</div>}</td>
                  <td>{a.competency_name ?? '—'}{a.target_level !== null && <div className="sub2">{t('car.gap_levels', { current: a.current_level ?? '—', required: a.target_level })}</div>}</td>
                  <td>{a.due_on ? formatDate(locale, a.due_on) : '—'}</td>
                  <td>{t('car.pct', { value: a.progress_pct })}</td>
                  <td>{open.status === 'active' && a.status !== 'done' && a.status !== 'dropped' && can('careers.development_plans.update') && <button type="button" className="btn btn-sm" onClick={() => void progress(a.id)}>{t('car.progress_register')}</button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {can('careers.development_plans.update') && (open.status === 'draft' || open.status === 'active') && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
              <div><label className="form-label" htmlFor="car-akind">{t('car.action_kind')}</label>
                <select id="car-akind" className="form-control" value={action.action_kind} onChange={(e) => setAction({ ...action, action_kind: e.target.value })}>
                  {ACTION_KINDS.map((k) => <option key={k} value={k}>{t(`car.kind_${k}`)}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor="car-adesc">{t('car.description')}</label><input id="car-adesc" className="form-control" value={action.description} onChange={(e) => setAction({ ...action, description: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="car-adue">{t('car.due_on')}</label><input id="car-adue" type="date" className="form-control" value={action.due_on} onChange={(e) => setAction({ ...action, due_on: e.target.value })} /></div>
              <button type="button" className="btn" disabled={!action.description} onClick={() => void addAction()}>{t('car.action_add')}</button>
            </div>
          )}
          <div style={{ display: 'flex', gap: 8 }}>
            {open.allowed_actions.filter((a) => a !== 'agree' && can(`careers.development_plans.${a === 'cancel' ? 'update' : a}`)).map((a) => (
              <button key={a} type="button" className={a === 'cancel' ? 'btn' : 'btn btn-primary'} onClick={() => void transition(open, a)}>{t(`car.plan_action_${a}`)}</button>
            ))}
            <button type="button" className="btn" onClick={() => setOpen(null)}>{t('car.close_panel')}</button>
          </div>
        </section>
      )}
    </div>
  )
}
