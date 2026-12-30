'use client'

import { useCallback, useEffect, useState } from 'react'
import { api, ApiRequestError } from '@/lib/api'
import { loadFailed, notifyLoadError } from '@/lib/loadErrors'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import type { KnowledgeHit, TicketCategory, TicketFormField, TicketPriority } from '@/modules/selfservice/types'
import { Card } from '@/ui/components/Card'
import { Modal } from '@/ui/components/Modal'
import { SkeletonBlock } from '@/ui/components/Skeleton'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { StatusBadge, Tag } from '@/ui/components/Status'

/**
 * HSD-1 a HSD-7 · Piezas de la mesa de ayuda de RRHH (módulo helpdesk): formulario del tipo y artículos sugeridos
 * en el portal, y la configuración de colas, SLA, respuestas predefinidas, categorías de conocimiento, carga por
 * agente y reportes en la bandeja de RRHH. Todo cálculo (plazos, cumplimiento, promedios) lo hace la API.
 */

export const PRIORITIES: TicketPriority[] = ['low', 'normal', 'high', 'urgent']
export const FIELD_TYPES: TicketFormField['type'][] = ['text', 'textarea', 'number', 'date', 'select', 'checkbox']

export type Queue = {
  id: string; name: string; description: string | null; assignment_mode: 'manual' | 'round_robin'
  supervisor_user_id: string | null; supervisor_name: string | null; is_confidential: boolean; status: 'active' | 'archived'
  members: Array<{ user_id: string; name: string | null }>; open_tickets: number; version: number
}
export type SlaTarget = { priority: TicketPriority; first_response_hours: number; resolution_hours: number }
export type SlaPolicy = {
  id: string; name: string; first_response_hours: number | null; resolution_hours: number | null; business_hours_only: boolean
  warn_before_pct: number; status: 'active' | 'archived'; targets: SlaTarget[]; categories: number
}
export type ResponseTemplate = { id: string; name: string; body: string; ticket_queue_id: string | null; ticket_queue_name: string | null; kb_article_id: string | null; status: 'active' | 'archived' }
export type KbCategory = { id: string; name: string; description: string | null; parent_id: string | null; sort_order: number; status: 'active' | 'archived'; article_count: number }
type Person = { id: string; name: string }
type Toast = (text: string, kind?: 'ok' | 'error') => void

const failMessage = (e: unknown, fallback: string) => (e instanceof ApiRequestError ? e.message : fallback)

/** Personas activas para elegir agentes y supervisores (solo si se pueden ver los usuarios). */
function usePeople(): Person[] {
  const { can } = useSession()
  const [people, setPeople] = useState<Person[]>([])
  useEffect(() => {
    if (!can('identity.users.view')) return
    api.get<{ data: Array<{ id: string; display_name: string }> }>('/users?per_page=100&status=active')
      .then((r) => setPeople(r.data.map((u) => ({ id: u.id, name: u.display_name })))).catch(loadFailed())
  }, [can])
  return people
}

// ── Portal: formulario del tipo y sugerencias ───────────────────────────────────────────────────────

/** HSD-1 · Campos que pide el tipo de solicitud; la validación final es del servidor. */
export function TicketFormFields({ fields, value, onChange }: { fields: TicketFormField[]; value: Record<string, string | boolean>; onChange: (v: Record<string, string | boolean>) => void }) {
  const { t } = useT()
  const set = (k: string, v: string | boolean) => onChange({ ...value, [k]: v })
  return (
    <fieldset className="mt-2">
      {fields.map((f) => {
        const id = `tk-f-${f.key}`
        const label = <label className="form-label mt-2" htmlFor={id}>{f.label}{f.required ? ' *' : ''}</label>
        if (f.type === 'checkbox') {
          return (
            <label key={f.key} className="form-check mt-2">
              <input id={id} type="checkbox" className="form-check-input" checked={value[f.key] === true} onChange={(e) => set(f.key, e.target.checked)} />{' '}{f.label}
            </label>
          )
        }
        if (f.type === 'select') {
          return (
            <div key={f.key}>{label}
              <select id={id} className="form-select" required={f.required} value={String(value[f.key] ?? '')} onChange={(e) => set(f.key, e.target.value)}>
                <option value="">{t('hsd.choose')}</option>
                {f.options.map((o) => <option key={o} value={o}>{o}</option>)}
              </select>
            </div>
          )
        }
        if (f.type === 'textarea') {
          return <div key={f.key}>{label}<textarea id={id} className="form-control" rows={3} maxLength={2000} required={f.required} value={String(value[f.key] ?? '')} onChange={(e) => set(f.key, e.target.value)} /></div>
        }
        return (
          <div key={f.key}>{label}
            <input id={id} className="form-control" type={f.type === 'number' ? 'number' : f.type === 'date' ? 'date' : 'text'} step={f.type === 'number' ? 'any' : undefined}
              maxLength={f.type === 'text' ? 2000 : undefined} required={f.required} value={String(value[f.key] ?? '')} onChange={(e) => set(f.key, e.target.value)} />
          </div>
        )
      })}
    </fieldset>
  )
}

