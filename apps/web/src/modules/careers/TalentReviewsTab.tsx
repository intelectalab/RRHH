'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { searchActiveUsers } from '@/modules/identity/peopleSearch'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { loadOptions, searchEmployments, type Option } from './careers'
import { REVIEW_TONE, type NineBox, type Placement, type Questionnaire, type TalentReview } from './types'

/**
 * CAR-6 · CAR-7 · Sesiones de revisión de talento: solo los participantes las ven; la 9-box toma el desempeño publicado
 * (DES-6) y el potencial del cuestionario, cada ubicación muestra su explicación y quién la hizo, y es insumo de análisis:
 * no cambia nada de la persona (RN-CAR-01). Los acuerdos generan tareas y al cerrar se guarda la foto.
 */
export function TalentReviewsTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (msg: string) => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [reviews, setReviews] = useState<TalentReview[]>([])
  const [questionnaires, setQuestionnaires] = useState<Questionnaire[]>([])
  const [units, setUnits] = useState<Option[]>([])
  const [form, setForm] = useState({ name: '', org_unit_id: '', potential_questionnaire_id: '', scheduled_on: '' })
  const [members, setMembers] = useState<Person[]>([])
  const [member, setMember] = useState<Person | null>(null)
  const [open, setOpen] = useState<TalentReview | null>(null)
  const [box, setBox] = useState<NineBox | null>(null)
  const [qForm, setQForm] = useState({ name: '', criteria: '', low_cutoff: '2.5', high_cutoff: '4', scale_max: '5' })

  const load = useCallback(async () => {
    try {
      setReviews((await api.get<{ data: TalentReview[] }>('/talent-reviews')).data)
      setQuestionnaires((await api.get<{ data: Questionnaire[] }>('/potential-questionnaires')).data)
    } catch (e) { onError(e) }
  }, [onError])

  useEffect(() => { void load() }, [load])
  useEffect(() => { loadOptions('/org-units').then(setUnits).catch(onError) }, [onError])

  const openReview = async (id: string) => {
    try {
      setOpen((await api.get<{ data: TalentReview }>(`/talent-reviews/${id}`)).data)
      setBox((await api.get<{ data: NineBox }>(`/talent-reviews/${id}/nine-box`)).data)
    } catch (e) { onError(e) }
  }

  const create = async () => {
    try {
      const r = await api.post<{ data: TalentReview }>('/talent-reviews', {
        name: form.name, org_unit_id: form.org_unit_id || undefined, potential_questionnaire_id: form.potential_questionnaire_id || undefined,
        scheduled_on: form.scheduled_on || undefined, participant_user_ids: members.map((m) => m.id),
      })
      setForm({ name: '', org_unit_id: '', potential_questionnaire_id: '', scheduled_on: '' }); setMembers([])
      onDone(t('car.review_created')); await load(); await openReview(r.data.id)
    } catch (e) { onError(e) }
  }

  const createQuestionnaire = async () => {
    try {
      const criteria = qForm.criteria.split('\n').map((l) => l.trim()).filter(Boolean).map((l, i) => {
        const [label, weight] = l.split('|')
        return { key: `c${i + 1}`, label: (label ?? '').trim(), weight: Number(weight ?? 1) || 1 }
      })
      await api.post('/potential-questionnaires', { name: qForm.name, criteria, low_cutoff: qForm.low_cutoff, high_cutoff: qForm.high_cutoff, scale_max: Number(qForm.scale_max) })
      setQForm({ name: '', criteria: '', low_cutoff: '2.5', high_cutoff: '4', scale_max: '5' }); onDone(t('car.questionnaire_created')); await load()
    } catch (e) { onError(e) }
  }

  const transition = async (a: string) => {
    if (!open) return
    try {
      const summary = a === 'close' ? await askText(t('car.prompt_summary')) : ''
      if (summary === null) return
      const body = summary ? { summary } : {}
      await api.post(`/talent-reviews/${open.id}/${a}`, body)
      onDone(t('car.done')); await load(); await openReview(open.id)
    } catch (e) { onError(e) }
  }

  const questionnaire = questionnaires.find((q) => q.id === open?.potential_questionnaire_id) ?? null

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('careers.talent_reviews.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('car.review_new')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <div><label className="form-label" htmlFor="tr-name">{t('car.name')}</label><input id="tr-name" className="form-control" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="tr-unit">{t('car.org_unit')}</label>
              <select id="tr-unit" className="form-control" value={form.org_unit_id} onChange={(e) => setForm({ ...form, org_unit_id: e.target.value })}>
                <option value="">{t('car.all')}</option>
                {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="tr-q">{t('car.questionnaire')}</label>
              <select id="tr-q" className="form-control" value={form.potential_questionnaire_id} onChange={(e) => setForm({ ...form, potential_questionnaire_id: e.target.value })}>
                <option value="">{t('car.questionnaire_none')}</option>
                {questionnaires.filter((q) => q.status === 'active').map((q) => <option key={q.id} value={q.id}>{q.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="tr-date">{t('car.scheduled_on')}</label><input id="tr-date" type="date" className="form-control" value={form.scheduled_on} onChange={(e) => setForm({ ...form, scheduled_on: e.target.value })} /></div>
          </div>
          <div style={{ display: 'flex', gap: 8, alignItems: 'end', flexWrap: 'wrap' }}>
            <PersonPicker label={t('car.participant')} value={member} onChange={setMember} search={searchActiveUsers} hint={t('car.participant_hint')} />
            <button type="button" className="btn" disabled={!member} onClick={() => { if (member && !members.some((m) => m.id === member.id)) setMembers([...members, member]); setMember(null) }}>{t('car.participant_add')}</button>
          </div>
          {members.length > 0 && <p className="sub2">{members.map((m) => m.name).join(', ')}</p>}
          <div><button type="button" className="btn btn-primary" disabled={!form.name} onClick={() => void create()}>{t('car.review_create')}</button></div>
        </section>
      )}

      {reviews.length === 0 ? <EmptyState title={t('car.reviews_empty_title')} text={t('car.reviews_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('car.name')}</th><th>{t('car.org_unit')}</th><th>{t('car.scheduled_on')}</th><th>{t('car.status')}</th><th /></tr></thead>
          <tbody>
            {reviews.map((r) => (
              <tr key={r.id}>
                <td>{r.name}</td>
                <td>{r.org_unit_name ?? t('car.all')}</td>
                <td>{r.scheduled_on ? formatDate(locale, r.scheduled_on) : '—'}</td>
                <td><StatusBadge tone={REVIEW_TONE[r.status]}>{t(`car.review_status_${r.status}`)}</StatusBadge></td>
                <td><button type="button" className="btn btn-sm" onClick={() => void openReview(r.id)}>{t('car.open')}</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {open && box && (
        <ReviewDetail review={open} box={box} questionnaire={questionnaire} onError={onError} onTransition={transition} onReload={() => openReview(open.id)} onClose={() => { setOpen(null); setBox(null) }} />
      )}

      {can('careers.talent_reviews.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('car.questionnaires')}</h2>
          {questionnaires.map((q) => (
            <p key={q.id}>{q.name} · {q.criteria.map((c) => `${c.label} (${c.weight})`).join(', ')} · {t('car.cutoffs', { low: q.low_cutoff, high: q.high_cutoff, max: q.scale_max })}
              {' '}<StatusBadge tone={q.status === 'active' ? 'ok' : 'gr'}>{t(`car.path_status_${q.status}`)}</StatusBadge></p>
          ))}
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <div><label className="form-label" htmlFor="pq-name">{t('car.name')}</label><input id="pq-name" className="form-control" value={qForm.name} onChange={(e) => setQForm({ ...qForm, name: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="pq-max">{t('car.scale_max')}</label><input id="pq-max" inputMode="numeric" className="form-control" value={qForm.scale_max} onChange={(e) => setQForm({ ...qForm, scale_max: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="pq-low">{t('car.low_cutoff')}</label><input id="pq-low" inputMode="decimal" className="form-control" value={qForm.low_cutoff} onChange={(e) => setQForm({ ...qForm, low_cutoff: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="pq-high">{t('car.high_cutoff')}</label><input id="pq-high" inputMode="decimal" className="form-control" value={qForm.high_cutoff} onChange={(e) => setQForm({ ...qForm, high_cutoff: e.target.value })} /></div>
          </div>
          <label className="form-label" htmlFor="pq-crit">{t('car.criteria_hint')}</label>
          <textarea id="pq-crit" className="form-control" rows={3} value={qForm.criteria} onChange={(e) => setQForm({ ...qForm, criteria: e.target.value })} />
          <div><button type="button" className="btn" disabled={!qForm.name || !qForm.criteria} onClick={() => void createQuestionnaire()}>{t('car.questionnaire_create')}</button></div>
        </section>
      )}
    </div>
  )
}

function ReviewDetail({ review, box, questionnaire, onError, onTransition, onReload, onClose }: {
  review: TalentReview; box: NineBox; questionnaire: Questionnaire | null; onError: (e: unknown) => void
  onTransition: (a: string) => Promise<void>; onReload: () => Promise<void>; onClose: () => void
}) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [person, setPerson] = useState<Person | null>(null)
  const [answers, setAnswers] = useState<Record<string, string>>({})
  const [potential, setPotential] = useState({ score: '2', basis: '' })
  const [override, setOverride] = useState({ value: '', reason: '' })
  const [selected, setSelected] = useState<Placement | null>(null)
  const [agreement, setAgreement] = useState({ description: '', due_on: '' })
  const [owner, setOwner] = useState<Person | null>(null)
  const editable = review.status !== 'closed' && can('careers.talent_reviews.update')

  const place = async () => {
    if (!person) return
    try {
      const body: Record<string, unknown> = { employment_id: person.id }
      if (questionnaire) body.potential_answers = Object.fromEntries(Object.entries(answers).map(([k, v]) => [k, Number(v)]))
      else { body.potential_score = Number(potential.score); body.potential_basis = potential.basis }
      if (override.value) { body.performance_override = Number(override.value); body.override_reason = override.reason }
      await api.post(`/talent-reviews/${review.id}/placements`, body)
      setPerson(null); setAnswers({}); setOverride({ value: '', reason: '' }); await onReload()
    } catch (e) { onError(e) }
  }

  const addAgreement = async () => {
    if (!owner) return
    try {
      await api.post(`/talent-reviews/${review.id}/agreements`, { description: agreement.description, owner_user_id: owner.id, due_on: agreement.due_on || undefined })
      setAgreement({ description: '', due_on: '' }); setOwner(null); await onReload()
    } catch (e) { onError(e) }
  }

  return (
    <section className="card" style={{ padding: 16, display: 'grid', gap: 12 }} aria-label={review.name}>
      <h2>{review.name} <StatusBadge tone={REVIEW_TONE[review.status]}>{t(`car.review_status_${review.status}`)}</StatusBadge></h2>
      <p className="sub2">{t('car.participants', { names: review.participants.map((p) => `${p.name ?? ''} (${t(`car.role_${p.role}`)})`).join(', ') })}</p>
      <Notice tone="info">{box.notice}</Notice>
      {box.from_snapshot && <p className="sub2">{t('car.from_snapshot')}</p>}

      <div role="grid" aria-label={t('car.nine_box')} style={{ display: 'grid', gridTemplateColumns: 'auto repeat(3, 1fr)', gap: 4 }}>
        {[3, 2, 1].map((pot) => (
          <div key={pot} role="row" style={{ display: 'contents' }}>
            <div role="rowheader" className="sub2" style={{ alignSelf: 'center' }}>{t(`car.potential_${pot}`)}</div>
            {box.cells.filter((c) => c.potential === pot).map((c) => (
              <div key={c.cell} role="gridcell" className="card" style={{ padding: 8, minHeight: 80 }}>
                <strong>{c.label}</strong>
                <ul style={{ margin: 0, paddingLeft: 16 }}>
                  {c.people.map((p) => <li key={p.id}><button type="button" className="btn-link" onClick={() => setSelected(p)}>{p.name}</button></li>)}
                </ul>
              </div>
            ))}
          </div>
        ))}
        <div />
        {[1, 2, 3].map((perf) => <div key={perf} className="sub2" style={{ textAlign: 'center' }}>{t(`car.performance_${perf}`)}</div>)}
      </div>
      {box.no_performance_data.length > 0 && <p>{t('car.no_performance_data', { names: box.no_performance_data.map((p) => p.name).join(', ') })}</p>}
      {(box.pending ?? []).length > 0 && <p className="sub2">{t('car.pending_people', { names: (box.pending ?? []).map((p) => p.name).join(', ') })}</p>}

      {selected && (
        <div className="card" style={{ padding: 12 }}>
          <h3>{selected.name}</h3>
          <p>{t('car.assessed_by', { name: selected.assessed_by_name ?? '—', date: selected.assessed_at ? formatDate(locale, selected.assessed_at) : '—' })}</p>
          <Explanation title={t('car.performance_explanation')} data={selected.performance_explanation} />
          <Explanation title={t('car.potential_explanation')} data={selected.potential_explanation} />
          {selected.override_reason && <p>{t('car.override_reason', { reason: selected.override_reason })}</p>}
          <button type="button" className="btn btn-sm" onClick={() => setSelected(null)}>{t('car.close_panel')}</button>
        </div>
      )}

      {editable && (
        <div style={{ display: 'grid', gap: 8 }}>
          <h3>{t('car.place')}</h3>
          <PersonPicker label={t('car.employee')} value={person} onChange={setPerson} search={searchEmployments} />
          {questionnaire ? questionnaire.criteria.map((c) => (
            <div key={c.key}><label className="form-label" htmlFor={`pa-${c.key}`}>{t('car.criterion_of', { label: c.label, max: questionnaire.scale_max })}</label>
              <input id={`pa-${c.key}`} inputMode="numeric" className="form-control" value={answers[c.key] ?? ''} onChange={(e) => setAnswers({ ...answers, [c.key]: e.target.value })} /></div>
          )) : (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <div><label className="form-label" htmlFor="pa-score">{t('car.potential')}</label>
                <select id="pa-score" className="form-control" value={potential.score} onChange={(e) => setPotential({ ...potential, score: e.target.value })}>
                  {[1, 2, 3].map((v) => <option key={v} value={v}>{t(`car.potential_${v}`)}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor="pa-basis">{t('car.potential_basis')}</label><input id="pa-basis" className="form-control" value={potential.basis} onChange={(e) => setPotential({ ...potential, basis: e.target.value })} /></div>
            </div>
          )}
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <div><label className="form-label" htmlFor="pa-ov">{t('car.performance_override')}</label>
              <select id="pa-ov" className="form-control" value={override.value} onChange={(e) => setOverride({ ...override, value: e.target.value })}>
                <option value="">{t('car.override_none')}</option>
                {[1, 2, 3].map((v) => <option key={v} value={v}>{t(`car.performance_${v}`)}</option>)}
              </select></div>
            {override.value && <div><label className="form-label" htmlFor="pa-ovr">{t('car.override_reason_label')}</label><input id="pa-ovr" className="form-control" value={override.reason} onChange={(e) => setOverride({ ...override, reason: e.target.value })} /></div>}
          </div>
          <div><button type="button" className="btn btn-primary" disabled={!person} onClick={() => void place()}>{t('car.place_button')}</button></div>
        </div>
      )}

      <h3>{t('car.agreements')}</h3>
      {review.agreements.length === 0 ? <p className="sub2">{t('car.agreements_empty')}</p> : (
        <ul>{review.agreements.map((a) => <li key={a.id}>{a.description} · {a.owner_name}{a.due_on && <> · {formatDate(locale, a.due_on)}</>}{a.task_status && <> · {t(`car.task_${a.task_status}`)}</>}</li>)}</ul>
      )}
      {review.status === 'in_session' && can('careers.talent_reviews.update') && (
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <div><label className="form-label" htmlFor="ag-desc">{t('car.description')}</label><input id="ag-desc" className="form-control" value={agreement.description} onChange={(e) => setAgreement({ ...agreement, description: e.target.value })} /></div>
          <PersonPicker label={t('car.owner')} value={owner} onChange={setOwner} search={searchActiveUsers} />
          <div><label className="form-label" htmlFor="ag-due">{t('car.due_on')}</label><input id="ag-due" type="date" className="form-control" value={agreement.due_on} onChange={(e) => setAgreement({ ...agreement, due_on: e.target.value })} /></div>
          <button type="button" className="btn" disabled={!agreement.description || !owner} onClick={() => void addAgreement()}>{t('car.agreement_add')}</button>
        </div>
      )}
      {review.summary && <p>{t('car.summary', { text: review.summary })}</p>}
      <div style={{ display: 'flex', gap: 8 }}>
        {review.allowed_actions.filter((a) => can(`careers.talent_reviews.${a === 'close' ? 'close' : 'update'}`)).map((a) => (
          <button key={a} type="button" className="btn btn-primary" onClick={() => void onTransition(a)}>{t(`car.review_action_${a}`)}</button>
        ))}
        <button type="button" className="btn" onClick={onClose}>{t('car.close_panel')}</button>
      </div>
    </section>
  )
}

/** Datos de la explicación que se muestran (los identificadores internos no). */
const EXPLANATION_KEYS = ['source', 'cycle_name', 'calibrated', 'result', 'scale_min', 'scale_max', 'position_pct', 'low_cutoff_pct', 'high_cutoff_pct',
  'questionnaire_name', 'weighted_average', 'low_cutoff', 'high_cutoff', 'proposed_score', 'basis', 'reason'] as const

/** Explicación del puntaje tal como la entrega la API (fuente, posición en la escala, cortes y criterios). */
function Explanation({ title, data }: { title: string; data: Record<string, unknown> | null }) {
  const { t } = useT()
  if (!data) return <p>{title}: {t('car.no_data')}</p>
  const value = (k: string, v: unknown): string => {
    if (k === 'source') return t(`car.source_${String(v)}`)
    if (typeof v === 'boolean') return t(v ? 'car.yes' : 'car.no')
    return String(v)
  }
  return (
    <details>
      <summary>{title}</summary>
      <dl style={{ display: 'grid', gridTemplateColumns: 'auto 1fr', gap: '2px 12px' }}>
        {EXPLANATION_KEYS.filter((k) => data[k] !== undefined && data[k] !== null).map((k) => (
          <div key={k} style={{ display: 'contents' }}><dt className="sub2">{t(`car.expl_${k}`)}</dt><dd>{value(k, data[k])}</dd></div>
        ))}
      </dl>
    </details>
  )
}
