'use client'

import { ExternalAssessmentsPanel } from '@/modules/integrations/ExternalAssessmentsPanel'
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Kanban, type KanbanCard } from '@/ui/components/Kanban'
import { Notice } from '@/ui/components/Notice'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'

type Money = { amount: string; currency: string }
type Stage = { id: string; name: string; kind: string; sla_days: number | null }
type Card = { application_id: string; candidate_id: string; name: string; status: string; source: string | null; flagged_for_review: boolean; is_internal: boolean; days_in_stage: number; overdue: boolean; allowed_actions: string[] }
type Board = { columns: Array<{ stage: Stage; cards: Card[] }>; closed: { rejected: number; withdrawn: number; hired: number }; rejection_reasons: Array<{ code: string; label: string }> }
type Candidate = {
  id: string; full_name: string; email: string | null; phone: string | null; location: string | null; source: string; summary: string | null
  skills: string[]; tags: string[]; talent_pool_opt_in: boolean; retention_until: string | null; anonymized: boolean; has_accommodation_request: boolean
  salary_expectation?: Money; accommodation_needs?: string | null
  applications?: Array<{ id: string; requisition_title: string; status: string; stage: string | null; flagged_for_review: boolean }>
  notes?: Array<{ id: string; body: string; is_private: boolean; author_name: string | null; created_at: string | null }>
  activity?: Array<{ id: string; requisition_code: string; from_stage: string | null; to_stage: string | null; note: string | null; by: string | null; occurred_at: string | null }>
}
type Indicator = { code: string; value: string | null; unit: string; currency?: string; sample: number; definition: string }
type Metrics = { indicators: Indicator[]; funnel: Array<{ stage_kind: string; applications: number; conversion_pct: string | null }>; funnel_definition: string; sources: Array<{ source: string; applications: number; hires: number }>; sources_definition: string }

const errText = (e: unknown, fallback: string) => (e instanceof Error ? e.message : fallback)

/**
 * ATS-5 · Tablero de la vacante: columnas por etapa de su plantilla; arrastrar (o el menú accesible) llama a la acción
 * real «mover de etapa» y la API la valida. Descartar pide un motivo del catálogo.
 */