/** HSD-6 · Mientras se escribe el asunto se muestran artículos que el solicitante puede ver. */
export function ArticleSuggestions({ subject, onFound }: { subject: string; onFound: (ids: string[]) => void }) {
  const { t } = useT()
  const [hits, setHits] = useState<KnowledgeHit[]>([])
  const [reading, setReading] = useState<{ id: string; body: string } | null>(null)
  useEffect(() => {
    const text = subject.trim()
    if (text.length < 4) { setHits([]); onFound([]); return }
    const timer = setTimeout(() => {
      api.get<{ data: KnowledgeHit[] }>(`/helpdesk/suggestions?subject=${encodeURIComponent(text)}`)
        .then((r) => { setHits(r.data); onFound(r.data.map((h) => h.id)) }).catch(loadFailed(() => setHits([])))
    }, 400)
    return () => clearTimeout(timer)
  }, [subject, onFound])

  async function read(id: string) {
    if (reading?.id === id) { setReading(null); return }
    try {
      const r = await api.get<{ data: { body: string } }>(`/help/articles/${id}`)
      setReading({ id, body: r.data.body })
    } catch (e) { setReading(null); notifyLoadError(e) }
  }

  if (hits.length === 0) return null
  return (
    <div className="note mt-2" role="status">
      <b>{t('hsd.suggested_title')}</b>
      <ul className="portal-list">
        {hits.map((h) => (
          <li key={h.id}>
            <div className="portal-link">
              <button type="button" className="btn btn-ter btn-sm" aria-expanded={reading?.id === h.id} onClick={() => void read(h.id)}>{h.title}</button>
              {h.kind === 'faq' && <Tag tone="in">{t('hsd.faq')}</Tag>}
              <span className="sub2">{reading?.id === h.id ? reading.body : h.excerpt}</span>
            </div>
          </li>
        ))}
      </ul>
    </div>
  )
}

/** HSD-7 · Valoración del solicitante (una sola vez, de 1 a 5). */
export function RatingBox({ ticketId, onRated, toast }: { ticketId: string; onRated: (data: unknown) => void; toast: Toast }) {
  const { t } = useT()
  const [rating, setRating] = useState(0)
  const [comment, setComment] = useState('')
  const [busy, setBusy] = useState(false)
  async function send() {
    setBusy(true)
    try {
      onRated((await api.post<{ data: unknown }>(`/tickets/${ticketId}/rate`, { rating, comment: comment || null })).data)
      toast(t('hsd.rated_ok'))
    } catch (e) { toast(failMessage(e, t('common.error')), 'error') } finally { setBusy(false) }
  }
  return (
    <Card title={t('hsd.rate_title')}>
      <div className="chips" role="radiogroup" aria-label={t('hsd.rate_title')}>
        {[1, 2, 3, 4, 5].map((n) => (
          <button key={n} type="button" role="radio" aria-checked={rating === n} className={`chip${rating === n ? ' on' : ''}`} onClick={() => setRating(n)}>{t(`hsd.rating_${n}`)}</button>
        ))}
      </div>
      <label className="form-label mt-2" htmlFor="rate-comment">{t('hsd.rate_comment')}</label>
      <textarea id="rate-comment" className="form-control" rows={2} maxLength={2000} value={comment} onChange={(e) => setComment(e.target.value)} />
      <button type="button" className="btn btn-primary btn-sm mt-2" disabled={busy || rating === 0} aria-busy={busy} onClick={() => void send()}>{t('hsd.rate_send')}</button>
    </Card>
  )
}

// ── Bandeja: herramientas del agente ─────────────────────────────────────────────────────────────────

/** HSD-4 · HSD-6 · Respuestas predefinidas y artículos visibles para el solicitante, para insertar en la respuesta. */
export function AgentTools({ ticketId, onTemplate, onArticle }: { ticketId: string; onTemplate: (body: string) => void; onArticle: (hit: KnowledgeHit) => void }) {
  const { t } = useT()
  const [templates, setTemplates] = useState<ResponseTemplate[]>([])
  const [q, setQ] = useState('')
  const [hits, setHits] = useState<KnowledgeHit[] | null>(null)
  useEffect(() => { api.get<{ data: ResponseTemplate[] }>('/ticket-response-templates').then((r) => setTemplates(r.data)).catch(loadFailed()) }, [])
  async function search() {
    try { setHits((await api.get<{ data: KnowledgeHit[] }>(`/helpdesk/knowledge?for_ticket_id=${ticketId}&q=${encodeURIComponent(q)}`)).data) } catch (e) { setHits([]); notifyLoadError(e) }
  }
  return (
    <div className="mt-2">
      {templates.length > 0 && (
        <>
          <label className="form-label" htmlFor="tk-template">{t('hsd.use_template')}</label>
          <select id="tk-template" className="form-select" value="" onChange={(e) => { const tpl = templates.find((x) => x.id === e.target.value); if (tpl) onTemplate(tpl.body) }}>
            <option value="">{t('hsd.choose')}</option>
            {templates.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
          </select>
        </>
      )}
      <label className="form-label mt-2" htmlFor="tk-kb">{t('hsd.search_kb')}</label>
      <div className="d-flex gap-2">
        <input id="tk-kb" className="form-control" value={q} maxLength={200} onChange={(e) => setQ(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); void search() } }} />
        <button type="button" className="btn btn-sec btn-sm" onClick={() => void search()}>{t('hsd.search')}</button>
      </div>
      {hits && (hits.length === 0 ? <p className="sub2">{t('hsd.no_articles')}</p> : (
        <ul className="portal-list">
          {hits.map((h) => (
            <li key={h.id}>
              <div className="portal-link"><b>{h.title}</b><span className="sub2">{h.excerpt}</span></div>
              <button type="button" className="btn btn-ter btn-sm" onClick={() => onArticle(h)}>{t('hsd.insert_article')}</button>
            </li>
          ))}
        </ul>
      ))}
    </div>
  )
}

