'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatDateTime, formatMoney, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { openApplications, searchInterviewers } from '@/modules/careers/careers'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { ask, askText } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { type Consolidation, type Interview, KINDS, NEEDS_REASON, type Offer, RECOMMENDATIONS, type ScorecardTemplate } from './interviews'

type Tab = 'agenda' | 'templates' | 'offers'

/**
 * Talento → Entrevistas y ofertas (ENT-1 a ENT-6). Agenda con la respuesta del candidato, evaluación de cada
 * entrevistador (desde el celular) con su consolidación, formularios versionados y ofertas con su flujo (ME-07). La API
 * valida choques de horario, la banda, las aprobaciones y quién ve qué (RN-ENT-01); aquí solo se muestra.
 */
export function InterviewsScreen() {
  const { t, locale } = useT()
  const { can, session } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState<Tab>('agenda')
  const [interviews, setInterviews] = useState<Interview[]>([])
  const [templates, setTemplates] = useState<ScorecardTemplate[]>([])
  const [offers, setOffers] = useState<Offer[]>([])
  const [error, setError] = useState<string | null>(null)
  const [applications, setApplications] = useState<Person[]>([])
  const [offerTemplates, setOfferTemplates] = useState<Array<{ id: string; name: string }>>([])
  const [interviewers, setInterviewers] = useState<Person[]>([])
  const [schedule, setSchedule] = useState({ application_id: '', kind: 'hr', mode: 'video', starts_at: '', ends_at: '', meeting_url: '', location: '' })
  const [evaluating, setEvaluating] = useState<{ interview: Interview; template: ScorecardTemplate | null } | null>(null)
  const [ratings, setRatings] = useState<Record<string, string>>({})
  const [recommendation, setRecommendation] = useState('')
  const [notes, setNotes] = useState('')
  const [summary, setSummary] = useState<Record<string, Consolidation>>({})
  const [newTemplate, setNewTemplate] = useState({ name: '', guide: '', criteria: '' })
  const [offerForm, setOfferForm] = useState({ application_id: '', template_id: '', salary: '', start_date: '', salary_justification: '' })
  const [preview, setPreview] = useState<string | null>(null)

  const fail = (e: unknown) => setError(e instanceof Error ? e.message : t('ent.error'))
  const myId = session.user.id

  const load = useCallback(async () => {
    try {
      if (can('recruiting.interviews.view')) setInterviews((await api.get<{ data: Interview[] }>('/interviews')).data)
      if (can('recruiting.scorecard_templates.view')) setTemplates((await api.get<{ data: ScorecardTemplate[] }>('/scorecard-templates')).data)
      if (can('recruiting.applications.view')) setApplications(await openApplications())
      if (can('recruiting.offers.create')) setOfferTemplates((await api.get<{ data: Array<{ id: string; name: string }> }>('/offer-templates')).data)
      if (can('recruiting.offers.view')) setOffers((await api.get<{ data: Offer[] }>('/offers')).data)
      setError(null)
    } catch (e) {
      setError(e instanceof Error ? e.message : t('ent.error'))
    }
  }, [can, t])

  useEffect(() => { void load() }, [load])

  const run = async (fn: () => Promise<unknown>, done = 'ent.done') => {
    try {
      await fn()
      toast(t(done))
      await load()
    } catch (e) { fail(e) }
  }

  const scheduleInterview = () => run(() => api.post('/interviews', {
    application_id: schedule.application_id, kind: schedule.kind, mode: schedule.mode,
    starts_at: new Date(schedule.starts_at).toISOString(), ends_at: new Date(schedule.ends_at).toISOString(),
    meeting_url: schedule.meeting_url || null, location: schedule.location || null,
    interviewer_ids: interviewers.map((p) => p.id),
  }), 'ent.scheduled')

  const applicationSearch = useCallback((q: string) => {
    const term = q.trim().toLocaleLowerCase()
    return Promise.resolve(applications.filter((a) => `${a.name} ${a.detail ?? ''}`.toLocaleLowerCase().includes(term)).slice(0, 10))
  }, [applications])
  const interviewerSearch = useCallback(async (q: string) => (await searchInterviewers(q)).filter((p) => !interviewers.some((x) => x.id === p.id)), [interviewers])

  const interviewAction = async (i: Interview, action: string) => {
    const body: Record<string, unknown> = {}
    if (NEEDS_REASON.has(action)) {
      const reason = await askText(t('ent.reason_prompt'))
      if (!reason) return
      body.reason = reason
    }
    return run(() => api.post(`/interviews/${i.id}/${action === 'no_show' ? 'no-show' : action}`, body))
  }

  const openEvaluation = async (i: Interview) => {
    try {
      const template = i.scorecard_template_id ? (await api.get<{ data: ScorecardTemplate }>(`/scorecard-templates/${i.scorecard_template_id}`)).data : null
      setEvaluating({ interview: i, template })
      setRatings({})
      setRecommendation('')
      setNotes('')
    } catch (e) { fail(e) }
  }

  const submitEvaluation = () => evaluating && run(async () => {
    await api.post('/scorecards', {
      interview_id: evaluating.interview.id, recommendation, notes: notes || null,
      ratings: Object.entries(ratings).map(([criterion_id, rating]) => ({ criterion_id, rating: Number(rating) })),
    })
    setEvaluating(null)
  }, 'ent.evaluation_sent')

  const loadSummary = async (i: Interview) => {
    try {
      const c = (await api.get<{ data: Consolidation }>(`/interviews/${i.id}/consolidation`)).data
      setSummary((cur) => ({ ...cur, [i.id]: c }))
    } catch (e) { fail(e) }
  }

  const createTemplate = () => run(() => api.post('/scorecard-templates', {
    name: newTemplate.name, guide: newTemplate.guide || null,
    criteria: newTemplate.criteria.split('\n').map((s) => s.trim()).filter(Boolean).map((name) => ({ name })),
  }))

  const templateAction = (tp: ScorecardTemplate, action: string) =>
    run(() => api.post(`/scorecard-templates/${tp.id}/${action === 'new_version' ? 'new-version' : action}`, {}))

  const createOffer = () => run(() => api.post('/offers', {
    application_id: offerForm.application_id, template_id: offerForm.template_id, salary: offerForm.salary,
    start_date: offerForm.start_date, salary_justification: offerForm.salary_justification || null,
  }), 'ent.offer_created')

  const offerAction = async (o: Offer, action: string) => {
    if (action === 'hire') {
      const v = await ask({ title: t('ent.hire_document'), fields: [
        { name: 'document_type', label: t('emp.f_document_type'), type: 'select', options: ['dni', 'ce', 'passport', 'ptp', 'cpp', 'other'].map((d) => ({ value: d, label: t(`emp.doc_${d}`) })) },
        { name: 'document_number', label: t('ent.document_prompt') },
      ] })
      if (!v) return
      return run(() => api.post(`/offers/${o.id}/hire`, v), 'ent.hired')
    }
    const body: Record<string, unknown> = {}
    if (NEEDS_REASON.has(action)) {
      const reason = await askText(t('ent.reason_prompt'))
      if (!reason) return
      body.reason = reason
    }
    return run(() => api.post(`/offers/${o.id}/${action}`, body))
  }

  const showPreview = async (o: Offer) => {
    try {
      setPreview((await api.get<{ data: { body: string | null } }>(`/offers/${o.id}/preview`)).data.body)
    } catch (e) { fail(e) }
  }

  const isMine = (i: Interview) => i.interviewers.some((p) => p.user_id === myId && !p.scorecard_submitted)
  const started = (i: Interview) => new Date(i.starts_at).getTime() <= Date.now()

  return (
    <>
      <PageHeader title={t('ent.title')} sub={t('ent.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        <div className="seg mb-3" role="tablist" aria-label={t('ent.title')}>
          {(['agenda', 'templates', 'offers'] as Tab[]).map((k) => (
            <button key={k} type="button" role="tab" aria-selected={tab === k} className={tab === k ? 'on' : undefined} onClick={() => setTab(k)}>{t(`ent.tab_${k}`)}</button>
          ))}
        </div>

        {tab === 'agenda' && (
          <>
            {can('recruiting.interviews.create') && (
              <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
                <h2>{t('ent.schedule')}</h2>
                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                  <PersonPicker label={t('ent.application_id')} value={applications.find((a) => a.id === schedule.application_id) ?? null} onChange={(p) => setSchedule((s) => ({ ...s, application_id: p?.id ?? '' }))} search={applicationSearch} required />
                  <div><label className="form-label" htmlFor="ent-kind">{t('ent.kind')}</label>
                    <select id="ent-kind" className="form-control" value={schedule.kind} onChange={(e) => setSchedule({ ...schedule, kind: e.target.value })}>
                      {KINDS.map((k) => <option key={k} value={k}>{t(`ent.kind_${k}`)}</option>)}
                    </select></div>
                  <div><label className="form-label" htmlFor="ent-mode">{t('ent.mode')}</label>
                    <select id="ent-mode" className="form-control" value={schedule.mode} onChange={(e) => setSchedule({ ...schedule, mode: e.target.value })}>
                      {['video', 'onsite', 'phone'].map((m) => <option key={m} value={m}>{t(`ent.mode_${m}`)}</option>)}
                    </select></div>
                  <div><label className="form-label" htmlFor="ent-start">{t('ent.starts_at')}</label><input id="ent-start" type="datetime-local" className="form-control" value={schedule.starts_at} onChange={(e) => setSchedule({ ...schedule, starts_at: e.target.value })} /></div>
                  <div><label className="form-label" htmlFor="ent-end">{t('ent.ends_at')}</label><input id="ent-end" type="datetime-local" className="form-control" value={schedule.ends_at} onChange={(e) => setSchedule({ ...schedule, ends_at: e.target.value })} /></div>
                  <div><label className="form-label" htmlFor="ent-url">{t('ent.meeting_url')}</label><input id="ent-url" className="form-control" value={schedule.meeting_url} onChange={(e) => setSchedule({ ...schedule, meeting_url: e.target.value })} /></div>
                  <div><label className="form-label" htmlFor="ent-loc">{t('ent.location')}</label><input id="ent-loc" className="form-control" value={schedule.location} onChange={(e) => setSchedule({ ...schedule, location: e.target.value })} /></div>
                  <div>
                    <PersonPicker label={t('ent.interviewer_ids')} value={null} onChange={(p) => { if (p) setInterviewers((cur) => [...cur, p]) }} search={interviewerSearch} />
                    {interviewers.length > 0 && <ul className="list-unstyled mt-2">{interviewers.map((p) => (
                      <li key={p.id}>{p.name} <button type="button" className="btn btn-ter btn-sm" onClick={() => setInterviewers((cur) => cur.filter((x) => x.id !== p.id))} aria-label={t('ui.person_clear', { name: p.name })}>{t('ent.remove_interviewer')}</button></li>
                    ))}</ul>}
                  </div>
                </div>
                <div><button type="button" className="btn btn-primary" disabled={!schedule.application_id || !schedule.starts_at || !schedule.ends_at || interviewers.length === 0} onClick={() => void scheduleInterview()}>{t('ent.schedule_action')}</button></div>
              </section>
            )}

            {evaluating && (
              <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
                <h2>{t('ent.evaluate_title', { name: evaluating.interview.candidate_name ?? '' })}</h2>
                {evaluating.template?.guide && <p className="sub2">{evaluating.template.guide}</p>}
                {evaluating.template?.criteria.map((c) => (
                  <div key={c.id} style={{ display: 'grid', gap: 4 }}>
                    <label className="form-label" htmlFor={`ent-r-${c.id}`}>{c.name}{c.competency_name ? ` · ${c.competency_name}` : ''}</label>
                    {c.questions.length > 0 && <ul className="sub2">{c.questions.map((q) => <li key={q}>{q}</li>)}</ul>}
                    <select id={`ent-r-${c.id}`} className="form-control" style={{ maxWidth: 120 }} value={ratings[c.id] ?? ''} onChange={(e) => setRatings({ ...ratings, [c.id]: e.target.value })}>
                      <option value="">—</option>
                      {Array.from({ length: evaluating.template!.scale_max - evaluating.template!.scale_min + 1 }, (_, n) => evaluating.template!.scale_min + n).map((v) => <option key={v} value={v}>{v}</option>)}
                    </select>
                  </div>
                ))}
                <div><label className="form-label" htmlFor="ent-rec">{t('ent.recommendation')}</label>
                  <select id="ent-rec" className="form-control" value={recommendation} onChange={(e) => setRecommendation(e.target.value)}>
                    <option value="">—</option>
                    {RECOMMENDATIONS.map((r) => <option key={r} value={r}>{t(`ent.rec_${r}`)}</option>)}
                  </select></div>
                <div><label className="form-label" htmlFor="ent-notes">{t('ent.notes')}</label><textarea id="ent-notes" className="form-control" rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} /></div>
                <p className="sub2">{t('ent.independent_note')}</p>
                <div style={{ display: 'flex', gap: 8 }}>
                  <button type="button" className="btn btn-primary" disabled={!recommendation} onClick={() => void submitEvaluation()}>{t('ent.send_evaluation')}</button>
                  <button type="button" className="btn btn-ter" onClick={() => setEvaluating(null)}>{t('ent.close')}</button>
                </div>
              </section>
            )}

            <section className="card">
              {interviews.length === 0 ? <EmptyState title={t('ent.empty_agenda_title')} text={t('ent.empty_agenda_text')} /> : (
                <div className="tabla-wrap">
                  <table className="table">
                    <thead><tr><th>{t('ent.col_when')}</th><th>{t('ent.col_candidate')}</th><th>{t('ent.kind')}</th><th>{t('ent.col_interviewers')}</th><th>{t('ent.col_status')}</th><th /></tr></thead>
                    <tbody>
                      {interviews.map((i) => (
                        <tr key={i.id}>
                          <td className="nowrap">{formatDateTime(locale, i.starts_at)}{i.reschedule_count > 0 && <div className="sub2">{t('ent.rescheduled_n', { n: i.reschedule_count })}</div>}</td>
                          <td>{i.candidate_name}<div className="sub2">{i.requisition_title}</div></td>
                          <td>{t(`ent.kind_${i.kind}`)} · {t(`ent.mode_${i.mode}`)}</td>
                          <td>{i.interviewers.map((p) => <div key={p.user_id} className="sub2">{p.name}{p.scorecard_submitted ? ` · ${t('ent.evaluated')}` : ''}</div>)}</td>
                          <td>{t(`ent.status_${i.status}`)}<div className="sub2">{t(`ent.candidate_${i.candidate_response}`)}{i.candidate_response_note ? `: ${i.candidate_response_note}` : ''}</div>
                            {summary[i.id] && (summary[i.id].complete
                              ? <div className="sub2">{summary[i.id].criteria.map((c) => `${c.name}: ${formatNumber(locale, c.average ?? '0')} ± ${formatNumber(locale, c.std_dev ?? '0')}`).join(' · ')}</div>
                              : <div className="sub2">{t('ent.waiting_evaluations', { n: summary[i.id].submitted, total: summary[i.id].interviewers })}</div>)}
                          </td>
                          <td>
                            {isMine(i) && started(i) && i.status !== 'cancelled' && can('recruiting.scorecards.create') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void openEvaluation(i)}>{t('ent.evaluate')}</button>}
                            <button type="button" className="btn btn-ter btn-sm" onClick={() => void loadSummary(i)}>{t('ent.summary')}</button>
                            {i.allowed_actions.map((a) => <button key={a} type="button" className="btn btn-ter btn-sm" onClick={() => void interviewAction(i, a)}>{t(`ent.action_${a}`)}</button>)}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </section>
          </>
        )}

        {tab === 'templates' && (
          <>
            {can('recruiting.scorecard_templates.create') && (
              <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
                <h2>{t('ent.new_template')}</h2>
                <div><label className="form-label" htmlFor="ent-tn">{t('ent.template_name')}</label><input id="ent-tn" className="form-control" value={newTemplate.name} onChange={(e) => setNewTemplate({ ...newTemplate, name: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="ent-tg">{t('ent.guide')}</label><textarea id="ent-tg" className="form-control" rows={2} value={newTemplate.guide} onChange={(e) => setNewTemplate({ ...newTemplate, guide: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="ent-tc">{t('ent.criteria_lines')}</label><textarea id="ent-tc" className="form-control" rows={4} value={newTemplate.criteria} onChange={(e) => setNewTemplate({ ...newTemplate, criteria: e.target.value })} /></div>
                <div><button type="button" className="btn btn-primary" disabled={!newTemplate.name || !newTemplate.criteria.trim()} onClick={() => void createTemplate()}>{t('ent.create_template')}</button></div>
              </section>
            )}
            <section className="card">
              {templates.length === 0 ? <EmptyState title={t('ent.empty_templates_title')} text={t('ent.empty_templates_text')} /> : (
                <div className="tabla-wrap">
                  <table className="table">
                    <thead><tr><th>{t('ent.template_name')}</th><th>{t('ent.col_version')}</th><th>{t('ent.col_criteria')}</th><th>{t('ent.col_status')}</th><th /></tr></thead>
                    <tbody>
                      {templates.map((tp) => (
                        <tr key={tp.id}>
                          <td>{tp.name}</td>
                          <td>{tp.version}</td>
                          <td>{tp.criteria.map((c) => c.name).join(', ')}</td>
                          <td>{t(`ent.template_${tp.status}`)}</td>
                          <td>{can('recruiting.scorecard_templates.update') && tp.allowed_actions.map((a) => <button key={a} type="button" className="btn btn-ter btn-sm" onClick={() => void templateAction(tp, a)}>{t(`ent.template_action_${a}`)}</button>)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </section>
          </>
        )}

        {tab === 'offers' && (
          <>
            {can('recruiting.offers.create') && (
              <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
                <h2>{t('ent.new_offer')}</h2>
                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                  <PersonPicker label={t('ent.application_id')} value={applications.find((a) => a.id === offerForm.application_id) ?? null} onChange={(p) => setOfferForm((s) => ({ ...s, application_id: p?.id ?? '' }))} search={applicationSearch} required />
                  <div><label className="form-label" htmlFor="ent-otpl">{t('ent.offer_template_id')}</label><select id="ent-otpl" className="form-select" value={offerForm.template_id} onChange={(e) => setOfferForm({ ...offerForm, template_id: e.target.value })}>
                    <option value="">{t('ent.choose_template')}</option>
                    {offerTemplates.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
                  </select></div>
                  <div><label className="form-label" htmlFor="ent-osal">{t('ent.salary')}</label><input id="ent-osal" inputMode="decimal" className="form-control" value={offerForm.salary} onChange={(e) => setOfferForm({ ...offerForm, salary: e.target.value })} /></div>
                  <div><label className="form-label" htmlFor="ent-ostart">{t('ent.start_date')}</label><input id="ent-ostart" type="date" className="form-control" value={offerForm.start_date} onChange={(e) => setOfferForm({ ...offerForm, start_date: e.target.value })} /></div>
                </div>
                <div><label className="form-label" htmlFor="ent-ojust">{t('ent.salary_justification')}</label><textarea id="ent-ojust" className="form-control" rows={2} value={offerForm.salary_justification} onChange={(e) => setOfferForm({ ...offerForm, salary_justification: e.target.value })} /></div>
                <div><button type="button" className="btn btn-primary" disabled={!offerForm.application_id || !offerForm.template_id || !offerForm.salary || !offerForm.start_date} onClick={() => void createOffer()}>{t('ent.create_offer')}</button></div>
              </section>
            )}
            {preview !== null && (
              <section className="card" style={{ padding: 16 }}>
                <h2>{t('ent.preview')}</h2>
                <div style={{ whiteSpace: 'pre-wrap' }}>{preview}</div>
                <button type="button" className="btn btn-ter btn-sm" onClick={() => setPreview(null)}>{t('ent.close')}</button>
              </section>
            )}
            <section className="card">
              {offers.length === 0 ? <EmptyState title={t('ent.empty_offers_title')} text={t('ent.empty_offers_text')} /> : (
                <div className="tabla-wrap">
                  <table className="table">
                    <thead><tr><th>{t('ent.col_candidate')}</th><th>{t('ent.salary')}</th><th>{t('ent.start_date')}</th><th>{t('ent.col_status')}</th><th /></tr></thead>
                    <tbody>
                      {offers.map((o) => (
                        <tr key={o.id}>
                          <td>{o.candidate_name}<div className="sub2">{t('ent.offer_line', { title: o.requisition_title ?? '', version: o.version })}</div></td>
                          <td className="nowrap">{o.salary ? formatMoney(locale, o.salary) : '—'}{o.over_band && <div className="sub2">{t('ent.over_band')}</div>}</td>
                          <td className="nowrap">{formatDate(locale, o.start_date)}</td>
                          <td>{t(`ent.offer_${o.status}`)}
                            {o.managed_by_flow && <div className="sub2">{t('ent.by_flow')}</div>}
                            {o.expires_at && o.status === 'sent' && <div className="sub2">{t('ent.expires', { date: formatDate(locale, o.expires_at) })}</div>}
                            {o.return_reason && o.status === 'draft' && <div className="sub2">{t('ent.returned', { reason: o.return_reason })}</div>}
                            {o.decline_reason && <div className="sub2">{t('ent.declined_reason', { reason: o.decline_reason })}</div>}
                          </td>
                          <td>
                            {o.salary !== undefined && <button type="button" className="btn btn-ter btn-sm" onClick={() => void showPreview(o)}>{t('ent.preview')}</button>}
                            {o.allowed_actions.map((a) => <button key={a} type="button" className="btn btn-ter btn-sm" onClick={() => void offerAction(o, a)}>{t(`ent.offer_action_${a}`)}</button>)}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </section>
          </>
        )}
        {toastNode}
      </main>
    </>
  )
}