export function BoardTab({ requisitionId, onOpenCandidate }: { requisitionId: string | null; onOpenCandidate: (id: string) => void }) {
  const { t } = useT()
  const { can } = useSession()
  const [board, setBoard] = useState<Board | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [rejecting, setRejecting] = useState<Card | null>(null)
  const [reason, setReason] = useState('')
  const [message, setMessage] = useState('')

  const load = useCallback(async () => {
    if (!requisitionId) return
    try {
      setBoard((await api.get<{ data: Board }>(`/job-requisitions/${requisitionId}/board`)).data)
      setError(null)
    } catch (e) { setError(errText(e, t('ats.error'))) }
  }, [requisitionId, t])

  useEffect(() => { void load() }, [load])

  if (!requisitionId) return <EmptyState title={t('ats.board_pick_title')} text={t('ats.board_pick_text')} />
  if (!board) return error ? <Notice tone="error">{error}</Notice> : null

  const cards: KanbanCard[] = board.columns.flatMap((c) => c.cards.map((card) => ({
    id: card.application_id, column: c.stage.id, title: card.name,
    meta: <span className="sub2">{[t(`ats.source_${card.source ?? 'manual'}`), t('ats.days_in_stage', { days: card.days_in_stage }), card.flagged_for_review ? t('ats.flagged') : null, card.overdue ? t('ats.overdue') : null, card.is_internal ? t('ats.internal') : null].filter(Boolean).join(' · ')}</span>,
  })))
  const byId = new Map(board.columns.flatMap((c) => c.cards.map((card) => [card.application_id, card] as const)))
  const stageKind = new Map(board.columns.map((c) => [c.stage.id, c.stage.kind] as const))

  const act = async (card: Card, action: string, body: Record<string, unknown> = {}) => {
    try {
      await api.post(`/applications/${card.application_id}/${action}`, body)
      setError(null)
      await load()
    } catch (e) { setError(errText(e, t('ats.error'))) }
  }

  return (
    <div style={{ display: 'grid', gridTemplateColumns: 'minmax(0, 1fr)', gap: 12 }}>
      {error && <Notice tone="error">{error}</Notice>}
      <p className="sub2">{t('ats.board_closed', { rejected: board.closed.rejected, withdrawn: board.closed.withdrawn, hired: board.closed.hired })}</p>
      <Kanban columns={board.columns.map((c) => ({ id: c.stage.id, title: c.stage.name }))} cards={cards}
        canMove={(card, to) => can('recruiting.applications.move_stage') && !['new', 'offer', 'hired'].includes(stageKind.get(to) ?? '') && (byId.get(card.id)?.status ?? '') === 'active'}
        onMove={async (card, to) => {
          await api.post(`/applications/${card.id}/move-stage`, { stage_id: to })
          await load()
          return t('ats.moved')
        }}
        labels={{ moveTo: t('ats.move_to'), moving: t('ats.moving') }} emptyText={t('ats.column_empty')} />
      <div className="tabla-wrap">
        <table className="table">
          <thead><tr><th>{t('ats.col_candidate')}</th><th>{t('ats.col_stage')}</th><th /></tr></thead>
          <tbody>
            {board.columns.flatMap((c) => c.cards.map((card) => (
              <tr key={card.application_id}>
                <td><button type="button" className="btn btn-ter btn-sm" onClick={() => onOpenCandidate(card.candidate_id)}>{card.name}</button></td>
                <td>{c.stage.name}</td>
                <td>
                  {card.allowed_actions.includes('start-review') && can('recruiting.applications.move_stage') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(card, 'start-review')}>{t('ats.action_start-review')}</button>}
                  {card.allowed_actions.includes('reject') && can('recruiting.applications.reject') && <button type="button" className="btn btn-ter btn-sm" onClick={() => { setRejecting(card); setReason(''); setMessage('') }}>{t('ats.action_reject')}</button>}
                </td>
              </tr>
            )))}
          </tbody>
        </table>
      </div>
      {rejecting && (
        <SidePanel title={t('ats.reject_title', { name: rejecting.name })} onClose={() => setRejecting(null)} closeLabel={t('ats.close')}
          footer={<button type="button" className="btn btn-primary" disabled={!reason} onClick={() => { void act(rejecting, 'reject', { reason_code: reason, message: message || undefined }); setRejecting(null) }}>{t('ats.action_reject')}</button>}>
          <label className="form-label" htmlFor="ats-reason">{t('ats.reject_reason')}</label>
          <select id="ats-reason" className="form-control" value={reason} onChange={(e) => setReason(e.target.value)}>
            <option value="">{t('ats.choose')}</option>
            {board.rejection_reasons.map((r) => <option key={r.code} value={r.code}>{r.label}</option>)}
          </select>
          <label className="form-label" htmlFor="ats-msg">{t('ats.reject_message')}</label>
          <textarea id="ats-msg" className="form-control" rows={4} value={message} onChange={(e) => setMessage(e.target.value)} />
          <p className="sub2">{t('ats.reject_message_hint')}</p>
        </SidePanel>
      )}
    </div>
  )
}