/** HSD-4 · Mover la solicitud a otra cola (queda en el historial). */
export function MoveQueue({ ticketId, current, onMoved, toast }: { ticketId: string; current: string | null; onMoved: (data: unknown) => void; toast: Toast }) {
  const { t } = useT()
  const [queues, setQueues] = useState<Queue[]>([])
  const [target, setTarget] = useState('')
  const [reason, setReason] = useState('')
  useEffect(() => { api.get<{ data: Queue[] }>('/ticket-queues').then((r) => setQueues(r.data.filter((x) => x.id !== current))).catch(loadFailed()) }, [current])
  async function move() {
    try {
      onMoved((await api.post<{ data: unknown }>(`/tickets/${ticketId}/move`, { ticket_queue_id: target, reason: reason || null })).data)
      toast(t('hsd.moved_ok'))
      setTarget('')
      setReason('')
    } catch (e) { toast(failMessage(e, t('common.error')), 'error') }
  }
  if (queues.length === 0) return null
  return (
    <div className="mt-2">
      <label className="form-label" htmlFor="tk-move">{t('hsd.move_to')}</label>
      <select id="tk-move" className="form-select" value={target} onChange={(e) => setTarget(e.target.value)}>
        <option value="">{t('hsd.choose')}</option>
        {queues.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
      </select>
      {target && (
        <>
          <input className="form-control mt-2" aria-label={t('hsd.move_reason')} placeholder={t('hsd.move_reason')} maxLength={1000} value={reason} onChange={(e) => setReason(e.target.value)} />
          <button type="button" className="btn btn-sec btn-sm mt-2" onClick={() => void move()}>{t('hsd.move')}</button>
        </>
      )}
    </div>
  )
}

// ── Configuración del tipo (HSD-1) ───────────────────────────────────────────────────────────────────

/** Cola, política de SLA, prioridad y formulario del tipo de solicitud. */
export function CategoryHelpdeskFields({ value, onChange }: { value: Partial<TicketCategory>; onChange: (v: Partial<TicketCategory>) => void }) {
  const { t } = useT()
  const [queues, setQueues] = useState<Queue[]>([])
  const [policies, setPolicies] = useState<SlaPolicy[]>([])
  useEffect(() => {
    api.get<{ data: Queue[] }>('/ticket-queues').then((r) => setQueues(r.data)).catch(loadFailed())
    api.get<{ data: SlaPolicy[] }>('/sla-policies').then((r) => setPolicies(r.data)).catch(loadFailed())
  }, [])
  const form = value.form ?? []
  const setField = (i: number, patch: Partial<TicketFormField>) => onChange({ ...value, form: form.map((f, j) => (j === i ? { ...f, ...patch } : f)) })
  return (
    <>
      <label className="form-label mt-2" htmlFor="cat-queue">{t('hsd.queue')}</label>
      <select id="cat-queue" className="form-select" value={value.ticket_queue_id ?? ''} onChange={(e) => onChange({ ...value, ticket_queue_id: e.target.value || null })}>
        <option value="">{t('hsd.no_queue')}</option>
        {queues.map((q) => <option key={q.id} value={q.id}>{q.name}</option>)}
      </select>
      <label className="form-label mt-2" htmlFor="cat-sla">{t('hsd.sla_policy')}</label>
      <select id="cat-sla" className="form-select" value={value.sla_policy_id ?? ''} onChange={(e) => onChange({ ...value, sla_policy_id: e.target.value || null })}>
        <option value="">{t('hsd.sla_default')}</option>
        {policies.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
      </select>
      <label className="form-label mt-2" htmlFor="cat-prio">{t('hsd.default_priority')}</label>
      <select id="cat-prio" className="form-select" value={value.default_priority ?? 'normal'} onChange={(e) => onChange({ ...value, default_priority: e.target.value as TicketPriority })}>
        {PRIORITIES.map((p) => <option key={p} value={p}>{t(`hsd.priority_${p}`)}</option>)}
      </select>
      <h3 className="h6 mt-3">{t('hsd.form')}</h3>
      {form.map((f, i) => (
        <div key={i} className="note mt-2">
          <div className="d-flex gap-2">
            <input className="form-control" aria-label={t('hsd.field_key')} placeholder={t('hsd.field_key')} pattern="[a-z0-9_]+" maxLength={40} value={f.key} onChange={(e) => setField(i, { key: e.target.value })} />
            <input className="form-control" aria-label={t('hsd.field_label')} placeholder={t('hsd.field_label')} maxLength={120} value={f.label} onChange={(e) => setField(i, { label: e.target.value })} />
            <select className="form-select" aria-label={t('hsd.field_type')} value={f.type} onChange={(e) => setField(i, { type: e.target.value as TicketFormField['type'] })}>
              {FIELD_TYPES.map((x) => <option key={x} value={x}>{t(`hsd.type_${x}`)}</option>)}
            </select>
          </div>
          {f.type === 'select' && (
            <input className="form-control mt-2" aria-label={t('hsd.field_options')} placeholder={t('hsd.field_options')} value={f.options.join(', ')}
              onChange={(e) => setField(i, { options: e.target.value.split(',').map((o) => o.trim()).filter(Boolean) })} />
          )}
          <label className="form-check mt-2">
            <input type="checkbox" className="form-check-input" checked={f.required} onChange={(e) => setField(i, { required: e.target.checked })} />{' '}{t('hsd.field_required')}
          </label>{' '}
          <button type="button" className="btn btn-ter btn-sm" onClick={() => onChange({ ...value, form: form.filter((_, j) => j !== i) })}>{t('hsd.remove')}</button>
        </div>
      ))}
      <button type="button" className="btn btn-ter btn-sm mt-2" onClick={() => onChange({ ...value, form: [...form, { key: '', label: '', type: 'text', required: false, options: [] }] })}>{t('hsd.add_field')}</button>
    </>
  )
}

// ── Configuración: colas, SLA, respuestas y categorías ──────────────────────────────────────────────

/** HSD-4 · Colas con sus agentes, turno rotativo, supervisor y confidencialidad. */
export function QueuesPanel({ toast }: { toast: Toast }) {
  const { t } = useT()
  const people = usePeople()
  const [rows, setRows] = useState<Queue[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [editing, setEditing] = useState<{ id?: string; name: string; description: string; assignment_mode: Queue['assignment_mode']; supervisor_user_id: string; is_confidential: boolean; members: string[] } | null>(null)
  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Queue[] }>('/ticket-queues?include_archived=true')).data); setFailed(false) } catch { setFailed(true) }
  }, [])
  useEffect(() => { void load() }, [load])
  async function save() {
    if (!editing) return
    const body = { name: editing.name, description: editing.description || null, assignment_mode: editing.assignment_mode, supervisor_user_id: editing.supervisor_user_id || null, is_confidential: editing.is_confidential, member_user_ids: editing.members }
    try {
      if (editing.id) await api.request(`/ticket-queues/${editing.id}`, 'PATCH', body)
      else await api.post('/ticket-queues', body)
      setEditing(null)
      toast(t('hsd.saved'))
      await load()
    } catch (e) { toast(failMessage(e, t('common.error')), 'error') }
  }
  async function toggle(q: Queue) {
    try { await api.request(`/ticket-queues/${q.id}`, 'PATCH', { status: q.status === 'active' ? 'archived' : 'active' }); await load() } catch (e) { toast(failMessage(e, t('common.error')), 'error') }
  }
  if (failed) return <ErrorState text={t('common.load_error')} retryLabel={t('common.retry')} onRetry={() => void load()} />
  return (
    <Card title={t('hsd.queues')} actions={<button type="button" className="btn btn-primary btn-sm" onClick={() => setEditing({ name: '', description: '', assignment_mode: 'manual', supervisor_user_id: '', is_confidential: false, members: [] })}>{t('hsd.new_queue')}</button>}>
      {!rows ? <SkeletonBlock height={140} /> : rows.length === 0 ? <EmptyState title={t('hsd.queues_empty_title')} text={t('hsd.queues_empty_text')} /> : (
        <ul className="portal-list">
          {rows.map((q) => (
            <li key={q.id}>
              <div className="portal-link">
                <b>{q.name}</b>
                <span className="sub2">{t(`hsd.mode_${q.assignment_mode}`)} · {t('hsd.agents_count', { n: q.members.length })} · {t('hsd.open_count', { n: q.open_tickets })}{q.supervisor_name ? ` · ${t('hsd.supervisor')}: ${q.supervisor_name}` : ''}</span>
                <span>{q.is_confidential && <Tag tone="pe">{t('tickets.confidential')}</Tag>} {q.status === 'archived' && <Tag tone="gr">{t('tickets.archived')}</Tag>}</span>
              </div>
              <span>
                <button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing({ id: q.id, name: q.name, description: q.description ?? '', assignment_mode: q.assignment_mode, supervisor_user_id: q.supervisor_user_id ?? '', is_confidential: q.is_confidential, members: q.members.map((m) => m.user_id) })}>{t('common.edit')}</button>{' '}
                <button type="button" className="btn btn-ter btn-sm" onClick={() => void toggle(q)}>{q.status === 'active' ? t('tickets.archive') : t('tickets.restore')}</button>
              </span>
            </li>
          ))}
        </ul>
      )}
      {editing && (
        <Modal title={editing.id ? t('hsd.edit_queue') : t('hsd.new_queue')} onClose={() => setEditing(null)} footer={
          <>
            <button type="button" className="btn btn-sec" onClick={() => setEditing(null)}>{t('common.cancel')}</button>
            <button type="button" className="btn btn-primary" disabled={!editing.name.trim()} onClick={() => void save()}>{t('common.save')}</button>
          </>
        }>
          <label className="form-label" htmlFor="q-name">{t('tickets.name')}</label>
          <input id="q-name" className="form-control" maxLength={120} value={editing.name} onChange={(e) => setEditing({ ...editing, name: e.target.value })} />
          <label className="form-label mt-2" htmlFor="q-desc">{t('tickets.description')}</label>
          <input id="q-desc" className="form-control" maxLength={500} value={editing.description} onChange={(e) => setEditing({ ...editing, description: e.target.value })} />
          <label className="form-label mt-2" htmlFor="q-mode">{t('hsd.assignment')}</label>
          <select id="q-mode" className="form-select" value={editing.assignment_mode} onChange={(e) => setEditing({ ...editing, assignment_mode: e.target.value as Queue['assignment_mode'] })}>
            <option value="manual">{t('hsd.mode_manual')}</option>
            <option value="round_robin">{t('hsd.mode_round_robin')}</option>
          </select>
          <label className="form-label mt-2" htmlFor="q-sup">{t('hsd.supervisor')}</label>
          <select id="q-sup" className="form-select" value={editing.supervisor_user_id} onChange={(e) => setEditing({ ...editing, supervisor_user_id: e.target.value })}>
            <option value="">{t('hsd.none')}</option>
            {people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
          <fieldset className="mt-2">
            <legend className="form-label">{t('hsd.agents')}</legend>
            {people.map((p) => (
              <label key={p.id} className="form-check">
                <input type="checkbox" className="form-check-input" checked={editing.members.includes(p.id)}
                  onChange={(e) => setEditing({ ...editing, members: e.target.checked ? [...editing.members, p.id] : editing.members.filter((x) => x !== p.id) })} />{' '}{p.name}
              </label>
            ))}
          </fieldset>
          <label className="form-check mt-2">
            <input type="checkbox" className="form-check-input" checked={editing.is_confidential} onChange={(e) => setEditing({ ...editing, is_confidential: e.target.checked })} />{' '}{t('hsd.confidential_queue')}
          </label>
        </Modal>
      )}
    </Card>
  )
}

