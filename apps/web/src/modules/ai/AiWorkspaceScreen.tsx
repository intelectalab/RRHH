'use client'

import Link from 'next/link'
import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { ask } from '@/ui/dialogs'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SkeletonRows } from '@/ui/components/Skeleton'
import { EmptyState } from '@/ui/components/States'
import { Tag } from '@/ui/components/Status'
import { Tabs } from '@/ui/components/Tabs'
import type { AiDataAnswer, AiDraft, AiSummary, AiUseCaseAvailability } from './ai'

const KINDS = ['job_description', 'announcement', 'interview_questions', 'feedback'] as const
const METRICS = ['headcount', 'joiners', 'leavers', 'turnover_rate'] as const
type Option = { id: string; label: string }

/**
 * IAR-4 · IAR-5 · IAR-6 · IAR-7 · Asistente de IA: consultar indicadores en lenguaje natural, explicar su variación,
 * redactar borradores y resumir CV o comentarios de encuestas. Cada pestaña aparece solo si su caso de uso está activo
 * para el usuario (RN-IAR-05). La IA asiste, no decide: todo lo que genera es un borrador o una cifra con su
 * explicación; ningún botón contrata, cesa, sanciona, promueve ni cambia sueldos.
 */
export function AiWorkspaceScreen() {
  const { t } = useT()
  const [available, setAvailable] = useState<AiUseCaseAvailability[] | null>(null)
  const [tab, setTab] = useState('query')
  useEffect(() => {
    api.get<{ data: AiUseCaseAvailability[] }>('/ai/availability').then((r) => {
      setAvailable(r.data)
      const first = ['data_query', 'drafting', 'summaries'].find((u) => r.data.some((a) => a.use_case === u && a.available))
      setTab(first === 'drafting' ? 'drafts' : first === 'summaries' ? 'summaries' : 'query')
    }).catch(loadFailed(() => setAvailable([])))
  }, [])
  const on = (u: AiUseCaseAvailability['use_case']) => !!available?.some((a) => a.use_case === u && a.available)
  const items = [
    ...(on('data_query') ? [{ id: 'query', label: t('ai.ws_tab_query'), content: <DataQueryTab /> }] : []),
    ...(on('drafting') ? [{ id: 'drafts', label: t('ai.ws_tab_drafts'), content: <DraftsTab /> }] : []),
    ...(on('summaries') ? [{ id: 'summaries', label: t('ai.ws_tab_summaries'), content: <SummariesTab /> }] : []),
  ]

  return (
    <>
      <PageHeader title={t('ai.ws_title')} sub={t('ai.ws_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {!available ? <SkeletonRows /> : items.length === 0 ? <EmptyState title={t('ai.ws_none_title')} text={t('ai.ws_none_text')} /> : (
          <Tabs label={t('ai.ws_title')} value={tab} onChange={setTab} items={items} />
        )}
      </main>
    </>
  )
}

function errorText(err: unknown, fallback: string): string {
  return err instanceof ApiRequestError ? err.message : fallback
}

function DataQueryTab() {
  const { t } = useT()
  const [question, setQuestion] = useState('')
  const [answer, setAnswer] = useState<AiDataAnswer | null>(null)
  const [metric, setMetric] = useState<(typeof METRICS)[number]>('headcount')
  const [period, setPeriod] = useState('quarter')
  const [explained, setExplained] = useState<AiDataAnswer | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function ask(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try { setAnswer((await api.post<{ data: AiDataAnswer }>('/ai/data-query', { question: question.trim() })).data) } catch (err) { setError(errorText(err, t('ai.ws_error'))) } finally { setBusy(false) }
  }

  async function explain() {
    setBusy(true)
    setError(null)
    try { setExplained((await api.post<{ data: AiDataAnswer }>('/ai/metrics/explain', { metric, period })).data) } catch (err) { setError(errorText(err, t('ai.ws_error'))) } finally { setBusy(false) }
  }

  return (
    <div aria-live="polite" style={{ maxWidth: 760 }}>
      <p className="text-secondary small">{t('ai.ws_query_intro')}</p>
      {error && <Notice tone="error">{error}</Notice>}
      <form className="mb-3" onSubmit={ask}>
        <label className="form-label" htmlFor="ws-q">{t('ai.question_label')}</label>
        <textarea id="ws-q" className="form-control mb-2" rows={2} minLength={3} maxLength={500} required placeholder={t('ai.ws_query_placeholder')} value={question} onChange={(e) => setQuestion(e.target.value)} />
        <button type="submit" className="btn btn-primary btn-sm" disabled={busy || question.trim().length < 3}>{t('ai.ask')}</button>
      </form>
      {answer && <MetricAnswer answer={answer} />}

      <h3 className="panel-sec mt-4">{t('ai.ws_explain_title')}</h3>
      <div className="d-flex gap-2 align-items-end flex-wrap mb-3">
        <div>
          <label className="form-label" htmlFor="ws-metric">{t('ai.ws_metric')}</label>
          <select id="ws-metric" className="form-select" value={metric} onChange={(e) => setMetric(e.target.value as (typeof METRICS)[number])}>
            {METRICS.map((m) => <option key={m} value={m}>{t(`ai.ws_metric_${m}`)}</option>)}
          </select>
        </div>
        <div>
          <label className="form-label" htmlFor="ws-period">{t('ai.ws_period')}</label>
          <select id="ws-period" className="form-select" value={period} onChange={(e) => setPeriod(e.target.value)}>
            {['month', 'quarter', 'year'].map((p) => <option key={p} value={p}>{t(`ai.ws_period_${p}`)}</option>)}
          </select>
        </div>
        <button type="button" className="btn btn-sec btn-sm" disabled={busy} onClick={() => void explain()}>{t('ai.ws_explain')}</button>
      </div>
      {explained && <MetricAnswer answer={explained} />}
    </div>
  )
}

