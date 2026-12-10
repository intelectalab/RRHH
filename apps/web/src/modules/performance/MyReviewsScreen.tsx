'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { ReviewFormFields } from './ReviewFormFields'
import { REVIEW_TONE, answersPayload, upsertAnswer, type Answer, type MyReviews, type Network, type PeriodFeedback, type Results, type Review } from './performance'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type Option = { id: string; person_name?: string | null; employee_code?: string }

/**
 * Portal → Mis evaluaciones (DES-3, DES-4, DES-6). Las evaluaciones que me tocan responder (guardar avance y enviar),
 * las propuestas de pares que debo aprobar como jefe, y mis propias participaciones: red de evaluadores, propuesta de
 * pares en 360° y resultados publicados con acuse. El puntaje y la explicación vienen calculados de la API.
 */
export function MyReviewsScreen() {
  const { t, locale } = useT()
  const { toast, node } = useToast()
  const [data, setData] = useState<MyReviews | null>(null)
  const [open, setOpen] = useState<string | null>(null)
  const [participation, setParticipation] = useState<string | null>(null)
  const fail = useFail(toast)

  const load = useCallback(async () => {
    try { setData((await api.get<{ data: MyReviews }>('/me/reviews')).data) } catch { setData({ reviews: [], participations: [], nominations: [] }) }
  }, [])
  useEffect(() => { void load() }, [load])
  useEffect(() => {
    const q = new URLSearchParams(window.location.search).get('review')
    if (q) setOpen(q)
  }, [])

  const decide = async (id: string, action: 'approve' | 'reject') => {
    const body: Record<string, unknown> = {}
    if (action === 'reject') {
      const reason = window.prompt(t('des.reason_prompt')) ?? ''
      if (reason.trim() === '') return
      body.reason = reason
    }
    try { await api.post(`/reviews/${id}/${action}-nomination`, body); toast(t('des.done')); await load() } catch (e) { fail(e) }
  }

  return (
    <>
      <PageHeader title={t('des.my_title')} sub={t('des.my_sub')} />
      <main className="main" id="contenido" tabIndex={-1} style={{ display: 'grid', gap: 16 }}>
        {data === null ? <span className="esq" style={{ width: 240 }} /> : (<>
          {open && <ReviewEditor id={open} toast={toast} onClose={() => { setOpen(null); void load() }} />}
          <section className="card">
            <h2 className="h6" style={{ padding: '12px 16px 0' }}>{t('des.to_answer')}</h2>
            {data.reviews.length === 0 ? <EmptyState title={t('des.nothing_to_answer_title')} text={t('des.nothing_to_answer_text')} /> : (
              <table className="table">
                <thead><tr><th scope="col">{t('des.col_person')}</th><th scope="col">{t('des.relationship')}</th><th scope="col">{t('des.cycle')}</th><th scope="col">{t('des.due_on')}</th><th scope="col">{t('des.col_status')}</th><th scope="col" /></tr></thead>
                <tbody>{data.reviews.map((r) => (
                  <tr key={r.id}>
                    <td>{r.relationship === 'self' ? t('des.myself') : r.person_name}</td>
                    <td>{t(`des.rel_${r.relationship}`)}</td>
                    <td>{r.cycle_name}</td>
                    <td className="nowrap">{formatDate(locale, r.due_on)}{r.overdue && <div className="sub2">{t('des.overdue')}</div>}</td>
                    <td><span className={`st ${REVIEW_TONE[r.status]}`}>{t(`des.rstatus_${r.status}`)}</span></td>
                    <td><button type="button" className="btn btn-ter btn-sm" onClick={() => setOpen(r.id)}>{['pending', 'in_progress'].includes(r.status) ? t('des.answer') : t('des.open')}</button></td>
                  </tr>
                ))}</tbody>
              </table>
            )}
          </section>
          {data.nominations.length > 0 && (
            <section className="card">
              <h2 className="h6" style={{ padding: '12px 16px 0' }}>{t('des.nominations')}</h2>
              <table className="table">
                <thead><tr><th scope="col">{t('des.col_person')}</th><th scope="col">{t('des.proposed_reviewer')}</th><th scope="col">{t('des.cycle')}</th><th scope="col" /></tr></thead>
                <tbody>{data.nominations.map((n) => (
                  <tr key={n.id}>
                    <td>{n.person_name}</td>
                    <td>{n.reviewer_name}{n.note && <div className="sub2">{n.note}</div>}</td>
                    <td>{n.cycle_name}</td>
                    <td style={{ display: 'flex', gap: 4 }}>
                      <button type="button" className="btn btn-sec btn-sm" onClick={() => void decide(n.id, 'approve')}>{t('des.approve')}</button>
                      <button type="button" className="btn btn-ter btn-sm" onClick={() => void decide(n.id, 'reject')}>{t('des.reject')}</button>
                    </td>
                  </tr>
                ))}</tbody>
              </table>
            </section>
          )}
          <section className="card">
            <h2 className="h6" style={{ padding: '12px 16px 0' }}>{t('des.my_participations')}</h2>
            {data.participations.length === 0 ? <EmptyState title={t('des.no_participations_title')} text={t('des.no_participations_text')} /> : (
              <table className="table">
                <thead><tr><th scope="col">{t('des.cycle')}</th><th scope="col">{t('des.kind')}</th><th scope="col">{t('des.col_status')}</th><th scope="col" /></tr></thead>
                <tbody>{data.participations.map((p) => (
                  <tr key={p.id}>
                    <td>{p.cycle_name}</td>
                    <td>{t(`des.kind_${p.kind}`)}</td>
                    <td>{t(`des.status_${p.cycle_status}`)}{p.acknowledged && <div className="sub2">{t('des.acknowledged')}</div>}</td>
                    <td><button type="button" className="btn btn-ter btn-sm" onClick={() => setParticipation(participation === p.id ? null : p.id)}>
                      {p.results_available ? t('des.see_results') : t('des.see_reviewers')}</button></td>
                  </tr>
                ))}</tbody>
              </table>
            )}
          </section>
          {participation && (() => {
            const p = data.participations.find((x) => x.id === participation)
            if (!p) return null
            return p.results_available
              ? <MyResults id={p.id} acknowledged={p.acknowledged} toast={toast} onDone={() => void load()} />
              : <MyNetwork id={p.id} canNominate={p.can_nominate_peers} toast={toast} />
          })()}
        </>)}
      </main>
      {node}
    </>
  )
}