/** HSD-3 · Políticas de SLA por prioridad, en horario laboral o corrido. */
export function SlaPanel({ toast }: { toast: Toast }) {
  const { t } = useT()
  const [rows, setRows] = useState<SlaPolicy[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [editing, setEditing] = useState<Partial<SlaPolicy> | null>(null)
  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: SlaPolicy[] }>('/sla-policies?include_archived=true')).data); setFailed(false) } catch { setFailed(true) }
  }, [])
  useEffect(() => { void load() }, [load])
  const targets = editing?.targets ?? []
  const target = (p: TicketPriority) => targets.find((x) => x.priority === p)
  function setTarget(p: TicketPriority, k: 'first_response_hours' | 'resolution_hours', v: string) {
    if (!editing) return
    const n = Number(v)
    const current = target(p) ?? { priority: p, first_response_hours: 0, resolution_hours: 0 }
    const next = { ...current, [k]: n }
    const rest = targets.filter((x) => x.priority !== p)
    setEditing({ ...editing, targets: next.first_response_hours > 0 || next.resolution_hours > 0 ? [...rest, next] : rest })
  }
  async function save() {
    if (!editing) return
    const body = {
      name: editing.name, first_response_hours: editing.first_response_hours || null, resolution_hours: editing.resolution_hours || null,
      business_hours_only: editing.business_hours_only ?? true, warn_before_pct: editing.warn_before_pct ?? 80,
      targets: targets.filter((x) => x.first_response_hours > 0 && x.resolution_hours > 0),
    }
    try {
      if (editing.id) await api.request(`/sla-policies/${editing.id}`, 'PATCH', body)
      else await api.post('/sla-policies', body)
      setEditing(null)
      toast(t('hsd.saved'))
      await load()
    } catch (e) { toast(failMessage(e, t('common.error')), 'error') }
  }
  async function toggle(p: SlaPolicy) {
    try { await api.request(`/sla-policies/${p.id}`, 'PATCH', { status: p.status === 'active' ? 'archived' : 'active' }); await load() } catch (e) { toast(failMessage(e, t('common.error')), 'error') }
  }
  if (failed) return <ErrorState text={t('common.load_error')} retryLabel={t('common.retry')} onRetry={() => void load()} />
  return (
    <Card title={t('hsd.sla')} actions={<button type="button" className="btn btn-primary btn-sm" onClick={() => setEditing({ name: '', business_hours_only: true, warn_before_pct: 80, targets: [] })}>{t('hsd.new_policy')}</button>}>
      <p className="sub2">{t('hsd.sla_hint')}</p>
      {!rows ? <SkeletonBlock height={140} /> : rows.length === 0 ? <EmptyState title={t('hsd.sla_empty_title')} text={t('hsd.sla_empty_text')} /> : (
        <ul className="portal-list">
          {rows.map((p) => (
            <li key={p.id}>
              <div className="portal-link">
                <b>{p.name}</b>
                <span className="sub2">{t('hsd.policy_line', { first: p.first_response_hours ?? '—', resolution: p.resolution_hours ?? '—' })} · {p.business_hours_only ? t('hsd.business_hours') : t('hsd.calendar_hours')} · {t('hsd.used_by', { n: p.categories })}</span>
                <span>{p.targets.map((x) => <Tag key={x.priority}>{t('hsd.target_line', { priority: t(`hsd.priority_${x.priority}`), first: x.first_response_hours, resolution: x.resolution_hours })}</Tag>)} {p.status === 'archived' && <Tag tone="gr">{t('tickets.archived')}</Tag>}</span>
              </div>
              <span>
                <button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing(p)}>{t('common.edit')}</button>{' '}
                <button type="button" className="btn btn-ter btn-sm" onClick={() => void toggle(p)}>{p.status === 'active' ? t('tickets.archive') : t('tickets.restore')}</button>
              </span>
            </li>
          ))}
        </ul>
      )}
      {editing && (
        <Modal title={editing.id ? t('hsd.edit_policy') : t('hsd.new_policy')} onClose={() => setEditing(null)} footer={
          <>
            <button type="button" className="btn btn-sec" onClick={() => setEditing(null)}>{t('common.cancel')}</button>
            <button type="button" className="btn btn-primary" disabled={!editing.name?.trim()} onClick={() => void save()}>{t('common.save')}</button>
          </>
        }>
          <label className="form-label" htmlFor="p-name">{t('tickets.name')}</label>
          <input id="p-name" className="form-control" maxLength={120} value={editing.name ?? ''} onChange={(e) => setEditing({ ...editing, name: e.target.value })} />
          <div className="d-flex gap-2 mt-2">
            <div><label className="form-label" htmlFor="p-first">{t('hsd.first_response_hours')}</label>
              <input id="p-first" type="number" min={1} className="form-control" value={editing.first_response_hours ?? ''} onChange={(e) => setEditing({ ...editing, first_response_hours: Number(e.target.value) || null })} /></div>
            <div><label className="form-label" htmlFor="p-res">{t('hsd.resolution_hours')}</label>
              <input id="p-res" type="number" min={1} className="form-control" value={editing.resolution_hours ?? ''} onChange={(e) => setEditing({ ...editing, resolution_hours: Number(e.target.value) || null })} /></div>
            <div><label className="form-label" htmlFor="p-warn">{t('hsd.warn_pct')}</label>
              <input id="p-warn" type="number" min={10} max={99} className="form-control" value={editing.warn_before_pct ?? 80} onChange={(e) => setEditing({ ...editing, warn_before_pct: Number(e.target.value) })} /></div>
          </div>
          <label className="form-check mt-2">
            <input type="checkbox" className="form-check-input" checked={editing.business_hours_only ?? true} onChange={(e) => setEditing({ ...editing, business_hours_only: e.target.checked })} />{' '}{t('hsd.business_hours_only')}
          </label>
          <table className="table mt-2">
            <thead><tr><th>{t('hsd.priority')}</th><th>{t('hsd.first_response_hours')}</th><th>{t('hsd.resolution_hours')}</th></tr></thead>
            <tbody>
              {PRIORITIES.map((p) => (
                <tr key={p}>
                  <td>{t(`hsd.priority_${p}`)}</td>
                  <td><input type="number" min={1} className="form-control" aria-label={`${t(`hsd.priority_${p}`)} · ${t('hsd.first_response_hours')}`} value={target(p)?.first_response_hours || ''} onChange={(e) => setTarget(p, 'first_response_hours', e.target.value)} /></td>
                  <td><input type="number" min={1} className="form-control" aria-label={`${t(`hsd.priority_${p}`)} · ${t('hsd.resolution_hours')}`} value={target(p)?.resolution_hours || ''} onChange={(e) => setTarget(p, 'resolution_hours', e.target.value)} /></td>
                </tr>
              ))}
            </tbody>
          </table>
        </Modal>
      )}
    </Card>
  )
}