function MetricAnswer({ answer }: { answer: AiDataAnswer }) {
  const { t } = useT()
  const m = answer.metric
  return (
    <section className="card p-3 mb-3" aria-label={t('ai.answer')}>
      {answer.answered && m ? (
        <>
          <h4 className="h6 mb-1">{m.indicator}</h4>
          {m.value !== undefined && m.value !== null && <p className="fs-5 mb-1"><b>{m.value}</b> {m.unit}</p>}
          {m.current !== undefined && <p className="mb-1">{t('ai.ws_compare', { previous: m.previous ?? '—', current: m.current ?? '—' })}</p>}
          {answer.answer && <p className="small" style={{ whiteSpace: 'pre-line' }}>{answer.answer}</p>}
          {m.definition && <p className="small text-secondary mb-1">{t('ai.ws_definition')}: {m.definition}</p>}
          {m.filters && <p className="small text-secondary mb-1">{t('ai.ws_filters')}: {Object.entries(m.filters).map(([k, v]) => `${k}=${String(v)}`).join(', ')}</p>}
          <p className="small text-secondary mb-1">{answer.explanation}</p>
          {m.detail_path && <Link href={m.detail_path} className="small">{t('ai.ws_detail')}</Link>}
        </>
      ) : <Notice tone="info">{answer.explanation}</Notice>}
      {answer.provider_is_fake && <p className="small text-secondary mt-2 mb-0">{t('ai.fake_provider')}</p>}
    </section>
  )
}

