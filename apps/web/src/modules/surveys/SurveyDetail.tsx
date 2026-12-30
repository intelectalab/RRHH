'use client'

import { useCallback, useEffect, useState } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { StatusBadge } from '@/ui/components/Status'
import { SurveyForm } from './SurveyForm'
import { SurveyResultsPanel } from './SurveyResultsPanel'
import { QUESTION_KINDS, SURVEY_TONE, type Form, type Participation, type Question, type QuestionKind, type Survey } from './types'

type AccessCode = { employment_id: string; employee_name: string; employee_code: string | null; has_user: boolean; code: string; has_responded: boolean }

const ACTION_PERMISSION: Record<string, string> = { schedule: 'update', launch: 'launch', close: 'close', publish: 'update', archive: 'update' }

/**
 * ENC-1 · ENC-3 · Detalle de una encuesta: constructor en borrador (preguntas, opciones, lógica y vista previa), ciclo de
 * vida por acciones, participación por segmento, recordatorios y códigos para enlace o kiosko; resultados al cerrar.
 */
export function SurveyDetail({ id, onClose, onChanged, onOpen, onError, onDone }: {
  id: string
  onClose: () => void
  onChanged: () => void
  onOpen: (id: string) => void
  onError: (e: unknown) => void
  onDone: (msg: string) => void
}) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [s, setS] = useState<Survey | null>(null)
  const [participation, setParticipation] = useState<Participation | null>(null)
  const [preview, setPreview] = useState<Form | null>(null)
  const [codes, setCodes] = useState<AccessCode[] | null>(null)
  const [q, setQ] = useState({ kind: 'scale' as QuestionKind, text: '', dimension: '', options: '', required: true })
  const [opensAt, setOpensAt] = useState('')

  const load = useCallback(async () => {
    try {
      const r = (await api.get<{ data: Survey }>(`/surveys/${id}`)).data
      setS(r)
      if (r.status !== 'draft') setParticipation((await api.get<{ data: Participation }>(`/surveys/${id}/participation`)).data)
      else setParticipation(null)
    } catch (e) { onError(e) }
  }, [id, onError])
  useEffect(() => { setPreview(null); setCodes(null); void load() }, [load])

  if (!s) return null
  const editable = s.status === 'draft' && can('engagement.surveys.update')

  const saveQuestions = async (questions: Question[]) => {
    try {
      setS((await api.request<{ data: Survey }>(`/surveys/${id}`, 'PATCH', { questions })).data)
      onDone(t('enc.saved'))
    } catch (e) { onError(e) }
  }

  const addQuestion = async () => {
    const list = s.questions ?? []
    const code = `q${list.length + 1}_${Date.now().toString(36).slice(-4)}`
    const options = q.options.split('\n').map((x) => x.trim()).filter(Boolean)
    await saveQuestions([...list, {
      question_code: code, kind: q.kind, text: q.text, dimension: q.dimension || null, is_required: q.required,
      options: ['single_choice', 'multiple_choice', 'matrix'].includes(q.kind) ? options.map((o) => ({ value: o, label: o })) : null,
    }])
    setQ({ ...q, text: '', options: '' })
  }

  const transition = async (action: string) => {
    const body: Record<string, unknown> = {}
    if (action === 'schedule') {
      if (!opensAt) return
      body.opens_at = new Date(opensAt).toISOString()
    }
    try {
      await api.post(`/surveys/${id}/${action}`, body)
      onDone(t('enc.done')); onChanged(); await load()
    } catch (e) {
      // RN-ENC-09: con participación bajo el mínimo, publicar exige confirmarlo con una nota.
      if (action === 'publish' && e instanceof ApiRequestError && e.code === 'low_participation') {
        const note = await askText(t('enc.prompt_low_participation'), { text: e.message })
        if (!note) return
        try {
          await api.post(`/surveys/${id}/publish`, { confirm_low_participation: true, note })
          onDone(t('enc.done')); onChanged(); await load()
        } catch (e2) { onError(e2) }
        return
      }
      onError(e)
    }
  }

  const newVersion = async () => {
    try {
      const r = await api.post<{ data: Survey }>(`/surveys/${id}/new-version`, {})
      onDone(t('enc.version_created')); onChanged(); onOpen(r.data.id)
    } catch (e) { onError(e) }
  }

  const remind = async () => {
    try {
      const r = await api.post<{ data: { reminded: number } }>(`/surveys/${id}/remind`, {})
      onDone(t('enc.reminded', { n: r.data.reminded }))
    } catch (e) { onError(e) }
  }

  return (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }} aria-label={s.title}>
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 8, flexWrap: 'wrap' }}>
        <h2>{s.title} <StatusBadge tone={SURVEY_TONE[s.status]}>{t(`enc.status_${s.status}`)}</StatusBadge></h2>
        <button type="button" className="btn" onClick={onClose}>{t('enc.close_panel')}</button>
      </div>
      <p className="sub2">
        {t(`enc.kind_${s.kind}`)} · {s.is_anonymous ? t('enc.anonymous_threshold', { n: s.min_responses_per_segment }) : t('enc.identified')} · {t('enc.version', { n: s.version })}
        {s.delivery === 'automatic' && ` · ${t(`enc.trigger_${s.trigger}`, { n: s.trigger_day_offset ?? 0 })}`}
        {s.recurrence !== 'none' && ` · ${t(`enc.recurrence_${s.recurrence}`)}`}
      </p>

      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        {s.allowed_actions.includes('schedule') && can('engagement.surveys.update') && (
          <div><label className="form-label" htmlFor="enc-opens">{t('enc.opens_at')}</label><input id="enc-opens" type="datetime-local" className="form-control" value={opensAt} onChange={(e) => setOpensAt(e.target.value)} /></div>
        )}
        {s.allowed_actions.filter((a) => can(`engagement.surveys.${ACTION_PERMISSION[a] ?? a}`)).map((a) => (
          <button key={a} type="button" className={a === 'archive' ? 'btn' : 'btn btn-primary'} disabled={a === 'schedule' && !opensAt} onClick={() => void transition(a)}>{t(`enc.action_${a}`)}</button>
        ))}
        {s.status !== 'draft' && can('engagement.surveys.update') && <button type="button" className="btn" onClick={() => void newVersion()}>{t('enc.new_version')}</button>}
        <button type="button" className="btn" onClick={() => void api.get<{ data: Form }>(`/surveys/${id}/preview?language=${locale}`).then((r) => setPreview(preview ? null : { ...r.data, has_responded: false })).catch(onError)}>{t('enc.preview')}</button>
      </div>

      <h3>{t('enc.questions')}</h3>
      <ol style={{ display: 'grid', gap: 6 }}>
        {(s.questions ?? []).map((x, i) => (
          <li key={x.question_code}>
            {x.text} <span className="sub2">· {t(`enc.qkind_${x.kind}`)}{x.dimension ? ` · ${x.dimension}` : ''}{x.logic ? ` · ${t('enc.has_logic')}` : ''}</span>
            {editable && <button type="button" className="btn btn-sm" style={{ marginInlineStart: 8 }} onClick={() => void saveQuestions((s.questions ?? []).filter((_, j) => j !== i))}>{t('enc.remove')}</button>}
          </li>
        ))}
      </ol>
      {editable && (
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <div><label className="form-label" htmlFor="enc-qkind">{t('enc.qkind')}</label>
            <select id="enc-qkind" className="form-control" value={q.kind} onChange={(e) => setQ({ ...q, kind: e.target.value as QuestionKind })}>
              {QUESTION_KINDS.map((k) => <option key={k} value={k}>{t(`enc.qkind_${k}`)}</option>)}
            </select></div>
          <div style={{ flex: 1, minWidth: 220 }}><label className="form-label" htmlFor="enc-qtext">{t('enc.qtext')}</label><input id="enc-qtext" className="form-control" value={q.text} onChange={(e) => setQ({ ...q, text: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="enc-qdim">{t('enc.dimension')}</label><input id="enc-qdim" className="form-control" value={q.dimension} onChange={(e) => setQ({ ...q, dimension: e.target.value })} /></div>
          {['single_choice', 'multiple_choice', 'matrix'].includes(q.kind) && (
            <div><label className="form-label" htmlFor="enc-qopts">{t('enc.options_hint')}</label><textarea id="enc-qopts" className="form-control" rows={3} value={q.options} onChange={(e) => setQ({ ...q, options: e.target.value })} /></div>
          )}
          <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}><input type="checkbox" checked={q.required} onChange={(e) => setQ({ ...q, required: e.target.checked })} />{t('enc.required')}</label>
          <button type="button" className="btn" disabled={!q.text} onClick={() => void addQuestion()}>{t('enc.add_question')}</button>
        </div>
      )}
      {preview && <div className="card" style={{ padding: 12 }}><SurveyForm form={preview} preview /></div>}

      {participation && (
        <>
          <h3>{t('enc.participation')}</h3>
          <p>{t('enc.participation_value', { responded: participation.responded, invited: participation.invited, pct: participation.participation_pct })}</p>
          <table className="table">
            <thead><tr><th>{t('enc.segment')}</th><th>{t('enc.invited')}</th><th>{t('enc.responded')}</th><th>%</th></tr></thead>
            <tbody>
              {participation.segments.map((g) => (
                <tr key={g.org_unit_id ?? g.name}>
                  <td>{g.name}{g.grouped && <div className="sub2">{t('enc.grouped')}</div>}</td>
                  <td>{g.insufficient ? t('enc.insufficient') : g.invited}</td>
                  <td>{g.insufficient ? '—' : g.responded}</td>
                  <td>{g.participation_pct ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {s.status === 'open' && can('engagement.surveys.launch') && (
            <div style={{ display: 'flex', gap: 8 }}>
              <button type="button" className="btn" onClick={() => void remind()}>{t('enc.remind')}</button>
              <button type="button" className="btn" onClick={() => void api.get<{ data: AccessCode[] }>(`/surveys/${id}/access-codes`).then((r) => setCodes(r.data)).catch(onError)}>{t('enc.access_codes')}</button>
            </div>
          )}
          {codes && (
            <table className="table">
              <caption className="sub2">{t('enc.access_codes_hint')}</caption>
              <thead><tr><th>{t('enc.employee')}</th><th>{t('enc.code')}</th><th>{t('enc.status')}</th></tr></thead>
              <tbody>
                {codes.map((c) => (
                  <tr key={c.employment_id}>
                    <td>{c.employee_name}<div className="sub2">{c.employee_code}{c.has_user ? '' : ` · ${t('enc.no_user')}`}</div></td>
                    <td><code>{c.code}</code></td>
                    <td>{c.has_responded ? t('enc.responded') : t('enc.pending')}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </>
      )}

      {['closed', 'results_published', 'archived'].includes(s.status) && can('engagement.surveys.results') && <SurveyResultsPanel id={id} onError={onError} />}
    </section>
  )
}