/** HSD-4 · Respuestas predefinidas (generales o de una cola). */
export function TemplatesPanel({ toast }: { toast: Toast }) {
  const { t } = useT()
  const [rows, setRows] = useState<ResponseTemplate[] | null>(null)
  const [queues, setQueues] = useState<Queue[]>([])
  const [failed, setFailed] = useState(false)
  const [editing, setEditing] = useState<Partial<ResponseTemplate> | null>(null)
  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: ResponseTemplate[] }>('/ticket-response-templates?include_archived=true')).data)
      setQueues((await api.get<{ data: Queue[] }>('/ticket-queues')).data)
      setFailed(false)
    } catch { setFailed(true) }
  }, [])
  useEffect(() => { void load() }, [load])
  async function save() {
    if (!editing) return
    const body = { name: editing.name, body: editing.body, ticket_queue_id: editing.ticket_queue_id || null }
    try {
      if (editing.id) await api.request(`/ticket-response-templates/${editing.id}`, 'PATCH', body)
      else await api.post('/ticket-response-templates', body)
      setEditing(null)
      toast(t('hsd.saved'))
      await load()
    } catch (e) { toast(failMessage(e, t('common.error')), 'error') }
  }
  async function toggle(x: ResponseTemplate) {
    try { await api.request(`/ticket-response-templates/${x.id}`, 'PATCH', { status: x.status === 'active' ? 'archived' : 'active' }); await load() } catch (e) { toast(failMessage(e, t('common.error')), 'error') }
  }
  if (failed) return <ErrorState text={t('common.load_error')} retryLabel={t('common.retry')} onRetry={() => void load()} />
  return (
    <Card title={t('hsd.templates')} actions={<button type="button" className="btn btn-primary btn-sm" onClick={() => setEditing({ name: '', body: '' })}>{t('hsd.new_template')}</button>}>
      {!rows ? <SkeletonBlock height={140} /> : rows.length === 0 ? <EmptyState title={t('hsd.templates_empty_title')} text={t('hsd.templates_empty_text')} /> : (
        <ul className="portal-list">
          {rows.map((x) => (
            <li key={x.id}>
              <div className="portal-link"><b>{x.name}</b><span className="sub2">{x.ticket_queue_name ?? t('hsd.all_queues')}</span>{x.status === 'archived' && <Tag tone="gr">{t('tickets.archived')}</Tag>}</div>
              <span>
                <button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing(x)}>{t('common.edit')}</button>{' '}
                <button type="button" className="btn btn-ter btn-sm" onClick={() => void toggle(x)}>{x.status === 'active' ? t('tickets.archive') : t('tickets.restore')}</button>
              </span>
            </li>
          ))}
        </ul>
      )}
      {editing && (
        <Modal title={editing.id ? t('hsd.edit_template') : t('hsd.new_template')} onClose={() => setEditing(null)} footer={
          <>
            <button type="button" className="btn btn-sec" onClick={() => setEditing(null)}>{t('common.cancel')}</button>
            <button type="button" className="btn btn-primary" disabled={!editing.name?.trim() || !editing.body?.trim()} onClick={() => void save()}>{t('common.save')}</button>
          </>
        }>
          <label className="form-label" htmlFor="tp-name">{t('tickets.name')}</label>
          <input id="tp-name" className="form-control" maxLength={120} value={editing.name ?? ''} onChange={(e) => setEditing({ ...editing, name: e.target.value })} />
          <label className="form-label mt-2" htmlFor="tp-queue">{t('hsd.queue')}</label>
          <select id="tp-queue" className="form-select" value={editing.ticket_queue_id ?? ''} onChange={(e) => setEditing({ ...editing, ticket_queue_id: e.target.value || null })}>
            <option value="">{t('hsd.all_queues')}</option>
            {queues.map((q) => <option key={q.id} value={q.id}>{q.name}</option>)}
          </select>
          <label className="form-label mt-2" htmlFor="tp-body">{t('hsd.template_body')}</label>
          <textarea id="tp-body" className="form-control" rows={5} maxLength={5000} value={editing.body ?? ''} onChange={(e) => setEditing({ ...editing, body: e.target.value })} />
        </Modal>
      )}
    </Card>
  )
}