function DraftsTab() {
  const { t, locale } = useT()
  const [kind, setKind] = useState<(typeof KINDS)[number]>('announcement')
  const [instructions, setInstructions] = useState('')
  const [drafts, setDrafts] = useState<AiDraft[] | null>(null)
  const [edited, setEdited] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(() => {
    api.get<{ data: AiDraft[] }>('/ai/drafts').then((r) => setDrafts(r.data)).catch(loadFailed(() => setDrafts([])))
  }, [])
  useEffect(load, [load])

  async function create(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      const r = await api.post<{ data: AiDraft }>('/ai/drafts', { kind, instructions: instructions.trim() })
      setDrafts((list) => [r.data, ...(list ?? [])])
      setInstructions('')
    } catch (err) { setError(errorText(err, t('ai.ws_error'))) } finally { setBusy(false) }
  }

  async function act(d: AiDraft, action: 'accept' | 'discard' | 'regenerate') {
    setError(null)
    try {
      const body = action === 'accept' && edited[d.id] !== undefined ? { text: edited[d.id] } : {}
      const r = await api.post<{ data: AiDraft }>(`/ai/drafts/${d.id}/${action}`, body)
      if (action === 'regenerate') load()
      else setDrafts((list) => (list ?? []).map((x) => (x.id === d.id ? r.data : x)))
    } catch (err) { setError(errorText(err, t('ai.ws_error'))) }
  }

  return (
    <div style={{ maxWidth: 760 }}>
      <p className="text-secondary small">{t('ai.ws_drafts_intro')}</p>
      {error && <Notice tone="error">{error}</Notice>}
      <form className="mb-4" onSubmit={create}>
        <label className="form-label" htmlFor="ws-kind">{t('ai.ws_kind')}</label>
        <select id="ws-kind" className="form-select mb-2" value={kind} onChange={(e) => setKind(e.target.value as (typeof KINDS)[number])}>
          {KINDS.map((k) => <option key={k} value={k}>{t(`ai.ws_kind_${k}`)}</option>)}
        </select>
        <label className="form-label" htmlFor="ws-instr">{t('ai.ws_instructions')}</label>
        <textarea id="ws-instr" className="form-control mb-2" rows={3} minLength={5} maxLength={2000} required value={instructions} onChange={(e) => setInstructions(e.target.value)} />
        <button type="submit" className="btn btn-primary btn-sm" disabled={busy || instructions.trim().length < 5}>{t('ai.ws_generate')}</button>
      </form>
      {!drafts ? <SkeletonRows /> : drafts.length === 0 ? <p className="text-secondary">{t('ai.ws_drafts_empty')}</p> : (
        <ul className="list-unstyled d-grid gap-3">
          {drafts.map((d) => (
            <li key={d.id} className="card p-3">
              <div className="d-flex gap-2 align-items-center flex-wrap mb-2">
                <b>{t(`ai.ws_kind_${d.kind}`)}</b>
                {d.is_ai_draft ? <Tag tone="pe">{t('ai.ws_ai_draft')}</Tag> : <Tag tone="gr">{t(`ai.ws_status_${d.status}`)}</Tag>}
                <span className="small text-secondary ms-auto">{formatDate(locale, d.created_at)}</span>
              </div>
              {d.is_ai_draft ? (
                <textarea aria-label={t('ai.ws_edit_text')} className="form-control mb-2" rows={6} value={edited[d.id] ?? d.text} onChange={(e) => setEdited((m) => ({ ...m, [d.id]: e.target.value }))} />
              ) : <p className="small" style={{ whiteSpace: 'pre-line' }}>{d.final_text ?? d.text}</p>}
              <p className="small text-secondary">{d.explanation}</p>
              <div className="d-flex gap-2 flex-wrap">
                {d.allowed_actions.includes('accept') && <button type="button" className="btn btn-primary btn-sm" onClick={() => void act(d, 'accept')}>{t('ai.ws_accept')}</button>}
                {d.allowed_actions.includes('regenerate') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void act(d, 'regenerate')}>{t('ai.ws_regenerate')}</button>}
                {d.allowed_actions.includes('discard') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void act(d, 'discard')}>{t('ai.ws_discard')}</button>}
              </div>
              {d.provider_is_fake && <p className="small text-secondary mt-2 mb-0">{t('ai.fake_provider')}</p>}
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

function SummariesTab() {
  const { t } = useT()
  const [candidates, setCandidates] = useState<Option[]>([])
  const [surveys, setSurveys] = useState<Option[]>([])
  const [candidate, setCandidate] = useState('')
  const [survey, setSurvey] = useState('')
  const [summary, setSummary] = useState<AiSummary | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    api.get<{ data: Array<{ id: string; full_name: string }> }>('/candidates?per_page=100')
      .then((r) => setCandidates(r.data.map((c) => ({ id: c.id, label: c.full_name })))).catch(loadFailed(() => setCandidates([])))
    api.get<{ data: Array<{ id: string; title: string }> }>('/surveys?per_page=100')
      .then((r) => setSurveys(r.data.map((s) => ({ id: s.id, label: s.title })))).catch(loadFailed(() => setSurveys([])))
  }, [])

  async function summarize(path: string) {
    setBusy(true)
    setError(null)
    setSummary(null)
    try { setSummary((await api.post<{ data: AiSummary }>(path)).data) } catch (err) { setError(errorText(err, t('ai.ws_error'))) } finally { setBusy(false) }
  }

  return (
    <div aria-live="polite" style={{ maxWidth: 760 }}>
      <p className="text-secondary small">{t('ai.ws_summaries_intro')}</p>
      {error && <Notice tone="error">{error}</Notice>}
      <div className="d-flex gap-2 align-items-end flex-wrap mb-3">
        <div className="flex-grow-1">
          <label className="form-label" htmlFor="ws-cand">{t('ai.ws_candidate')}</label>
          <select id="ws-cand" className="form-select" value={candidate} onChange={(e) => setCandidate(e.target.value)}>
            <option value="">{t('ai.ws_choose')}</option>
            {candidates.map((c) => <option key={c.id} value={c.id}>{c.label}</option>)}
          </select>
        </div>
        <button type="button" className="btn btn-sec btn-sm" disabled={busy || candidate === ''} onClick={() => void summarize(`/ai/summaries/candidates/${candidate}`)}>{t('ai.ws_summarize_cv')}</button>
      </div>
      <div className="d-flex gap-2 align-items-end flex-wrap mb-3">
        <div className="flex-grow-1">
          <label className="form-label" htmlFor="ws-survey">{t('ai.ws_survey')}</label>
          <select id="ws-survey" className="form-select" value={survey} onChange={(e) => setSurvey(e.target.value)}>
            <option value="">{t('ai.ws_choose')}</option>
            {surveys.map((s) => <option key={s.id} value={s.id}>{s.label}</option>)}
          </select>
        </div>
        <button type="button" className="btn btn-sec btn-sm" disabled={busy || survey === ''} onClick={() => void summarize(`/ai/summaries/surveys/${survey}/comments`)}>{t('ai.ws_summarize_comments')}</button>
      </div>
      {summary && (
        <section className="card p-3" aria-label={t('ai.answer')}>
          <Tag tone="pe">{t('ai.ws_ai_draft')}</Tag>
          <p className="mt-2" style={{ whiteSpace: 'pre-line' }}>{summary.summary}</p>
          <h4 className="h6">{t('ai.sources')}</h4>
          <ul className="small">
            {summary.citations.map((c) => <li key={c.id}><b>{c.label}:</b> {c.excerpt}</li>)}
          </ul>
          <p className="small text-secondary mb-0">{summary.explanation}</p>
          {summary.provider_is_fake && <p className="small text-secondary mt-2 mb-0">{t('ai.fake_provider')}</p>}
        </section>
      )}
    </div>
  )
}
