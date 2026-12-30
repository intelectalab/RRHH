'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Notice } from '@/ui/components/Notice'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { PROBATION_STATUSES, PROBATION_TONE, type ProbationReview, type ProbationStatus } from './onboarding'

type Toast = (text: string, kind?: 'ok' | 'error') => void

/**
 * ONB-6 · Evaluaciones del periodo de prueba. El jefe ve las de su equipo y envía la suya (formulario breve,
 * recomendación y comentario); RRHH ve las de su alcance y registra la decisión con su motivo (queda su autor).
 * La API decide quién puede hacer qué (allowed_actions); aquí solo se muestra.
 */
export function ProbationTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const [status, setStatus] = useState<ProbationStatus | ''>('pending')
  const [rows, setRows] = useState<ProbationReview[] | null>(null)
  const [open, setOpen] = useState<string | null>(null)

  const load = useCallback(() => {
    const q = status ? `?filter[status]=${status}` : ''
    void api.get<{ data: ProbationReview[] }>(`/probation-reviews${q}`).then((r) => setRows(r.data)).catch(loadFailed(() => setRows([])))
  }, [status])
  useEffect(load, [load])

  return (
    <div style={{ display: 'grid', gap: 12 }}>
      <div className="d-flex gap-2 align-items-end">
        <div>
          <label className="form-label" htmlFor="prb-status">{t('onb.status')}</label>
          <select id="prb-status" className="form-select" value={status} onChange={(e) => setStatus(e.target.value as ProbationStatus | '')}>
            <option value="">{t('onb.prb_all')}</option>
            {PROBATION_STATUSES.map((s) => <option key={s} value={s}>{t(`onb.prb_status_${s}`)}</option>)}
          </select>
        </div>
      </div>
      {rows === null ? <span className="esq" style={{ width: 240 }} /> : rows.length === 0 ? (
        <EmptyState title={t('onb.prb_empty_title')} text={t('onb.prb_empty_text')} />
      ) : (
        <table className="table table-sm">
          <thead><tr><th>{t('onb.person')}</th><th>{t('onb.prb_manager')}</th><th>{t('onb.prb_ends_on')}</th><th>{t('onb.prb_recommendation')}</th><th>{t('onb.status')}</th><th /></tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id}>
                <td><b>{r.person_name ?? ''}</b></td>
                <td>{r.manager_name ?? ''}</td>
                <td>{formatDate(locale, r.probation_ends_on)}{r.status === 'pending' && r.days_left !== null && <small className="text-muted ms-1">{t('onb.prb_days_left', { days: r.days_left })}</small>}</td>
                <td>{r.recommendation ? t(`onb.prb_rec_${r.recommendation}`) : ''}</td>
                <td><span className={`st ${PROBATION_TONE[r.status]}`}>{t(`onb.prb_status_${r.status}`)}</span></td>
                <td className="text-end"><button type="button" className="btn btn-ter btn-sm" onClick={() => setOpen(r.id)}>{t('onb.detail')}</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {open && <ProbationPanel id={open} onClose={() => setOpen(null)} onChanged={load} toast={toast} />}
    </div>
  )
}