function useFail(toast: Toast) {
  const { t } = useT()
  return (e: unknown) => {
    const f = formErrors(e, t)
    toast(f.general ?? Object.values(f.fields)[0] ?? t('des.error'), 'error')
  }
}

function ReviewEditor({ id, toast, onClose }: { id: string; toast: Toast; onClose: () => void }) {
  const { t } = useT()
  const fail = useFail(toast)
  const [review, setReview] = useState<Review | null>(null)
  const [answers, setAnswers] = useState<Answer[]>([])
  const [comment, setComment] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    void api.get<{ data: Review }>(`/reviews/${id}`).then((r) => {
      setReview(r.data)
      setAnswers(r.data.answers ?? [])
      setComment(r.data.overall_comment ?? '')
    }).catch((e) => { fail(e); onClose() })
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id])

  if (!review) return <span className="esq" style={{ width: 240 }} />
  const editable = ['pending', 'in_progress'].includes(review.status) && review.allowed_actions.includes('submit')
  const save = async (submit: boolean) => {
    setBusy(true)
    try {
      const r = await api.request<{ data: Review }>(`/reviews/${id}`, 'PATCH', { answers: answersPayload(answers), overall_comment: comment || null })
      setReview(r.data)
      if (submit) {
        await api.post(`/reviews/${id}/submit`)
        toast(t('des.submitted'))
        onClose()
        return
      }
      toast(t('des.saved'))
    } catch (e) { fail(e) } finally { setBusy(false) }
  }

  return (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }}>
      <h2 className="h5">{review.relationship === 'self' ? t('des.self_review', { cycle: review.cycle_name }) : t('des.review_of', { person: review.person_name ?? '', cycle: review.cycle_name })}</h2>
      {review.reopen_reason && <Notice tone="warn">{t('des.reopened', { reason: review.reopen_reason })}</Notice>}
      {review.period_feedback && <PeriodFeedbackPanel period={review.period_feedback} />}
      {review.form && <ReviewFormFields form={review.form} answers={answers} onChange={(a) => setAnswers((cur) => upsertAnswer(cur, a))} disabled={!editable || busy} />}
      <div><label className="form-label" htmlFor="rv-comment">{t('des.overall_comment')}</label>
        <textarea id="rv-comment" className="form-control" rows={3} disabled={!editable || busy} value={comment} onChange={(e) => setComment(e.target.value)} /></div>
      {review.overall_score && <p className="sub2">{t('des.your_score', { score: review.overall_score })}</p>}
      <div style={{ display: 'flex', gap: 8 }}>
        {editable && <button type="button" className="btn btn-sec" disabled={busy} onClick={() => void save(false)}>{t('des.save_draft')}</button>}
        {editable && <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void save(true)}>{t('des.submit')}</button>}
        <button type="button" className="btn btn-ter" onClick={onClose}>{t('des.close')}</button>
      </div>
    </section>
  )
}

