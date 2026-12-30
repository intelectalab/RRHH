'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formatDate, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { PLAN_TONE, type ActionPlan, type DashboardRow, type Survey } from './types'

/**
 * ENC-7 · Planes de acción por dimensión sobre una encuesta cerrada: cada acción crea una tarea en el motor de tareas;
 * el tablero por unidad compara el puntaje base con la medición siguiente. Avance y vencimientos los calcula la API.
 */
export function ActionPlansTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (msg: string) => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [plans, setPlans] = useState<ActionPlan[]>([])
  const [dashboard, setDashboard] = useState<DashboardRow[]>([])
  const [surveys, setSurveys] = useState<Survey[]>([])
  const [units, setUnits] = useState<Array<{ id: string; name: string }>>([])
  const [form, setForm] = useState({ survey_id: '', dimension: '', org_unit_id: '', title: '', due_on: '' })
  const [open, setOpen] = useState<ActionPlan | null>(null)
  const [item, setItem] = useState({ description: '', due_on: '' })

  const load = useCallback(async () => {
    try {
      setPlans((await api.get<{ data: ActionPlan[] }>('/action-plans')).data)
      setDashboard((await api.get<{ data: { units: DashboardRow[] } }>('/action-plans-dashboard')).data.units)
    } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])
  useEffect(() => {
    if (!can('engagement.action_plans.create')) return
    api.get<{ data: Survey[] }>('/surveys').then((r) => setSurveys(r.data.filter((s) => ['closed', 'results_published', 'archived'].includes(s.status)))).catch(loadFailed(() => setSurveys([])))
    api.get<{ data: Array<{ id: string; name: string }> }>('/org-units?per_page=100').then((r) => setUnits(r.data.map((u) => ({ id: u.id, name: u.name })))).catch(loadFailed(() => setUnits([])))
  }, [can])

  const survey = surveys.find((s) => s.id === form.survey_id)
  const n = (v: string | null) => (v === null ? '—' : formatNumber(locale, v))

  const create = async () => {
    try {
      const r = await api.post<{ data: ActionPlan }>('/action-plans', { ...form, org_unit_id: form.org_unit_id || null, due_on: form.due_on || undefined })
      setOpen(r.data); setForm({ ...form, title: '', due_on: '' }); onDone(t('enc.plan_created')); await load()
    } catch (e) { onError(e) }
  }

  const transition = async (p: ActionPlan, a: string) => {
    const body: Record<string, unknown> = {}
    if (a === 'cancel') {
      const reason = await askText(t('enc.prompt_cancel'))
      if (!reason) return
      body.reason = reason
    }
    try { setOpen((await api.post<{ data: ActionPlan }>(`/action-plans/${p.id}/${a}`, body)).data); onDone(t('enc.done')); await load() } catch (e) { onError(e) }
  }

  const addItem = async () => {
    if (!open) return
    try {
      setOpen((await api.post<{ data: ActionPlan }>(`/action-plans/${open.id}/items`, { description: item.description, due_on: item.due_on || undefined })).data)
      setItem({ description: '', due_on: '' }); await load()
    } catch (e) { onError(e) }
  }

  const setItemStatus = async (itemId: string, status: string) => {
    if (!open) return
    try { setOpen((await api.request<{ data: ActionPlan }>(`/action-plans/${open.id}/items/${itemId}`, 'PATCH', { status })).data); await load() } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {dashboard.length > 0 && (
        <section>
          <h2>{t('enc.dashboard')}</h2>
          <table className="table">
            <thead><tr><th>{t('enc.org_unit')}</th><th>{t('enc.plans')}</th><th>{t('enc.plan_status_active')}</th><th>{t('enc.plan_status_completed')}</th><th>{t('enc.overdue')}</th><th>{t('enc.progress')}</th><th>{t('enc.improved')}</th></tr></thead>
            <tbody>
              {dashboard.map((d) => (
                <tr key={d.org_unit_id ?? d.name}>
                  <td>{d.name}</td><td>{d.plans}</td><td>{d.active}</td><td>{d.completed}</td><td>{d.overdue}</td>
                  <td>{t('enc.pct', { value: d.average_progress })}</td><td>{d.compared === 0 ? '—' : t('enc.improved_value', { improved: d.improved, compared: d.compared })}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      )}

      {can('engagement.action_plans.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('enc.plan_new')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <div><label className="form-label" htmlFor="enc-p-survey">{t('enc.survey')}</label>
              <select id="enc-p-survey" className="form-control" value={form.survey_id} onChange={(e) => setForm({ ...form, survey_id: e.target.value, dimension: '' })}>
                <option value="">{t('enc.choose')}</option>
                {surveys.map((s) => <option key={s.id} value={s.id}>{s.title}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="enc-p-dim">{t('enc.dimension')}</label>
              <select id="enc-p-dim" className="form-control" value={form.dimension} onChange={(e) => setForm({ ...form, dimension: e.target.value })}>
                <option value="">{t('enc.choose')}</option>
                {(survey?.dimensions ?? []).map((d) => <option key={d} value={d}>{d}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="enc-p-unit">{t('enc.org_unit')}</label>
              <select id="enc-p-unit" className="form-control" value={form.org_unit_id} onChange={(e) => setForm({ ...form, org_unit_id: e.target.value })}>
                <option value="">{t('enc.all_org')}</option>
                {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="enc-p-title">{t('enc.title')}</label><input id="enc-p-title" className="form-control" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="enc-p-due">{t('enc.due_on')}</label><input id="enc-p-due" type="date" className="form-control" value={form.due_on} onChange={(e) => setForm({ ...form, due_on: e.target.value })} /></div>
            <button type="button" className="btn btn-primary" disabled={!form.survey_id || !form.dimension || !form.title} onClick={() => void create()}>{t('enc.create')}</button>
          </div>
        </section>
      )}

      {plans.length === 0 ? <EmptyState title={t('enc.plans_empty_title')} text={t('enc.plans_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('enc.title')}</th><th>{t('enc.org_unit')}</th><th>{t('enc.dimension')}</th><th>{t('enc.status')}</th><th>{t('enc.score')}</th><th>{t('enc.progress')}</th><th /></tr></thead>
          <tbody>
            {plans.map((p) => (
              <tr key={p.id}>
                <td>{p.title}<div className="sub2">{p.survey_title}{p.due_on ? ` · ${t('enc.due', { date: formatDate(locale, p.due_on) })}` : ''}</div></td>
                <td>{p.org_unit_name ?? t('enc.all_org')}</td>
                <td>{p.dimension}</td>
                <td><StatusBadge tone={p.overdue ? 'er' : PLAN_TONE[p.status]}>{p.overdue ? t('enc.overdue') : t(`enc.plan_status_${p.status}`)}</StatusBadge></td>
                <td>{n(p.baseline_score)} → {n(p.current_score)}</td>
                <td>{t('enc.pct', { value: p.progress })}</td>
                <td><button type="button" className="btn btn-sm" onClick={() => void api.get<{ data: ActionPlan }>(`/action-plans/${p.id}`).then((r) => setOpen(r.data)).catch(onError)}>{t('enc.open')}</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {open && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }} aria-label={open.title}>
          <h2>{open.title} <StatusBadge tone={PLAN_TONE[open.status]}>{t(`enc.plan_status_${open.status}`)}</StatusBadge></h2>
          {open.cancelled_reason && <p className="sub2">{open.cancelled_reason}</p>}
          <table className="table">
            <thead><tr><th>{t('enc.item')}</th><th>{t('enc.owner')}</th><th>{t('enc.due_on')}</th><th>{t('enc.status')}</th><th /></tr></thead>
            <tbody>
              {(open.items ?? []).map((i) => (
                <tr key={i.id}>
                  <td>{i.description}{i.progress_note && <div className="sub2">{i.progress_note}</div>}</td>
                  <td>{i.owner_name ?? '—'}</td>
                  <td>{i.due_on ? formatDate(locale, i.due_on) : '—'}</td>
                  <td>{t(`enc.item_status_${i.status}`)}</td>
                  <td>{open.status === 'active' && can('engagement.action_plans.update') && (i.status === 'pending' || i.status === 'in_progress') && (
                    <button type="button" className="btn btn-sm" onClick={() => void setItemStatus(i.id, 'done')}>{t('enc.item_done')}</button>
                  )}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {can('engagement.action_plans.update') && (open.status === 'draft' || open.status === 'active') && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
              <div style={{ flex: 1, minWidth: 220 }}><label className="form-label" htmlFor="enc-i-desc">{t('enc.item')}</label><input id="enc-i-desc" className="form-control" value={item.description} onChange={(e) => setItem({ ...item, description: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="enc-i-due">{t('enc.due_on')}</label><input id="enc-i-due" type="date" className="form-control" value={item.due_on} onChange={(e) => setItem({ ...item, due_on: e.target.value })} /></div>
              <button type="button" className="btn" disabled={!item.description} onClick={() => void addItem()}>{t('enc.item_add')}</button>
            </div>
          )}
          <div style={{ display: 'flex', gap: 8 }}>
            {open.allowed_actions.filter((a) => can(`engagement.action_plans.${a === 'complete' ? 'complete' : 'update'}`)).map((a) => (
              <button key={a} type="button" className={a === 'cancel' ? 'btn' : 'btn btn-primary'} onClick={() => void transition(open, a)}>{t(`enc.plan_action_${a}`)}</button>
            ))}
            <button type="button" className="btn" onClick={() => setOpen(null)}>{t('enc.close_panel')}</button>
          </div>
        </section>
      )}
    </div>
  )
}