function ProbationPanel({ id, onClose, onChanged, toast }: { id: string; onClose: () => void; onChanged: () => void; toast: Toast }) {
  const { t, locale } = useT()
  const [review, setReview] = useState<ProbationReview | null>(null)
  const [answers, setAnswers] = useState<Record<string, string>>({})
  const [recommendation, setRecommendation] = useState<'confirm' | 'terminate' | ''>('')
  const [comment, setComment] = useState('')
  const [decision, setDecision] = useState<'confirm' | 'terminate' | ''>('')
  const [reason, setReason] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})

  const load = useCallback(async () => {
    const r = await api.get<{ data: ProbationReview }>(`/probation-reviews/${id}`)
    setReview(r.data)
    setAnswers(Object.fromEntries((r.data.answers ?? []).map((a) => [a.question_id, String(a.value)])))
  }, [id])
  useEffect(() => { void load().catch(() => toast(t('common.error_generic'), 'error')) }, [load, toast, t])

  async function run(path: string, body: unknown, done: string) {
    setErrors({})
    try {
      await api.post(`/probation-reviews/${id}/${path}`, body)
      await load()
      onChanged()
      toast(done)
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }
  const submit = (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    void run('submit', { recommendation, comment: comment.trim(), answers: Object.entries(answers).filter(([, v]) => v !== '').map(([question_id, value]) => ({ question_id, value })) }, t('onb.prb_submitted'))
  }
  const decide = (e: FormEvent<HTMLFormElement>) => { e.preventDefault(); void run('decide', { decision, reason: reason.trim() }, t('onb.prb_decided')) }

  if (!review) return <SidePanel title={t('onb.prb_title')} onClose={onClose} closeLabel={t('common.close')}><span className="esq" style={{ width: 200 }} /></SidePanel>
  const form = review.form
  const canSubmit = review.allowed_actions.includes('submit')
  const canDecide = review.allowed_actions.includes('decide')
  const canCancel = review.allowed_actions.includes('cancel')

  return (
    <SidePanel title={t('onb.prb_title')} onClose={onClose} closeLabel={t('common.close')}>
      <dl className="row mb-3">
        <dt className="col-5">{t('onb.person')}</dt><dd className="col-7">{review.person_name ?? ''}</dd>
        <dt className="col-5">{t('onb.prb_manager')}</dt><dd className="col-7">{review.manager_name ?? '—'}</dd>
        <dt className="col-5">{t('onb.hire_date')}</dt><dd className="col-7">{formatDate(locale, review.hire_date)}</dd>
        <dt className="col-5">{t('onb.prb_ends_on')}</dt><dd className="col-7">{formatDate(locale, review.probation_ends_on)}</dd>
        <dt className="col-5">{t('onb.status')}</dt><dd className="col-7"><span className={`st ${PROBATION_TONE[review.status]}`}>{t(`onb.prb_status_${review.status}`)}</span></dd>
      </dl>
      <Notice tone="info">{t('onb.prb_notice')}</Notice>

      {canSubmit ? (
        <form onSubmit={submit} noValidate className="mt-3">
          {form && form.sections.length === 0 && <p className="text-muted small">{t('onb.prb_no_form')}</p>}
          {form?.sections.map((s) => (
            <fieldset key={s.id} className="mb-3">
              <legend className="h6">{s.title}</legend>
              {s.questions.map((q) => {
                const err = errors[`answers.${q.id}`]
                return (
                  <div key={q.id} className="mb-2">
                    <label className="form-label" htmlFor={`prb-q-${q.id}`}>{q.text}{q.is_required ? ' *' : ''}</label>
                    {q.kind === 'rating' && form.scale ? (
                      <select id={`prb-q-${q.id}`} className={`form-select${err ? ' is-invalid' : ''}`} value={answers[q.id] ?? ''} onChange={(e) => setAnswers((a) => ({ ...a, [q.id]: e.target.value }))}>
                        <option value="">{t('onb.prb_choose')}</option>
                        {form.scale.levels.map((l) => <option key={l.value} value={l.value}>{`${l.value} · ${l.label}`}</option>)}
                      </select>
                    ) : (
                      <textarea id={`prb-q-${q.id}`} rows={2} className={`form-control${err ? ' is-invalid' : ''}`} value={answers[q.id] ?? ''} onChange={(e) => setAnswers((a) => ({ ...a, [q.id]: e.target.value }))} />
                    )}
                    {q.help_text && <div className="form-text">{q.help_text}</div>}
                    {err && <div className="invalid-feedback" role="alert">{err}</div>}
                  </div>
                )
              })}
            </fieldset>
          ))}
          <div className="mb-2">
            <label className="form-label" htmlFor="prb-rec">{t('onb.prb_recommendation')} *</label>
            <select id="prb-rec" className={`form-select${errors.recommendation ? ' is-invalid' : ''}`} value={recommendation} onChange={(e) => setRecommendation(e.target.value as 'confirm' | 'terminate' | '')}>
              <option value="">{t('onb.prb_choose')}</option>
              <option value="confirm">{t('onb.prb_rec_confirm')}</option>
              <option value="terminate">{t('onb.prb_rec_terminate')}</option>
            </select>
            {errors.recommendation && <div className="invalid-feedback" role="alert">{errors.recommendation}</div>}
          </div>
          <div className="mb-3">
            <label className="form-label" htmlFor="prb-comment">{t('onb.prb_comment')} *</label>
            <textarea id="prb-comment" rows={3} className={`form-control${errors.comment ? ' is-invalid' : ''}`} value={comment} onChange={(e) => setComment(e.target.value)} />
            {errors.comment && <div className="invalid-feedback" role="alert">{errors.comment}</div>}
          </div>
          <button type="submit" className="btn btn-primary">{t('onb.prb_submit')}</button>
        </form>
      ) : review.status !== 'pending' && review.recommendation && (
        <section className="mt-3" aria-labelledby="prb-result">
          <h3 id="prb-result" className="h6">{t('onb.prb_manager_review')}</h3>
          <p className="mb-1">{t(`onb.prb_rec_${review.recommendation}`)}{review.score && <span className="text-muted ms-2">{t('onb.prb_score', { score: review.score })}</span>}</p>
          {review.recommendation_comment && <p className="mb-1">{review.recommendation_comment}</p>}
          <small className="text-muted">{t('onb.prb_by', { name: review.submitted_by_name ?? '', date: formatDate(locale, review.submitted_at) })}</small>
          {form?.sections.map((s) => s.questions.map((q) => {
            const a = review.answers?.find((x) => x.question_id === q.id)
            return a ? <p key={q.id} className="small mb-0"><b>{q.text}:</b> {String(a.value)}</p> : null
          }))}
        </section>
      )}

      {review.status === 'decided' && review.decision && (
        <section className="mt-3" aria-labelledby="prb-decision">
          <h3 id="prb-decision" className="h6">{t('onb.prb_decision')}</h3>
          <p className="mb-1">{t(`onb.prb_rec_${review.decision}`)}</p>
          {review.decision_reason && <p className="mb-1">{review.decision_reason}</p>}
          <small className="text-muted">{t('onb.prb_by', { name: review.decided_by_name ?? '', date: formatDate(locale, review.decided_at) })}</small>
        </section>
      )}
      {review.status === 'cancelled' && <p className="mt-3">{t('onb.prb_cancelled_reason', { reason: review.cancellation_reason ?? '' })}</p>}

      {(canDecide || canCancel) && (
        <form onSubmit={decide} noValidate className="mt-3 border-top pt-3">
          <h3 className="h6">{t('onb.prb_decision')}</h3>
          <div className="mb-2">
            <label className="form-label" htmlFor="prb-decision-sel">{t('onb.prb_decision')} *</label>
            <select id="prb-decision-sel" className={`form-select${errors.decision ? ' is-invalid' : ''}`} value={decision} onChange={(e) => setDecision(e.target.value as 'confirm' | 'terminate' | '')}>
              <option value="">{t('onb.prb_choose')}</option>
              <option value="confirm">{t('onb.prb_rec_confirm')}</option>
              <option value="terminate">{t('onb.prb_rec_terminate')}</option>
            </select>
            {errors.decision && <div className="invalid-feedback" role="alert">{errors.decision}</div>}
          </div>
          <div className="mb-2">
            <label className="form-label" htmlFor="prb-reason">{t('onb.reason')} *</label>
            <textarea id="prb-reason" rows={2} className={`form-control${errors.reason ? ' is-invalid' : ''}`} value={reason} onChange={(e) => setReason(e.target.value)} />
            {errors.reason && <div className="invalid-feedback" role="alert">{errors.reason}</div>}
          </div>
          <div className="d-flex gap-2">
            {canDecide && <button type="submit" className="btn btn-primary">{t('onb.prb_decide')}</button>}
            {canCancel && <button type="button" className="btn btn-sec" disabled={reason.trim().length < 3} onClick={() => void run('cancel', { reason: reason.trim() }, t('onb.prb_cancelled'))}>{t('onb.prb_cancel')}</button>}
          </div>
        </form>
      )}
    </SidePanel>
  )
}