/** ATS-6 · Ficha del candidato con notas internas (la privada solo la ve su autor). */
export function CandidatePanel({ id, onClose }: { id: string; onClose: () => void }) {
  const { t, locale } = useT()
  const [c, setC] = useState<Candidate | null>(null)
  const [note, setNote] = useState('')
  const [priv, setPriv] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(async () => {
    try { setC((await api.get<{ data: Candidate }>(`/candidates/${id}`)).data) } catch (e) { setError(errText(e, t('ats.error'))) }
  }, [id, t])
  useEffect(() => { void load() }, [load])

  const addNote = async () => {
    try {
      setC((await api.post<{ data: Candidate }>(`/candidates/${id}/notes`, { body: note, is_private: priv })).data)
      setNote('')
    } catch (e) { setError(errText(e, t('ats.error'))) }
  }

  return (
    <SidePanel title={c?.full_name ?? t('ats.candidate')} onClose={onClose} closeLabel={t('ats.close')} wide>
      {error && <Notice tone="error">{error}</Notice>}
      {c && (
        <div style={{ display: 'grid', gap: 12 }}>
          <p className="sub2">{[c.email, c.phone, c.location, t(`ats.source_${c.source}`)].filter(Boolean).join(' · ')}</p>
          {c.salary_expectation && <p>{t('ats.salary_expectation', { amount: `${c.salary_expectation.currency} ${formatNumber(locale, c.salary_expectation.amount)}` })}</p>}
          {c.has_accommodation_request && <Notice tone="info">{c.accommodation_needs ?? t('ats.accommodation_requested')}</Notice>}
          {c.summary && <p>{c.summary}</p>}
          {c.skills.length > 0 && <p className="sub2">{t('ats.skills')}: {c.skills.join(', ')}</p>}
          <p className="sub2">{c.talent_pool_opt_in ? t('ats.in_talent_pool', { date: c.retention_until ? formatDate(locale, c.retention_until) : '—' }) : t('ats.not_in_talent_pool')}</p>
          <h3>{t('ats.applications')}</h3>
          <ul>{(c.applications ?? []).map((a) => <li key={a.id}>{a.requisition_title} · {a.stage ?? '—'} · {t(`ats.app_status_${a.status}`)}{a.flagged_for_review ? ` · ${t('ats.flagged')}` : ''}</li>)}</ul>
          <h3>{t('ats.notes')}</h3>
          <ul>{(c.notes ?? []).map((n) => <li key={n.id}>{n.body} <span className="sub2">· {n.author_name ?? ''}{n.is_private ? ` · ${t('ats.private')}` : ''}</span></li>)}</ul>
          <label className="form-label" htmlFor="ats-note">{t('ats.add_note')}</label>
          <textarea id="ats-note" className="form-control" rows={3} value={note} onChange={(e) => setNote(e.target.value)} />
          <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}><input type="checkbox" checked={priv} onChange={(e) => setPriv(e.target.checked)} />{t('ats.private_note')}</label>
          <div><button type="button" className="btn btn-secondary btn-sm" disabled={!note.trim()} onClick={() => void addNote()}>{t('ats.save_note')}</button></div>
          <ExternalAssessmentsPanel candidateId={id} />
          <h3>{t('ats.activity')}</h3>
          <ul>{(c.activity ?? []).map((e) => <li key={e.id} className="sub2">{e.occurred_at ? formatDate(locale, e.occurred_at) : ''} · {e.requisition_code} · {[e.from_stage, e.to_stage].filter(Boolean).join(' → ')} {e.note ? `· ${e.note}` : ''} {e.by ? `· ${e.by}` : ''}</li>)}</ul>
        </div>
      )}
    </SidePanel>
  )
}