/** HSD-5 · Categorías de la base de conocimiento (los artículos se editan en la ayuda de la organización). */
export function KbCategoriesPanel({ toast }: { toast: Toast }) {
  const { t } = useT()
  const [rows, setRows] = useState<KbCategory[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [editing, setEditing] = useState<Partial<KbCategory> | null>(null)
  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: KbCategory[] }>('/kb-categories?include_archived=true')).data); setFailed(false) } catch { setFailed(true) }
  }, [])
  useEffect(() => { void load() }, [load])
  async function save() {
    if (!editing) return
    const body = { name: editing.name, description: editing.description || null, parent_id: editing.parent_id || null }
    try {
      if (editing.id) await api.request(`/kb-categories/${editing.id}`, 'PATCH', body)
      else await api.post('/kb-categories', body)
      setEditing(null)
      toast(t('hsd.saved'))
      await load()
    } catch (e) { toast(failMessage(e, t('common.error')), 'error') }
  }
  async function toggle(c: KbCategory) {
    try { await api.request(`/kb-categories/${c.id}`, 'PATCH', { status: c.status === 'active' ? 'archived' : 'active' }); await load() } catch (e) { toast(failMessage(e, t('common.error')), 'error') }
  }
  if (failed) return <ErrorState text={t('common.load_error')} retryLabel={t('common.retry')} onRetry={() => void load()} />
  return (
    <Card title={t('hsd.kb')} actions={<button type="button" className="btn btn-primary btn-sm" onClick={() => setEditing({ name: '' })}>{t('hsd.new_kb_category')}</button>}>
      <p className="sub2">{t('hsd.kb_hint')}</p>
      {!rows ? <SkeletonBlock height={140} /> : rows.length === 0 ? <EmptyState title={t('hsd.kb_empty_title')} text={t('hsd.kb_empty_text')} /> : (
        <ul className="portal-list">
          {rows.map((c) => (
            <li key={c.id}>
              <div className="portal-link"><b>{c.name}</b><span className="sub2">{t('hsd.articles_count', { n: c.article_count })}{c.description ? ` · ${c.description}` : ''}</span>{c.status === 'archived' && <Tag tone="gr">{t('tickets.archived')}</Tag>}</div>
              <span>
                <button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing(c)}>{t('common.edit')}</button>{' '}
                <button type="button" className="btn btn-ter btn-sm" onClick={() => void toggle(c)}>{c.status === 'active' ? t('tickets.archive') : t('tickets.restore')}</button>
              </span>
            </li>
          ))}
        </ul>
      )}
      {editing && (
        <Modal title={editing.id ? t('hsd.edit_kb_category') : t('hsd.new_kb_category')} onClose={() => setEditing(null)} footer={
          <>
            <button type="button" className="btn btn-sec" onClick={() => setEditing(null)}>{t('common.cancel')}</button>
            <button type="button" className="btn btn-primary" disabled={!editing.name?.trim()} onClick={() => void save()}>{t('common.save')}</button>
          </>
        }>
          <label className="form-label" htmlFor="kb-name">{t('tickets.name')}</label>
          <input id="kb-name" className="form-control" maxLength={120} value={editing.name ?? ''} onChange={(e) => setEditing({ ...editing, name: e.target.value })} />
          <label className="form-label mt-2" htmlFor="kb-desc">{t('tickets.description')}</label>
          <input id="kb-desc" className="form-control" maxLength={500} value={editing.description ?? ''} onChange={(e) => setEditing({ ...editing, description: e.target.value })} />
          <label className="form-label mt-2" htmlFor="kb-parent">{t('hsd.parent_category')}</label>
          <select id="kb-parent" className="form-select" value={editing.parent_id ?? ''} onChange={(e) => setEditing({ ...editing, parent_id: e.target.value || null })}>
            <option value="">{t('hsd.none')}</option>
            {(rows ?? []).filter((c) => c.id !== editing.id && c.status === 'active').map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </select>
        </Modal>
      )}
    </Card>
  )
}

