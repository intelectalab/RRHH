'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { CYCLE_TONE, KINDS, type CalibrationSession, type Distribution, type Participant, type Progress, type RatingScale, type ReviewCycle, type ReviewTemplate } from './performance'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type Option = { id: string; name?: string | null; person_name?: string | null; employee_code?: string }

const NEEDS_REASON = new Set(['cancel'])

/**
 * Talento → Evaluaciones (DES-1, DES-2, DES-5). Campañas con su población, su avance y sus acciones (ME-25);
 * biblioteca de formularios y escalas versionados; calibración por unidad con ajustes justificados y distribución.
 * Pesos, resultados y validaciones los calcula la API; aquí se muestran.
 */
export function ReviewCyclesScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node } = useToast()
  const [tab, setTab] = useState('cycles')
  const items = [
    { id: 'cycles', label: t('des.tab_cycles'), content: <Cycles toast={toast} /> },
    ...(can('performance.review_templates.update') || can('performance.cycles.view') ? [{ id: 'forms', label: t('des.tab_forms'), content: <Forms toast={toast} /> }] : []),
    ...(can('performance.reviews.calibrate') ? [{ id: 'calibration', label: t('des.tab_calibration'), content: <Calibration toast={toast} /> }] : []),
  ]
  return (
    <>
      <PageHeader title={t('des.title')} sub={t('des.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs items={items} value={items.some((i) => i.id === tab) ? tab : 'cycles'} onChange={setTab} label={t('des.title')} />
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

function Cycles({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const fail = useFail(toast)
  const [rows, setRows] = useState<ReviewCycle[] | null>(null)
  const [templates, setTemplates] = useState<ReviewTemplate[]>([])
  const [units, setUnits] = useState<Option[]>([])
  const [goalCycles, setGoalCycles] = useState<Option[]>([])
  const [selected, setSelected] = useState<string | null>(null)
  const empty = { name: '', kind: 'd180', period_start: '', period_end: '', evaluation_due_on: '', review_template_id: '', org_unit_id: '', goal_cycle_id: '', self_weight: '', manager_weight: '', peer_weight: '', report_weight: '', other_weight: '' }
  const [form, setForm] = useState(empty)

  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: ReviewCycle[] }>('/review-cycles')).data) } catch { setRows([]) }
  }, [])
  useEffect(() => { void load() }, [load])
  useEffect(() => {
    void api.get<{ data: ReviewTemplate[] }>('/review-templates').then((r) => setTemplates(r.data.filter((x) => x.status === 'published'))).catch(() => setTemplates([]))
    void api.get<{ data: Option[] }>('/org-units').then((r) => setUnits(r.data)).catch(() => setUnits([]))
    // OKR-5 · Ciclo de objetivos cuyo cumplimiento alimenta la sección «objetivos» del formulario.
    void api.get<{ data: Option[] }>('/goal-cycles').then((r) => setGoalCycles(r.data)).catch(() => setGoalCycles([]))
  }, [])

  const create = async () => {
    try {
      const body: Record<string, unknown> = { name: form.name, kind: form.kind, period_start: form.period_start, period_end: form.period_end, review_template_id: form.review_template_id }
      if (form.evaluation_due_on) body.evaluation_due_on = form.evaluation_due_on
      if (form.org_unit_id) body.population_filters = { org_unit_ids: [form.org_unit_id] }
      if (form.goal_cycle_id) body.goal_cycle_id = form.goal_cycle_id
      for (const k of ['self_weight', 'manager_weight', 'peer_weight', 'report_weight', 'other_weight'] as const) if (form[k] !== '') body[k] = form[k]
      const r = await api.post<{ data: ReviewCycle }>('/review-cycles', body)
      setForm(empty)
      toast(t('des.created'))
      await load()
      setSelected(r.data.id)
    } catch (e) { fail(e) }
  }

  const field = (k: keyof typeof form, label: string, type = 'text') => (
    <div><label className="form-label" htmlFor={`dc-${k}`}>{label}</label>
      <input id={`dc-${k}`} type={type} inputMode={k.endsWith('weight') ? 'decimal' : undefined} className="form-control" value={form[k]} onChange={(e) => setForm({ ...form, [k]: e.target.value })} /></div>
  )

  if (selected) return <CycleDetail id={selected} toast={toast} onBack={() => { setSelected(null); void load() }} />
  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('performance.cycles.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2 className="h6">{t('des.new_cycle')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            {field('name', t('des.name'))}
            <div><label className="form-label" htmlFor="dc-kind">{t('des.kind')}</label>
              <select id="dc-kind" className="form-control" value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })}>
                {KINDS.map((k) => <option key={k} value={k}>{t(`des.kind_${k}`)}</option>)}
              </select></div>
            {field('period_start', t('des.period_start'), 'date')}
            {field('period_end', t('des.period_end'), 'date')}
            {field('evaluation_due_on', t('des.due_on'), 'date')}
            <div><label className="form-label" htmlFor="dc-tpl">{t('des.template')}</label>
              <select id="dc-tpl" className="form-control" value={form.review_template_id} onChange={(e) => setForm({ ...form, review_template_id: e.target.value })}>
                <option value="">{t('des.choose')}</option>
                {templates.map((x) => <option key={x.id} value={x.id}>{`${x.name} · v${x.version}`}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="dc-unit">{t('des.population_unit')}</label>
              <select id="dc-unit" className="form-control" value={form.org_unit_id} onChange={(e) => setForm({ ...form, org_unit_id: e.target.value })}>
                <option value="">{t('des.all_units')}</option>
                {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="dc-goals">{t('des.goal_cycle')}</label>
              <select id="dc-goals" className="form-control" value={form.goal_cycle_id} onChange={(e) => setForm({ ...form, goal_cycle_id: e.target.value })}>
                <option value="">{t('des.goal_cycle_by_period')}</option>
                {goalCycles.map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}
              </select></div>
          </div>
          <p className="sub2">{t('des.weights_hint')}</p>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            {field('self_weight', t('des.rel_self'))}{field('manager_weight', t('des.rel_manager'))}{field('peer_weight', t('des.rel_peer'))}
            {field('report_weight', t('des.rel_direct_report'))}{field('other_weight', t('des.rel_other'))}
          </div>
          <div><button type="button" className="btn btn-primary" disabled={!form.name || !form.review_template_id} onClick={() => void create()}>{t('des.create')}</button></div>
        </section>
      )}
      <section className="card">
        {rows === null ? <span className="esq" style={{ width: 240 }} /> : rows.length === 0 ? <EmptyState title={t('des.empty_title')} text={t('des.empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th scope="col">{t('des.name')}</th><th scope="col">{t('des.kind')}</th><th scope="col">{t('des.period')}</th><th scope="col">{t('des.col_progress')}</th><th scope="col">{t('des.col_status')}</th><th scope="col"><span className="visually-hidden">{t('des.open')}</span></th></tr></thead>
              <tbody>
                {rows.map((c) => (
                  <tr key={c.id}>
                    <td>{c.name}<div className="sub2">{c.review_template_name}</div></td>
                    <td>{t(`des.kind_${c.kind}`)}</td>
                    <td className="nowrap">{formatDate(locale, c.period_start)} – {formatDate(locale, c.period_end)}</td>
                    <td>{t('des.progress_short', { done: c.counts.reviews_submitted, total: c.counts.reviews, people: c.counts.participants })}</td>
                    <td><span className={`st ${CYCLE_TONE[c.status]}`}>{t(`des.status_${c.status}`)}</span></td>
                    <td><button type="button" className="btn btn-ter btn-sm" onClick={() => setSelected(c.id)}>{t('des.open')}</button></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </div>
  )
}

function CycleDetail({ id, toast, onBack }: { id: string; toast: Toast; onBack: () => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const fail = useFail(toast)
  const [cycle, setCycle] = useState<ReviewCycle | null>(null)
  const [people, setPeople] = useState<Participant[]>([])
  const [progress, setProgress] = useState<Progress | null>(null)
  const [employments, setEmployments] = useState<Option[]>([])
  const [adding, setAdding] = useState('')

  const load = useCallback(async () => {
    try {
      const c = (await api.get<{ data: ReviewCycle }>(`/review-cycles/${id}`)).data
      setCycle(c)
      setPeople((await api.get<{ data: Participant[] }>(`/review-cycles/${id}/participants`)).data)
      setProgress(c.status === 'draft' ? null : (await api.get<{ data: Progress }>(`/review-cycles/${id}/progress`)).data)
    } catch (e) { fail(e) }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id])
  useEffect(() => { void load() }, [load])
  useEffect(() => {
    if (can('performance.cycles.update')) void api.get<{ data: Option[] }>('/employments?filter[status]=active&sort=person_name&per_page=100').then((r) => setEmployments(r.data)).catch(() => setEmployments([]))
  }, [can])

  const act = async (path: string, body: Record<string, unknown> = {}) => {
    try {
      await api.post(path, body)
      toast(t('des.done'))
      await load()
    } catch (e) { fail(e) }
  }
  const withReason = (path: string) => {
    const reason = window.prompt(t('des.reason_prompt')) ?? ''
    if (reason.trim() !== '') void act(path, { reason })
  }

  const feedback = (participantId: string) => {
    const notes = window.prompt(t('des.feedback_prompt'))
    if (notes === null) return
    void act(`/review-cycle-participants/${participantId}/feedback-meeting`, { held_at: new Date().toISOString(), notes })
  }

  if (!cycle) return <span className="esq" style={{ width: 240 }} />
  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <div><button type="button" className="btn btn-ter btn-sm" onClick={onBack}>{t('des.back')}</button></div>
      <section className="card" style={{ padding: 16 }}>
        <h2 className="h5">{cycle.name} <span className={`st ${CYCLE_TONE[cycle.status]}`}>{t(`des.status_${cycle.status}`)}</span></h2>
        <p className="sub2">{t(`des.kind_${cycle.kind}`)} · {formatDate(locale, cycle.period_start)} – {formatDate(locale, cycle.period_end)}
          {cycle.evaluation_due_on && <> · {t('des.due_on')}: {formatDate(locale, cycle.evaluation_due_on)}</>}</p>
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          {cycle.status === 'draft' && can('performance.cycles.update') && <button type="button" className="btn btn-sec btn-sm" onClick={() => void act(`/review-cycles/${id}/populate`)}>{t('des.populate')}</button>}
          {can('performance.cycles.create') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void act(`/review-cycles/${id}/clone`)}>{t('des.clone')}</button>}
          {cycle.allowed_actions.map((a) => (
            <button key={a} type="button" className={a === 'cancel' ? 'btn btn-ter btn-sm' : 'btn btn-primary btn-sm'}
              onClick={() => (NEEDS_REASON.has(a) ? withReason(`/review-cycles/${id}/${a}`) : void act(`/review-cycles/${id}/${a}`))}>{t(`des.action_${a.replace('-', '_')}`)}</button>
          ))}
        </div>
      </section>
      {progress && (
        <section className="card" style={{ padding: 16 }}>
          <h3 className="h6">{t('des.progress_title', { percent: progress.total.percent })}</h3>
          {progress.overdue && <Notice tone="warn">{t('des.overdue_notice', { days: progress.grace_days })}</Notice>}
          <table className="table">
            <thead><tr><th scope="col">{t('des.col_unit')}</th><th scope="col">{t('des.col_people')}</th><th scope="col">{t('des.col_progress')}</th></tr></thead>
            <tbody>{progress.by_org_unit.map((u) => <tr key={u.org_unit_id ?? 'none'}><td>{u.org_unit_name ?? '—'}</td><td>{u.participants}</td><td>{t('des.percent', { done: u.submitted, total: u.reviews, percent: u.percent })}</td></tr>)}</tbody>
          </table>
        </section>
      )}
      <section className="card" style={{ padding: 16 }}>
        <h3 className="h6">{t('des.participants', { count: cycle.counts.participants })}</h3>
        {['draft', 'in_progress'].includes(cycle.status) && can('performance.cycles.update') && (
          <div style={{ display: 'flex', gap: 8, marginBottom: 8 }}>
            <label className="visually-hidden" htmlFor="dc-add">{t('des.add_person')}</label>
            <select id="dc-add" className="form-control" style={{ maxWidth: 320 }} value={adding} onChange={(e) => setAdding(e.target.value)}>
              <option value="">{t('des.add_person')}</option>
              {employments.map((e) => <option key={e.id} value={e.id}>{`${e.person_name ?? ''} · ${e.employee_code ?? ''}`}</option>)}
            </select>
            <button type="button" className="btn btn-sec btn-sm" disabled={!adding} onClick={() => { void act(`/review-cycles/${id}/participants`, { employment_id: adding }); setAdding('') }}>{t('des.add')}</button>
          </div>
        )}
        {people.length === 0 ? <EmptyState title={t('des.no_people_title')} text={t('des.no_people_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th scope="col">{t('des.col_person')}</th><th scope="col">{t('des.col_unit')}</th><th scope="col">{t('des.col_manager')}</th><th scope="col">{t('des.col_progress')}</th><th scope="col">{t('des.col_result')}</th><th scope="col">{t('des.col_status')}</th><th scope="col" /></tr></thead>
              <tbody>
                {people.map((p) => (
                  <tr key={p.id}>
                    <td>{p.person_name}<div className="sub2">{p.employee_code}{p.is_manual && ` · ${t('des.manual')}`}</div></td>
                    <td>{p.org_unit_name ?? '—'}</td>
                    <td>{p.manager_name ?? '—'}</td>
                    <td>{t('des.progress_short_person', { done: p.progress.submitted, total: p.progress.reviews })}</td>
                    <td>{p.calibrated_score ?? p.final_score ?? '—'}{(p.calibrated_rating_label ?? p.final_rating_label) && <div className="sub2">{p.calibrated_rating_label ?? p.final_rating_label}</div>}</td>
                    <td>{t(`des.pstatus_${p.status}`)}{p.exclusion_reason && <div className="sub2">{p.exclusion_reason}</div>}</td>
                    <td>{p.allowed_actions.filter((a) => a === 'exclude' || a === 'include').map((a) => (
                      <button key={a} type="button" className="btn btn-ter btn-sm" onClick={() => (a === 'exclude' ? withReason(`/review-cycle-participants/${p.id}/exclude`) : void act(`/review-cycle-participants/${p.id}/include`))}>{t(`des.action_${a.replace('-', '_')}`)}</button>
                    ))}
                    {p.allowed_actions.includes('feedback-meeting') && can('performance.reviews.share') && (
                      <button type="button" className="btn btn-ter btn-sm" onClick={() => feedback(p.id)}>{t('des.register_feedback')}</button>
                    )}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </div>
  )
}

function Forms({ toast }: { toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const fail = useFail(toast)
  const editable = can('performance.review_templates.update')
  const [templates, setTemplates] = useState<ReviewTemplate[]>([])
  const [scales, setScales] = useState<RatingScale[]>([])
  const [scale, setScale] = useState({ name: '', levels: '1 No cumple\n2 Cumple parcialmente\n3 Cumple\n4 Supera\n5 Excepcional' })
  const [tpl, setTpl] = useState({ name: '', rating_scale_id: '', profile_weight: '60', questions_weight: '40', questions: '¿Cumplió sus metas del periodo?', comment: true })

  const load = useCallback(async () => {
    try {
      setTemplates((await api.get<{ data: ReviewTemplate[] }>('/review-templates')).data)
      setScales((await api.get<{ data: RatingScale[] }>('/rating-scales')).data)
    } catch { setTemplates([]) }
  }, [])
  useEffect(() => { void load() }, [load])

  const run = async (fn: () => Promise<unknown>) => {
    try { await fn(); toast(t('des.done')); await load() } catch (e) { fail(e) }
  }
  const createScale = () => run(async () => {
    const levels = scale.levels.split('\n').map((l) => l.trim()).filter(Boolean).map((l) => { const [v, ...rest] = l.split(' '); return { value: v, label: rest.join(' ') } })
    const values = levels.map((l) => l.value)
    await api.post('/rating-scales', { name: scale.name, min_value: values[0], max_value: values[values.length - 1], levels })
    setScale({ ...scale, name: '' })
  })
  const createTemplate = () => run(async () => {
    const sections = [
      { title: t('des.section_competencies'), kind: 'competencies', weight: tpl.profile_weight || null, competencies_from_job_profile: true },
      { title: t('des.section_goals'), kind: 'questions', weight: tpl.questions_weight || null, questions: tpl.questions.split('\n').map((q) => q.trim()).filter(Boolean).map((text) => ({ text, kind: 'rating' })) },
      ...(tpl.comment ? [{ title: t('des.section_summary'), kind: 'summary', questions: [{ text: t('des.general_comment'), kind: 'text', is_required: false }] }] : []),
    ]
    await api.post('/review-templates', { name: tpl.name, rating_scale_id: tpl.rating_scale_id || null, sections })
    setTpl({ ...tpl, name: '' })
  })

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <section className="card">
        <h2 className="h6" style={{ padding: '12px 16px 0' }}>{t('des.templates')}</h2>
        {templates.length === 0 ? <EmptyState title={t('des.no_templates_title')} text={t('des.no_templates_text')} /> : (
          <table className="table">
            <thead><tr><th scope="col">{t('des.name')}</th><th scope="col">{t('des.version')}</th><th scope="col">{t('des.col_status')}</th><th scope="col" /></tr></thead>
            <tbody>{templates.map((x) => (
              <tr key={x.id}>
                <td>{x.name}{x.in_use && <div className="sub2">{t('des.in_use')}</div>}</td>
                <td>{`v${x.version}`}</td>
                <td>{t(`des.tstatus_${x.status}`)}</td>
                <td>{editable && x.allowed_actions.map((a) => <button key={a} type="button" className="btn btn-ter btn-sm" onClick={() => void run(() => api.post(`/review-templates/${x.id}/${a}`))}>{t(`des.taction_${a.replace('-', '_')}`)}</button>)}</td>
              </tr>
            ))}</tbody>
          </table>
        )}
      </section>
      {editable && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2 className="h6">{t('des.new_template')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <div><label className="form-label" htmlFor="df-name">{t('des.name')}</label><input id="df-name" className="form-control" value={tpl.name} onChange={(e) => setTpl({ ...tpl, name: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="df-scale">{t('des.scale')}</label>
              <select id="df-scale" className="form-control" value={tpl.rating_scale_id} onChange={(e) => setTpl({ ...tpl, rating_scale_id: e.target.value })}>
                <option value="">{t('des.choose')}</option>
                {scales.filter((s) => s.status === 'active').map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="df-pw">{t('des.weight_competencies')}</label><input id="df-pw" inputMode="decimal" className="form-control" value={tpl.profile_weight} onChange={(e) => setTpl({ ...tpl, profile_weight: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="df-qw">{t('des.weight_goals')}</label><input id="df-qw" inputMode="decimal" className="form-control" value={tpl.questions_weight} onChange={(e) => setTpl({ ...tpl, questions_weight: e.target.value })} /></div>
          </div>
          <div><label className="form-label" htmlFor="df-q">{t('des.questions_lines')}</label><textarea id="df-q" className="form-control" rows={3} value={tpl.questions} onChange={(e) => setTpl({ ...tpl, questions: e.target.value })} /></div>
          <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}><input type="checkbox" checked={tpl.comment} onChange={(e) => setTpl({ ...tpl, comment: e.target.checked })} />{t('des.with_comment')}</label>
          <p className="sub2">{t('des.template_hint')}</p>
          <div><button type="button" className="btn btn-primary" disabled={!tpl.name} onClick={() => void createTemplate()}>{t('des.create_draft')}</button></div>
        </section>
      )}
      <section className="card">
        <h2 className="h6" style={{ padding: '12px 16px 0' }}>{t('des.scales')}</h2>
        {scales.length === 0 ? <EmptyState title={t('des.no_scales_title')} text={t('des.no_scales_text')} /> : (
          <table className="table">
            <thead><tr><th scope="col">{t('des.name')}</th><th scope="col">{t('des.levels')}</th><th scope="col" /></tr></thead>
            <tbody>{scales.map((s) => (
              <tr key={s.id}>
                <td>{s.name}{s.status === 'archived' && <div className="sub2">{t('des.archived')}</div>}</td>
                <td>{s.levels.map((l) => `${Number(l.value)} ${l.label}`).join(' · ')}</td>
                <td>{editable && s.status === 'active' && <button type="button" className="btn btn-ter btn-sm" onClick={() => void run(() => api.post(`/rating-scales/${s.id}/archive`))}>{t('des.archive')}</button>}</td>
              </tr>
            ))}</tbody>
          </table>
        )}
        {editable && (
          <div style={{ padding: 16, display: 'grid', gap: 8 }}>
            <div><label className="form-label" htmlFor="ds-name">{t('des.new_scale')}</label><input id="ds-name" className="form-control" value={scale.name} onChange={(e) => setScale({ ...scale, name: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="ds-levels">{t('des.levels_lines')}</label><textarea id="ds-levels" className="form-control" rows={5} value={scale.levels} onChange={(e) => setScale({ ...scale, levels: e.target.value })} /></div>
            <div><button type="button" className="btn btn-sec" disabled={!scale.name} onClick={() => void createScale()}>{t('des.create_scale')}</button></div>
          </div>
        )}
      </section>
    </div>
  )
}

function Calibration({ toast }: { toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const fail = useFail(toast)
  const [cycles, setCycles] = useState<ReviewCycle[]>([])
  const [cycleId, setCycleId] = useState('')
  const [sessions, setSessions] = useState<CalibrationSession[]>([])
  const [open, setOpen] = useState<CalibrationSession | null>(null)
  const [groupBy, setGroupBy] = useState<'org_unit' | 'manager'>('org_unit')
  const [distribution, setDistribution] = useState<Distribution | null>(null)
  const [units, setUnits] = useState<Option[]>([])
  const [newSession, setNewSession] = useState({ name: '', org_unit_id: '' })
  const [adjust, setAdjust] = useState<{ participant_id: string; new_score: string; justification: string }>({ participant_id: '', new_score: '', justification: '' })

  useEffect(() => {
    void api.get<{ data: ReviewCycle[] }>('/review-cycles').then((r) => setCycles(r.data.filter((c) => ['calibration', 'results_published', 'closed'].includes(c.status)))).catch(() => setCycles([]))
    void api.get<{ data: Option[] }>('/org-units').then((r) => setUnits(r.data)).catch(() => setUnits([]))
  }, [])
  const load = useCallback(async () => {
    if (!cycleId) return
    try {
      setSessions((await api.get<{ data: CalibrationSession[] }>(`/review-cycles/${cycleId}/calibration-sessions`)).data)
      if (can('performance.reviews.results.view')) setDistribution((await api.get<{ data: Distribution }>(`/review-cycles/${cycleId}/distribution?group_by=${groupBy}`)).data)
    } catch (e) { fail(e) }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [cycleId, groupBy])
  useEffect(() => { void load() }, [load])
  const openSession = async (id: string) => {
    try { setOpen((await api.get<{ data: CalibrationSession }>(`/calibration-sessions/${id}`)).data) } catch (e) { fail(e) }
  }
  const run = async (fn: () => Promise<{ data: CalibrationSession } | unknown>) => {
    try {
      const r = (await fn()) as { data?: CalibrationSession }
      if (r?.data && 'participants' in r.data) setOpen(r.data)
      toast(t('des.done'))
      await load()
    } catch (e) { fail(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <div><label className="form-label" htmlFor="cal-cycle">{t('des.cycle')}</label>
          <select id="cal-cycle" className="form-control" value={cycleId} onChange={(e) => { setCycleId(e.target.value); setOpen(null) }}>
            <option value="">{t('des.choose')}</option>
            {cycles.map((c) => <option key={c.id} value={c.id}>{`${c.name} · ${t(`des.status_${c.status}`)}`}</option>)}
          </select></div>
        {cycleId && (<>
          <div><label className="form-label" htmlFor="cal-name">{t('des.session_name')}</label><input id="cal-name" className="form-control" value={newSession.name} onChange={(e) => setNewSession({ ...newSession, name: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="cal-unit">{t('des.col_unit')}</label>
            <select id="cal-unit" className="form-control" value={newSession.org_unit_id} onChange={(e) => setNewSession({ ...newSession, org_unit_id: e.target.value })}>
              <option value="">{t('des.all_units')}</option>
              {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </select></div>
          <button type="button" className="btn btn-sec" disabled={!newSession.name} onClick={() => void run(() => api.post(`/review-cycles/${cycleId}/calibration-sessions`, { name: newSession.name, org_unit_id: newSession.org_unit_id || null }))}>{t('des.open_session')}</button>
        </>)}
      </section>
      {cycleId && (
        <section className="card">
          {sessions.length === 0 ? <EmptyState title={t('des.no_sessions_title')} text={t('des.no_sessions_text')} /> : (
            <table className="table">
              <thead><tr><th scope="col">{t('des.session_name')}</th><th scope="col">{t('des.col_unit')}</th><th scope="col">{t('des.adjustments')}</th><th scope="col">{t('des.col_status')}</th><th scope="col" /></tr></thead>
              <tbody>{sessions.map((s) => (
                <tr key={s.id}><td>{s.name}</td><td>{s.org_unit_name ?? t('des.all_units')}</td><td>{s.adjustments_count}</td><td>{t(`des.sstatus_${s.status}`)}</td>
                  <td><button type="button" className="btn btn-ter btn-sm" onClick={() => void openSession(s.id)}>{t('des.open')}</button></td></tr>
              ))}</tbody>
            </table>
          )}
        </section>
      )}
      {open && open.participants && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h3 className="h6">{open.name}</h3>
          <p className="sub2">{(open.distribution ?? []).map((d) => `${d.label}: ${d.count}`).join(' · ')}</p>
          <table className="table">
            <thead><tr><th scope="col">{t('des.col_person')}</th><th scope="col">{t('des.col_manager')}</th><th scope="col">{t('des.original')}</th><th scope="col">{t('des.calibrated')}</th></tr></thead>
            <tbody>{open.participants.map((p) => (
              <tr key={p.participant_id}><td>{p.person_name}<div className="sub2">{p.org_unit_name}</div></td><td>{p.manager_name ?? '—'}</td>
                <td>{p.final_score ?? '—'} {p.final_rating_label && <span className="sub2">{p.final_rating_label}</span>}</td>
                <td>{p.calibrated_score ?? '—'} {p.calibrated_rating_label && <span className="sub2">{p.calibrated_rating_label}</span>}</td></tr>
            ))}</tbody>
          </table>
          {open.status !== 'closed' && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
              <div><label className="form-label" htmlFor="adj-p">{t('des.col_person')}</label>
                <select id="adj-p" className="form-control" value={adjust.participant_id} onChange={(e) => setAdjust({ ...adjust, participant_id: e.target.value })}>
                  <option value="">{t('des.choose')}</option>
                  {open.participants.map((p) => <option key={p.participant_id} value={p.participant_id}>{p.person_name}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor="adj-s">{t('des.new_score')}</label><input id="adj-s" inputMode="decimal" className="form-control" value={adjust.new_score} onChange={(e) => setAdjust({ ...adjust, new_score: e.target.value })} /></div>
              <div style={{ flex: 1, minWidth: 240 }}><label className="form-label" htmlFor="adj-j">{t('des.justification')}</label><input id="adj-j" className="form-control" value={adjust.justification} onChange={(e) => setAdjust({ ...adjust, justification: e.target.value })} /></div>
              <button type="button" className="btn btn-primary" disabled={!adjust.participant_id || !adjust.justification} onClick={() => { void run(() => api.post(`/calibration-sessions/${open.id}/adjustments`, adjust)); setAdjust({ participant_id: '', new_score: '', justification: '' }) }}>{t('des.adjust')}</button>
              <button type="button" className="btn btn-ter" onClick={() => void run(() => api.post(`/calibration-sessions/${open.id}/close`))}>{t('des.close_session')}</button>
            </div>
          )}
          {(open.adjustments ?? []).length > 0 && (
            <ul className="sub2">{(open.adjustments ?? []).map((a) => <li key={a.id}>{t('des.adjustment_line', { from: a.previous_score ?? '—', to: a.new_score, reason: a.justification })}</li>)}</ul>
          )}
        </section>
      )}
      {distribution && (
        <section className="card" style={{ padding: 16 }}>
          <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
            <h3 className="h6" style={{ margin: 0 }}>{t('des.distribution')}</h3>
            <label className="visually-hidden" htmlFor="dist-by">{t('des.group_by')}</label>
            <select id="dist-by" className="form-control" style={{ maxWidth: 200 }} value={groupBy} onChange={(e) => setGroupBy(e.target.value as 'org_unit' | 'manager')}>
              <option value="org_unit">{t('des.by_unit')}</option><option value="manager">{t('des.by_manager')}</option>
            </select>
          </div>
          <table className="table">
            <thead><tr><th scope="col">{groupBy === 'manager' ? t('des.col_manager') : t('des.col_unit')}</th><th scope="col">{t('des.col_people')}</th><th scope="col">{t('des.average')}</th><th scope="col">{t('des.distribution')}</th></tr></thead>
            <tbody>{distribution.groups.map((g) => (
              <tr key={g.key ?? 'none'}><td>{g.name ?? '—'}</td><td>{g.participants}</td><td>{g.average ?? '—'}</td><td>{g.distribution.map((d) => `${d.label}: ${d.count}`).join(' · ')}</td></tr>
            ))}</tbody>
          </table>
        </section>
      )}
    </div>
  )
}