/** ATS-6 · ATS-7 · Candidatos y base de talento (texto completo sobre el CV; solo quienes aceptaron y dentro de plazo). */
export function TalentTab({ requisitionId, onOpenCandidate }: { requisitionId: string | null; onOpenCandidate: (id: string) => void }) {
  const { t } = useT()
  const { can } = useSession()
  const [q, setQ] = useState('')
  const [onlyBase, setOnlyBase] = useState(true)
  const [rows, setRows] = useState<Candidate[]>([])
  const [error, setError] = useState<string | null>(null)
  const [info, setInfo] = useState<string | null>(null)

  const search = useCallback(async () => {
    try {
      const path = onlyBase ? `/talent-search?q=${encodeURIComponent(q)}` : `/candidates?q=${encodeURIComponent(q)}`
      setRows((await api.get<{ data: Candidate[] }>(path)).data)
      setError(null)
    } catch (e) { setError(errText(e, t('ats.error'))) }
  }, [q, onlyBase, t])
  useEffect(() => { void search() }, [search])

  const addToRequisition = async (c: Candidate) => {
    if (!requisitionId) return
    try {
      await api.post('/applications', { candidate_id: c.id, requisition_id: requisitionId })
      setInfo(t('ats.added_to_requisition', { name: c.full_name }))
    } catch (e) { setError(errText(e, t('ats.error'))) }
  }

  return (
    <div style={{ display: 'grid', gap: 12 }}>
      {error && <Notice tone="error">{error}</Notice>}
      {info && <Notice tone="ok">{info}</Notice>}
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
        <label className="sr-only" htmlFor="ats-q">{t('ats.search')}</label>
        <input id="ats-q" className="form-control" style={{ maxWidth: 320 }} placeholder={t('ats.search_placeholder')} value={q} onChange={(e) => setQ(e.target.value)} />
        {can('recruiting.talent_pools.view') && <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}><input type="checkbox" checked={onlyBase} onChange={(e) => setOnlyBase(e.target.checked)} />{t('ats.only_talent_base')}</label>}
      </div>
      {rows.length === 0 ? <EmptyState title={t('ats.no_candidates_title')} text={t('ats.no_candidates_text')} /> : (
        <div className="tabla-wrap">
          <table className="table">
            <thead><tr><th>{t('ats.col_candidate')}</th><th>{t('ats.skills')}</th><th>{t('ats.tags')}</th><th /></tr></thead>
            <tbody>
              {rows.map((c) => (
                <tr key={c.id}>
                  <td><button type="button" className="btn btn-ter btn-sm" onClick={() => onOpenCandidate(c.id)}>{c.full_name}</button><div className="sub2">{c.location ?? ''}</div></td>
                  <td>{c.skills.join(', ')}</td>
                  <td>{c.tags.join(', ')}</td>
                  <td>{requisitionId && can('recruiting.applications.create') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void addToRequisition(c)}>{t('ats.add_to_requisition')}</button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}

/** ATS-9 · Indicadores desde los movimientos reales del tablero; cada uno muestra su definición. */
export function MetricsTab({ requisitionId }: { requisitionId: string | null }) {
  const { t, locale } = useT()
  const [m, setM] = useState<Metrics | null>(null)
  const [error, setError] = useState<string | null>(null)
  useEffect(() => {
    void api.get<{ data: Metrics }>(`/recruiting-metrics${requisitionId ? `?requisition_id=${requisitionId}` : ''}`)
      .then((r) => { setM(r.data); setError(null) }).catch((e: unknown) => setError(errText(e, t('ats.error'))))
  }, [requisitionId, t])
  if (error) return <Notice tone="error">{error}</Notice>
  if (!m) return null
  const value = (i: Indicator) => i.value === null ? '—' : i.unit === 'money' ? `${i.currency ?? ''} ${formatNumber(locale, i.value)}` : i.unit === 'days' ? t('ats.days', { days: formatNumber(locale, i.value) }) : formatNumber(locale, i.value)

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <div style={{ display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))' }}>
        {m.indicators.map((i) => (
          <section key={i.code} className="card" style={{ padding: 12 }}>
            <h3>{t(`ats.metric_${i.code}`)}</h3>
            <p style={{ fontSize: '1.5rem' }}>{value(i)}</p>
            <p className="sub2">{i.definition}</p>
          </section>
        ))}
      </div>
      <section>
        <h3>{t('ats.funnel')}</h3>
        <p className="sub2">{m.funnel_definition}</p>
        <table className="table"><tbody>{m.funnel.map((f) => <tr key={f.stage_kind}><td>{t(`ats.kind_${f.stage_kind}`)}</td><td>{f.applications}</td><td>{f.conversion_pct === null ? '—' : `${formatNumber(locale, f.conversion_pct)} %`}</td></tr>)}</tbody></table>
      </section>
      <section>
        <h3>{t('ats.sources')}</h3>
        <p className="sub2">{m.sources_definition}</p>
        <table className="table"><tbody>{m.sources.map((s) => <tr key={s.source}><td>{t(`ats.source_${s.source}`)}</td><td>{s.applications}</td><td>{t('ats.hires_n', { n: s.hires })}</td></tr>)}</tbody></table>
      </section>
    </div>
  )
}