type Workload = { user_id: string; name: string; open: number; new: number; in_progress: number; waiting_info: number; overdue: number }

/** HSD-4 · Carga por agente. */
export function WorkloadPanel() {
  const { t } = useT()
  const [rows, setRows] = useState<Workload[] | null>(null)
  const [failed, setFailed] = useState(false)
  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Workload[] }>('/helpdesk/workload')).data); setFailed(false) } catch { setFailed(true) }
  }, [])
  useEffect(() => { void load() }, [load])
  if (failed) return <ErrorState text={t('common.load_error')} retryLabel={t('common.retry')} onRetry={() => void load()} />
  if (!rows) return <SkeletonBlock height={160} />
  if (rows.length === 0) return <EmptyState title={t('hsd.workload_empty_title')} text={t('hsd.workload_empty_text')} />
  return (
    <Card flush>
      <table className="table">
        <thead><tr><th>{t('hsd.agent')}</th><th>{t('hsd.open')}</th><th>{t('tickets.status_new')}</th><th>{t('tickets.status_in_progress')}</th><th>{t('tickets.status_waiting_info')}</th><th>{t('tickets.overdue')}</th></tr></thead>
        <tbody>
          {rows.map((r) => (
            <tr key={r.user_id}><td>{r.name}</td><td>{r.open}</td><td>{r.new}</td><td>{r.in_progress}</td><td>{r.waiting_info}</td><td>{r.overdue > 0 ? <StatusBadge tone="er">{r.overdue}</StatusBadge> : 0}</td></tr>
          ))}
        </tbody>
      </table>
    </Card>
  )
}

