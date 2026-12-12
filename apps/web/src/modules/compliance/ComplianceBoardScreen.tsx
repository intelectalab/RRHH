'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { searchActiveUsers } from '@/modules/identity/peopleSearch'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { useToast } from '@/ui/components/Toast'
import { OBLIGATION_TONE, type BoardEntity, type Indicator, type Obligation } from './types'

type Gaps = { life: Array<{ person_name: string }>; sctr_health: Array<{ person_name: string }>; sctr_pension: Array<{ person_name: string }> }

/**
 * Cumplimiento → Tablero (CUM-1 a CUM-5): semáforo por empresa con la explicación de cada estado, responsables,
 * fechas, evidencias, pólizas Vida Ley y SCTR e indicadores agregados. El servidor calcula todo; aquí solo se muestra.
 */
export function ComplianceBoardScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [board, setBoard] = useState<BoardEntity[]>([])
  const [indicators, setIndicators] = useState<Indicator[]>([])
  const [open, setOpen] = useState<Obligation | null>(null)
  const [gaps, setGaps] = useState<Gaps | null>(null)
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('cum.error')), [t])

  const load = useCallback(async () => {
    try {
      setBoard((await api.get<{ data: BoardEntity[] }>('/compliance/board')).data)
      setIndicators((await api.get<{ data: Indicator[] }>('/compliance/indicators')).data)
    } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])

  useEffect(() => {
    const id = typeof window === 'undefined' ? null : new URLSearchParams(window.location.search).get('obligacion')
    if (id) void api.get<{ data: Obligation }>(`/compliance/obligations/${id}`).then((r) => setOpen(r.data)).catch(onError)
  }, [onError])

  const evaluate = async () => {
    try { await api.post('/compliance/evaluations', {}); toast(t('cum.evaluated')); await load() } catch (e) { onError(e) }
  }
  const showGaps = async (entity: string) => {
    try { setGaps((await api.get<{ data: Gaps }>(`/legal-entities/${entity}/insurance-gaps`)).data) } catch (e) { onError(e) }
  }
  const openObligation = async (id: string) => {
    try { setOpen((await api.get<{ data: Obligation }>(`/compliance/obligations/${id}`)).data) } catch (e) { onError(e) }
  }

  return (
    <>
      <PageHeader title={t('cum.title')} sub={t('cum.sub')}
        actions={can('compliance.obligations.reevaluate') ? <button type="button" className="btn btn-primary" onClick={() => void evaluate()}>{t('cum.evaluate')}</button> : undefined} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {board.length === 0 && <EmptyState title={t('cum.empty_title')} text={t('cum.empty_text')} />}
        {board.map((e) => (
          <section key={e.legal_entity_id} className="card" style={{ padding: 16, marginBottom: 16 }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
              <h2>{e.legal_entity_name}</h2>
              <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                <StatusBadge tone={OBLIGATION_TONE[e.status]}>{t(`cum.status_${e.status}`)}</StatusBadge>
                <button type="button" className="btn btn-tertiary" onClick={() => void showGaps(e.legal_entity_id)}>{t('cum.insurance_gaps')}</button>
              </div>
            </div>
            <table className="table table-sm">
              <thead><tr><th>{t('cum.obligation')}</th><th>{t('cum.status')}</th><th>{t('cum.explanation')}</th><th>{t('cum.responsible')}</th><th>{t('cum.due_on')}</th></tr></thead>
              <tbody>
                {e.obligations.map((o) => (
                  <tr key={o.id}>
                    <td><button type="button" className="btn btn-tertiary" onClick={() => void openObligation(o.id)}>{o.name}</button></td>
                    <td><StatusBadge tone={OBLIGATION_TONE[o.status]}>{t(`cum.status_${o.status}`)}</StatusBadge></td>
                    <td>{o.status_explanation}{o.missing_data.length > 0 && <div className="muted">{o.missing_data.join(' · ')}</div>}</td>
                    <td>{o.responsible_name ?? '—'}</td>
                    <td>{o.due_on ?? '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </section>
        ))}
        {gaps && (
          <section className="card" style={{ padding: 16, marginBottom: 16 }}>
            <h2>{t('cum.insurance_gaps')}</h2>
            <p>{t('cum.gaps_life', { count: String(gaps.life.length) })}: {gaps.life.map((g) => g.person_name).join(', ') || '—'}</p>
            <p>{t('cum.gaps_sctr_health', { count: String(gaps.sctr_health.length) })}: {gaps.sctr_health.map((g) => g.person_name).join(', ') || '—'}</p>
            <p>{t('cum.gaps_sctr_pension', { count: String(gaps.sctr_pension.length) })}: {gaps.sctr_pension.map((g) => g.person_name).join(', ') || '—'}</p>
          </section>
        )}
        {indicators.length > 0 && (
          <section className="card" style={{ padding: 16 }}>
            <h2>{t('cum.indicators')}</h2>
            <table className="table table-sm">
              <thead><tr><th>{t('cum.indicator')}</th><th>{t('cum.site')}</th><th>{t('cum.period')}</th><th>{t('cum.value')}</th><th>{t('cum.threshold')}</th></tr></thead>
              <tbody>{indicators.map((i) => (
                <tr key={`${i.indicator_code}-${i.site_name ?? ''}-${i.period_code}`}><td>{t(`cum.ind_${i.indicator_code}`)}</td><td>{i.site_name ?? '—'}</td><td>{i.period_code}</td><td>{i.value}</td><td>{i.threshold ?? t('cum.to_validate')}</td></tr>
              ))}</tbody>
            </table>
          </section>
        )}
        {open && <ObligationPanel obligation={open} onClose={() => setOpen(null)} onSaved={async (o) => { setOpen(o); toast(t('cum.saved')); await load() }} onError={onError} />}
        {toastNode}
      </main>
    </>
  )
}

function ObligationPanel({ obligation, onClose, onSaved, onError }: { obligation: Obligation; onClose: () => void; onSaved: (o: Obligation) => Promise<void>; onError: (e: unknown) => void }) {
  const { t } = useT()
  const { can } = useSession()
  const [person, setPerson] = useState<Person | null>(obligation.responsible_user_id ? { id: obligation.responsible_user_id, name: obligation.responsible_name ?? '' } : null)
  const [due, setDue] = useState(obligation.due_on ?? '')
  const [ev, setEv] = useState({ description: '', valid_from: '', valid_until: '' })
  const [file, setFile] = useState<File | null>(null)

  const save = async () => {
    try {
      const r = await api.request<{ data: Obligation }>(`/compliance/obligations/${obligation.id}`, 'PATCH', { responsible_user_id: person?.id ?? null, due_on: due || null })
      await onSaved(r.data)
    } catch (e) { onError(e) }
  }
  const attach = async () => {
    try {
      const form = new FormData()
      form.append('description', ev.description)
      if (ev.valid_from) form.append('valid_from', ev.valid_from)
      if (ev.valid_until) form.append('valid_until', ev.valid_until)
      if (file) form.append('file', file)
      const r = await api.postForm<{ data: Obligation }>(`/compliance/obligations/${obligation.id}/attach-evidence`, form)
      setEv({ description: '', valid_from: '', valid_until: '' })
      setFile(null)
      await onSaved(r.data)
    } catch (e) { onError(e) }
  }
  const reevaluate = async () => {
    try { await onSaved((await api.post<{ data: Obligation }>(`/compliance/obligations/${obligation.id}/reevaluate`)).data) } catch (e) { onError(e) }
  }

  return (
    <section className="card" style={{ padding: 16, marginTop: 16, display: 'grid', gap: 12 }} aria-label={obligation.name}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 8 }}>
        <h2>{obligation.name}</h2>
        <button type="button" className="btn btn-tertiary" onClick={onClose}>{t('cum.close')}</button>
      </div>
      <p><StatusBadge tone={OBLIGATION_TONE[obligation.status]}>{t(`cum.status_${obligation.status}`)}</StatusBadge> {obligation.status_explanation}</p>
      {obligation.legal_basis && <p className="muted">{t('cum.legal_basis')}: {obligation.legal_basis}</p>}
      {obligation.applicability_explanation && <p className="muted">{obligation.applicability_explanation}</p>}
      {obligation.evidence_hint && <Notice tone="info">{obligation.evidence_hint}</Notice>}
      {can('compliance.obligations.update') && (
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <PersonPicker label={t('cum.responsible')} value={person} onChange={setPerson} search={searchActiveUsers} />
          <div><label className="form-label" htmlFor="cum-due">{t('cum.due_on')}</label>
            <input id="cum-due" type="date" className="form-control" value={due} onChange={(e) => setDue(e.target.value)} /></div>
          <button type="button" className="btn btn-primary" onClick={() => void save()}>{t('cum.save')}</button>
          {can('compliance.obligations.reevaluate') && <button type="button" className="btn btn-tertiary" onClick={() => void reevaluate()}>{t('cum.reevaluate')}</button>}
        </div>
      )}
      <h3>{t('cum.evidences')}</h3>
      {(obligation.evidences ?? []).length === 0 ? <p className="muted">{t('cum.no_evidence')}</p> : (
        <ul>{(obligation.evidences ?? []).map((v) => <li key={v.id}>{v.description} · {v.valid_until ? t('cum.valid_until', { date: v.valid_until }) : t('cum.no_expiry')}{v.expired && ` · ${t('cum.expired')}`}</li>)}</ul>
      )}
      {can('compliance.obligations.attach_evidence') && (
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <div><label className="form-label" htmlFor="cum-ev-desc">{t('cum.evidence_description')}</label>
            <input id="cum-ev-desc" className="form-control" value={ev.description} onChange={(e) => setEv({ ...ev, description: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="cum-ev-from">{t('cum.valid_from')}</label>
            <input id="cum-ev-from" type="date" className="form-control" value={ev.valid_from} onChange={(e) => setEv({ ...ev, valid_from: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="cum-ev-until">{t('cum.valid_until_label')}</label>
            <input id="cum-ev-until" type="date" className="form-control" value={ev.valid_until} onChange={(e) => setEv({ ...ev, valid_until: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="cum-ev-file">{t('cum.file')}</label>
            <input id="cum-ev-file" type="file" className="form-control" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></div>
          <button type="button" className="btn btn-primary" disabled={ev.description.trim() === ''} onClick={() => void attach()}>{t('cum.attach')}</button>
        </div>
      )}
    </section>
  )
}