function MyNetwork({ id, canNominate, toast }: { id: string; canNominate: boolean; toast: Toast }) {
  const { t } = useT()
  const fail = useFail(toast)
  const [network, setNetwork] = useState<Network | null>(null)
  const [people, setPeople] = useState<Option[]>([])
  const [pick, setPick] = useState('')
  const [note, setNote] = useState('')

  const load = useCallback(async () => {
    try { setNetwork((await api.get<{ data: Network }>(`/review-cycle-participants/${id}/reviewers`)).data) } catch (e) { fail(e) }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id])
  useEffect(() => { void load() }, [load])
  useEffect(() => {
    if (canNominate) void api.get<{ data: Option[] }>('/employments?filter[status]=active&sort=person_name&per_page=100').then((r) => setPeople(r.data)).catch(() => setPeople([]))
  }, [canNominate])

  const propose = async () => {
    try {
      await api.post(`/review-cycle-participants/${id}/reviewers`, { employment_id: pick, relationship: 'peer', note: note || null })
      setPick(''); setNote('')
      toast(t('des.proposed'))
      await load()
    } catch (e) { fail(e) }
  }

  if (!network) return <span className="esq" style={{ width: 240 }} />
  return (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
      <h2 className="h6">{t('des.my_reviewers')}</h2>
      {network.warnings.map((w) => <Notice key={w.code} tone="warn">{w.message}</Notice>)}
      <ul>{network.reviewers.map((r) => (
        <li key={r.id}>{t(`des.rel_${r.relationship}`)}{r.reviewer_name && ` · ${r.reviewer_name}`} · {t(`des.rstatus_${r.status}`)}
          {r.nomination_status !== 'approved' && ` · ${t(`des.nstatus_${r.nomination_status}`)}`}</li>
      ))}</ul>
      {canNominate && people.length > 0 && (
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <div><label className="form-label" htmlFor="nw-peer">{t('des.propose_peer')}</label>
            <select id="nw-peer" className="form-control" value={pick} onChange={(e) => setPick(e.target.value)}>
              <option value="">{t('des.choose')}</option>
              {people.map((p) => <option key={p.id} value={p.id}>{p.person_name}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="nw-note">{t('des.note')}</label><input id="nw-note" className="form-control" value={note} onChange={(e) => setNote(e.target.value)} /></div>
          <button type="button" className="btn btn-sec" disabled={!pick} onClick={() => void propose()}>{t('des.propose')}</button>
        </div>
      )}
    </section>
  )
}

function MyResults({ id, acknowledged, toast, onDone }: { id: string; acknowledged: boolean; toast: Toast; onDone: () => void }) {
  const { t, locale } = useT()
  const fail = useFail(toast)
  const [results, setResults] = useState<Results | null>(null)
  const [comment, setComment] = useState('')

  const load = useCallback(async () => {
    try { setResults((await api.get<{ data: Results }>(`/review-cycle-participants/${id}/results`)).data) } catch (e) { fail(e) }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id])
  useEffect(() => { void load() }, [load])
  const acknowledge = async () => {
    try { await api.post(`/review-cycle-participants/${id}/acknowledge`, { comment: comment || null }); toast(t('des.acknowledged')); await load(); onDone() } catch (e) { fail(e) }
  }

  if (!results) return <span className="esq" style={{ width: 240 }} />
  return (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
      <ResultsView results={results} />
      {results.feedback_held_at && <p className="sub2">{t('des.feedback_on', { date: formatDate(locale, results.feedback_held_at) })}</p>}
      {!acknowledged && results.acknowledged_at === null && (
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <div style={{ flex: 1, minWidth: 240 }}><label className="form-label" htmlFor="ack-c">{t('des.ack_comment')}</label>
            <input id="ack-c" className="form-control" value={comment} onChange={(e) => setComment(e.target.value)} /></div>
          <button type="button" className="btn btn-primary" onClick={() => void acknowledge()}>{t('des.acknowledge')}</button>
        </div>
      )}
    </section>
  )
}

/** Resultado con su desglose y la explicación del cálculo (regla 13: todo puntaje lleva explicación). */
export function ResultsView({ results }: { results: Results }) {
  const { t } = useT()
  return (
    <div style={{ display: 'grid', gap: 8 }}>
      <h2 className="h5">{results.cycle_name} · {results.score ?? '—'} {results.rating_label && <span className="st ok">{results.rating_label}</span>}</h2>
      <p className="sub2">{results.explanation}</p>
      <table className="table">
        <thead><tr><th scope="col">{t('des.relationship')}</th><th scope="col">{t('des.responses')}</th><th scope="col">{t('des.score')}</th><th scope="col">{t('des.weight')}</th></tr></thead>
        <tbody>{results.by_relationship.map((r) => <tr key={r.relationship}><td>{t(`des.rel_${r.relationship}`)}</td><td>{r.responses}</td><td>{r.score ?? '—'}</td><td>{r.weight}</td></tr>)}</tbody>
      </table>
      {results.hidden_relationships.length > 0 && <Notice tone="info">{t('des.hidden_relationships', { list: results.hidden_relationships.map((r) => t(`des.rel_${r}`)).join(', ') })}</Notice>}
      {results.by_competency.length > 0 && (
        <table className="table">
          <thead><tr><th scope="col">{t('des.competency')}</th><th scope="col">{t('des.score')}</th></tr></thead>
          <tbody>{results.by_competency.map((c) => <tr key={c.competency_id}><td>{c.name}</td><td>{c.score ?? '—'}</td></tr>)}</tbody>
        </table>
      )}
      {results.comments.map((c) => (
        <div key={c.relationship}><strong>{t(`des.rel_${c.relationship}`)}</strong><ul>{c.comments.map((x, i) => <li key={i}>{x}</li>)}</ul></div>
      ))}
    </div>
  )
}

/** FBK-4 · Feedback y compromisos de 1:1 del periodo evaluado: de solo lectura, sin salir del formulario. */
function PeriodFeedbackPanel({ period }: { period: PeriodFeedback }) {
  const { t, locale } = useT()
  if (period.feedback.length === 0 && period.commitments.length === 0) return null
  return (
    <details className="card" style={{ padding: 12 }}>
      <summary className="h6 mb-0">{t('des.period_feedback_title', { from: formatDate(locale, period.period_start), to: formatDate(locale, period.period_end) })}</summary>
      {period.feedback.length > 0 && (
        <ul className="list-unstyled mt-2 mb-2">
          {period.feedback.map((f) => (
            <li key={f.id} className="mb-1">
              <span className="st in">{t(`fbk.kind_${f.kind}`)}</span> {f.content}
              <small className="text-muted ms-1">{f.author_name ?? t('fbk.anonymous')} · {formatDate(locale, f.created_at)}{f.competency_name ? ` · ${f.competency_name}` : ''}{f.goal_title ? ` · ${f.goal_title}` : ''}</small>
            </li>
          ))}
        </ul>
      )}
      {period.commitments.length > 0 && (
        <>
          <h3 className="h6 mt-2">{t('des.period_commitments')}</h3>
          <ul className="list-unstyled mb-0">
            {period.commitments.map((c) => <li key={c.id}>{c.content} <small className="text-muted">{formatDate(locale, c.due_on)} · {t(`conv.commitment_${c.status}`)}</small></li>)}
          </ul>
        </>
      )}
    </details>
  )
}