type Grouped = { id: string | null; name: string | null; total: number; compliance_pct: number | null; breached: number; avg_resolution_hours: number | null; satisfaction_avg: number | null }
type Report = {
  total: number; by_status: Record<string, number>; avg_first_response_hours: number | null; avg_resolution_hours: number | null
  satisfaction_avg: number | null; satisfaction_count: number; satisfaction_response_rate: number | null
  sla: { with_target: number; met: number; breached: number; compliance_pct: number | null }
  by_category: Grouped[]; by_queue: Grouped[]
  top_articles: Array<{ id: string; title: string; views: number; suggested: number; used: number }>
  categories_without_articles: Array<{ id: string; name: string; tickets: number }>
}

const fmt = (v: number | null | undefined) => (v === null || v === undefined ? '—' : String(v))

/** HSD-7 · Reporte de la mesa de ayuda (sin lo confidencial, RN-HSD-05); los números los calcula la API. */
export function ReportPanel() {
  const { t } = useT()
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [data, setData] = useState<Report | null>(null)
  const [failed, setFailed] = useState(false)
  const load = useCallback(async () => {
    const q = new URLSearchParams()
    if (from) q.set('from', from)
    if (to) q.set('to', to)
    try { setData((await api.get<{ data: Report }>(`/helpdesk/report?${q.toString()}`)).data); setFailed(false) } catch { setFailed(true) }
  }, [from, to])
  useEffect(() => { void load() }, [load])
  const groups = (title: string, rows: Grouped[]) => (
    <Card title={title} flush>
      <table className="table">
        <thead><tr><th>{t('tickets.name')}</th><th>{t('hsd.total')}</th><th>{t('hsd.compliance')}</th><th>{t('hsd.avg_resolution')}</th><th>{t('hsd.satisfaction')}</th></tr></thead>
        <tbody>{rows.map((r) => <tr key={r.id ?? 'none'}><td>{r.name ?? t('hsd.no_queue')}</td><td>{r.total}</td><td>{r.compliance_pct === null ? '—' : `${r.compliance_pct} %`}</td><td>{fmt(r.avg_resolution_hours)}</td><td>{fmt(r.satisfaction_avg)}</td></tr>)}</tbody>
      </table>
    </Card>
  )
  return (
    <>
      <div className="d-flex gap-2 mb-3">
        <div><label className="form-label" htmlFor="r-from">{t('hsd.from')}</label><input id="r-from" type="date" className="form-control" value={from} onChange={(e) => setFrom(e.target.value)} /></div>
        <div><label className="form-label" htmlFor="r-to">{t('hsd.to')}</label><input id="r-to" type="date" className="form-control" value={to} onChange={(e) => setTo(e.target.value)} /></div>
      </div>
      {failed ? <ErrorState text={t('common.load_error')} retryLabel={t('common.retry')} onRetry={() => void load()} /> : !data ? <SkeletonBlock height={240} /> : (
        <div className="portal-cards">
          <Card title={t('hsd.summary')}>
            <dl className="ficha">
              <dt>{t('hsd.total')}</dt><dd>{data.total}</dd>
              <dt>{t('hsd.avg_first_response')}</dt><dd>{fmt(data.avg_first_response_hours)}</dd>
              <dt>{t('hsd.avg_resolution')}</dt><dd>{fmt(data.avg_resolution_hours)}</dd>
              <dt>{t('hsd.compliance')}</dt><dd>{data.sla.compliance_pct === null ? '—' : `${data.sla.compliance_pct} %`} ({t('hsd.breached_count', { n: data.sla.breached })})</dd>
              <dt>{t('hsd.satisfaction')}</dt><dd>{fmt(data.satisfaction_avg)} · {t('hsd.ratings_count', { n: data.satisfaction_count })}{data.satisfaction_response_rate !== null ? ` · ${data.satisfaction_response_rate} %` : ''}</dd>
            </dl>
            <p className="sub2">{t('hsd.report_confidential')}</p>
          </Card>
          {groups(t('hsd.by_category'), data.by_category)}
          {groups(t('hsd.by_queue'), data.by_queue)}
          <Card title={t('hsd.top_articles')}>
            {data.top_articles.length === 0 ? <p className="sub2">{t('hsd.no_articles')}</p> : (
              <ul className="portal-list">{data.top_articles.map((a) => <li key={a.id}><div className="portal-link"><b>{a.title}</b><span className="sub2">{t('hsd.article_usage', { suggested: a.suggested, used: a.used, views: a.views })}</span></div></li>)}</ul>
            )}
          </Card>
          <Card title={t('hsd.without_articles')}>
            {data.categories_without_articles.length === 0 ? <p className="sub2">{t('hsd.all_covered')}</p> : (
              <ul className="portal-list">{data.categories_without_articles.map((c) => <li key={c.id}><div className="portal-link"><b>{c.name}</b><span className="sub2">{t('hsd.tickets_count', { n: c.tickets })}</span></div></li>)}</ul>
            )}
          </Card>
        </div>
      )}
    </>
  )
}
