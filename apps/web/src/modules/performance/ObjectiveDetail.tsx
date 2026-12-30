'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { ask } from '@/ui/dialogs'
import { Notice } from '@/ui/components/Notice'
import { SidePanel } from '@/ui/components/SidePanel'
import { StatusBadge } from '@/ui/components/Status'
import { OBJECTIVE_TONE, type CheckIn, type KeyResult, type Objective } from './types'

const NEEDS_REASON = new Set(['return', 'cancel', 'mark-at-risk', 'change-target'])

/** Barra de avance: el porcentaje lo calcula el servidor (regla 11); aquí solo se dibuja. */
export function ProgressBar({ pct, label }: { pct: string; label: string }) {
  const value = Math.max(0, Math.min(100, Number.parseFloat(pct) || 0))
  return (
    <div className="okr-bar" role="progressbar" aria-label={label} aria-valuenow={value} aria-valuemin={0} aria-valuemax={100}>
      <span style={{ width: `${value}%` }} />
    </div>
  )
}

/**
 * OKR-2 · OKR-4 · Detalle del objetivo: resultados clave con su avance, registro rápido de avance con confianza y
 * evidencia, historial de actualizaciones y acciones permitidas (ME-27) que entrega el servidor.
 */
export function ObjectiveDetail({ id, onClose, onChanged }: { id: string; onClose: () => void; onChanged: () => void }) {
  const { t, locale } = useT()
  const [goal, setGoal] = useState<Objective | null>(null)
  const [history, setHistory] = useState<CheckIn[]>([])
  const [error, setError] = useState<string | null>(null)
  const [kr, setKr] = useState<string>('')
  const [value, setValue] = useState('')
  const [milestones, setMilestones] = useState<boolean[]>([])
  const [confidence, setConfidence] = useState<'low' | 'medium' | 'high'>('medium')
  const [comment, setComment] = useState('')
  const [evidence, setEvidence] = useState('')

  const fail = (e: unknown) => setError(e instanceof Error ? e.message : t('okr.error'))

  const load = useCallback(async () => {
    try {
      const g = (await api.get<{ data: Objective }>(`/objectives/${id}`)).data
      setGoal(g)
      setHistory((await api.get<{ data: CheckIn[] }>(`/objectives/${id}/check-ins`)).data)
      setError(null)
    } catch (e) {
      setError(e instanceof Error ? e.message : t('okr.error'))
    }
  }, [id, t])

  useEffect(() => { void load() }, [load])

  const selected: KeyResult | undefined = goal?.key_results.find((k) => k.id === kr)
  useEffect(() => { setMilestones(selected?.milestones?.map((m) => m.done) ?? []) }, [selected])

  const checkIn = async () => {
    if (!selected) return
    try {
      const body: Record<string, unknown> = { key_result_id: selected.id, confidence, comment: comment || undefined, evidence_url: evidence || undefined }
      if (selected.metric_kind === 'milestone') body.milestones = (selected.milestones ?? []).map((m, i) => ({ title: m.title, done: milestones[i] ?? false }))
      else body.value = value
      await api.post(`/objectives/${id}/check-ins`, body)
      setValue(''); setComment(''); setEvidence('')
      await load(); onChanged()
    } catch (e) { fail(e) }
  }

  const act = async (action: string) => {
    try {
      const body: Record<string, unknown> = {}
      if (NEEDS_REASON.has(action)) {
        const label = t(`okr.prompt_${action.replace(/-/g, '_')}`)
        const results = action === 'change-target' ? (goal?.key_results ?? []).filter((k) => k.metric_kind !== 'milestone') : []
        const v = await ask({ title: action === 'change-target' ? t('okr.action_change_target') : label, fields: [
          { name: 'text', label, type: 'textarea' },
          ...(action === 'change-target' ? [
            { name: 'kr' as const, label: t('okr.key_result'), type: 'select' as const, options: results.map((k) => ({ value: k.id, label: k.title })) },
            { name: 'target' as const, label: t('okr.new_target'), type: 'number' as const },
          ] : []),
        ] })
        if (!v) return
        const text = v.text
        if (action === 'mark-at-risk') body.comment = text
        else body.reason = text
        if (action === 'change-target') {
          body.key_results = [{ id: v.kr, target_value: v.target }]
        }
      }
      await api.post(`/objectives/${id}/${action}`, body)
      await load(); onChanged()
    } catch (e) { fail(e) }
  }

  const krText = (k: KeyResult) => k.metric_kind === 'milestone'
    ? t('okr.milestones_done', { done: (k.milestones ?? []).filter((m) => m.done).length, total: (k.milestones ?? []).length })
    : `${k.current_value !== null ? formatNumber(locale, k.current_value) : '—'} / ${k.target_value !== null ? formatNumber(locale, k.target_value) : '—'}${k.unit ? ` ${k.unit}` : ''}`

  return (
    <SidePanel title={goal?.title ?? t('okr.detail')} onClose={onClose} closeLabel={t('common.close')} wide>
      {error && <Notice tone="error">{error}</Notice>}
      {goal && (
        <div style={{ display: 'grid', gap: 16 }}>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
            <StatusBadge tone={OBJECTIVE_TONE[goal.status]}>{t(`okr.status_${goal.status}`)}</StatusBadge>
            {goal.stale && <StatusBadge tone="wa">{t('okr.stale')}</StatusBadge>}
            <span className="sub2">{t(`okr.level_${goal.level}`)}{goal.owner_name ? ` · ${goal.owner_name}` : ''}{goal.org_unit_name ? ` · ${goal.org_unit_name}` : ''}</span>
          </div>
          {goal.return_reason && goal.status === 'draft' && <Notice tone="warn">{t('okr.returned', { reason: goal.return_reason })}</Notice>}
          <div>
            <p className="portal-big"><b>{formatNumber(locale, goal.progress_pct)} %</b><span>{t('okr.progress')}</span></p>
            <ProgressBar pct={goal.progress_pct} label={t('okr.progress')} />
          </div>
          <dl className="ficha">
            <dt>{t('okr.parent')}</dt><dd>{goal.parent_title ?? t('okr.unaligned')}</dd>
            <dt>{t('okr.weight')}</dt><dd>{goal.weight !== null ? `${formatNumber(locale, goal.weight)} %` : '—'}</dd>
            <dt>{t('okr.due_on')}</dt><dd>{formatDate(locale, goal.due_on)}</dd>
            <dt>{t('okr.last_checkin')}</dt><dd>{goal.last_checkin_on ? formatDate(locale, goal.last_checkin_on) : '—'}</dd>
            {goal.final_score !== null && <><dt>{t('okr.final_score')}</dt><dd>{formatNumber(locale, goal.final_score)}</dd></>}
          </dl>
          <section>
            <h3>{t('okr.key_results')}</h3>
            <ul className="portal-list">
              {goal.key_results.map((k) => (
                <li key={k.id}>
                  <b>{k.title}</b>
                  <span className="sub2">{krText(k)} · {formatNumber(locale, k.progress_pct)} %</span>
                  <ProgressBar pct={k.progress_pct} label={k.title} />
                </li>
              ))}
            </ul>
          </section>
          {goal.allowed_actions.includes('check-in') && (
            <section className="card" style={{ padding: 12, display: 'grid', gap: 8 }}>
              <h3>{t('okr.check_in')}</h3>
              <label className="form-label" htmlFor="okr-kr">{t('okr.key_result')}</label>
              <select id="okr-kr" className="form-control" value={kr} onChange={(e) => setKr(e.target.value)}>
                <option value="">{t('okr.choose')}</option>
                {goal.key_results.map((k) => <option key={k.id} value={k.id}>{k.title}</option>)}
              </select>
              {selected?.metric_kind === 'milestone' ? (
                <fieldset><legend className="form-label">{t('okr.milestones')}</legend>
                  {(selected.milestones ?? []).map((m, i) => (
                    <label key={`${m.title}-${i}`} style={{ display: 'flex', gap: 6 }}>
                      <input type="checkbox" checked={milestones[i] ?? false} onChange={(e) => setMilestones((cur) => cur.map((v, j) => (j === i ? e.target.checked : v)))} />{m.title}
                    </label>
                  ))}
                </fieldset>
              ) : selected && (
                <><label className="form-label" htmlFor="okr-val">{t('okr.current_value')}</label>
                  <input id="okr-val" inputMode="decimal" className="form-control" value={value} onChange={(e) => setValue(e.target.value)} /></>
              )}
              <label className="form-label" htmlFor="okr-conf">{t('okr.confidence')}</label>
              <select id="okr-conf" className="form-control" value={confidence} onChange={(e) => setConfidence(e.target.value as 'low' | 'medium' | 'high')}>
                {(['high', 'medium', 'low'] as const).map((c) => <option key={c} value={c}>{t(`okr.confidence_${c}`)}</option>)}
              </select>
              <label className="form-label" htmlFor="okr-com">{t('okr.comment')}</label>
              <textarea id="okr-com" className="form-control" rows={2} value={comment} onChange={(e) => setComment(e.target.value)} />
              <label className="form-label" htmlFor="okr-ev">{t('okr.evidence_url')}</label>
              <input id="okr-ev" type="url" className="form-control" value={evidence} onChange={(e) => setEvidence(e.target.value)} />
              <div><button type="button" className="btn btn-primary" disabled={!selected} onClick={() => void checkIn()}>{t('okr.save_check_in')}</button></div>
            </section>
          )}
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            {goal.allowed_actions.filter((a) => a !== 'check-in').map((a) => (
              <button key={a} type="button" className="btn btn-sec btn-sm" onClick={() => void act(a)}>{t(`okr.action_${a.replace(/-/g, '_')}`)}</button>
            ))}
          </div>
          <section>
            <h3>{t('okr.history')}</h3>
            {history.length === 0 ? <p className="text-secondary">{t('okr.no_history')}</p> : (
              <ul className="portal-list">
                {history.map((h) => (
                  <li key={h.id}>
                    <b>{formatDate(locale, h.checked_on)} · {h.key_result_title ?? ''}</b>
                    <span className="sub2">
                      {h.value !== null ? formatNumber(locale, h.value) : ''}{h.progress_pct !== null ? ` (${formatNumber(locale, h.progress_pct)} %)` : ''}
                      {h.confidence ? ` · ${t(`okr.confidence_${h.confidence}`)}` : ''}{h.author_name ? ` · ${h.author_name}` : ''}
                    </span>
                    {h.comment && <span className="sub2">{h.comment}</span>}
                    {h.evidence_url && <a href={h.evidence_url} target="_blank" rel="noreferrer">{t('okr.evidence')}</a>}
                  </li>
                ))}
              </ul>
            )}
          </section>
        </div>
      )}
    </SidePanel>
  )
}
