'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { loadOptions, searchEmployments, type Option } from '@/modules/careers/careers'
import { ExportButton } from '@/modules/exports/ExportButton'
import { useSession } from '@/modules/session/SessionProvider'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge, Tag } from '@/ui/components/Status'
import {
  POST_KINDS, POST_STATUSES, READ_TONE, STATUS_TONE, isoToLocal, localToIso,
  type Announcement, type AudienceRow, type ReadItem, type ReadSummary, type Registration,
} from './types'

type Form = {
  title: string; body: string; kind: string; requires_read_confirmation: boolean; is_pinned: boolean; publish_at: string; expires_at: string
  email: boolean; audience_all: boolean; audience: AudienceRow[]
  event: { starts_at: string; ends_at: string; location_text: string; registration_required: boolean; capacity: string; registration_closes_at: string }
}

const EMPTY: Form = {
  title: '', body: '', kind: 'news', requires_read_confirmation: false, is_pinned: false, publish_at: '', expires_at: '', email: false, audience_all: true, audience: [],
  event: { starts_at: '', ends_at: '', location_text: '', registration_required: false, capacity: '', registration_closes_at: '' },
}

/**
 * CIN-1 · CIN-2 · CIN-3 · CIN-4 · Publicaciones: borrador, revisión, programación, publicación, archivo y versión nueva
 * por acciones (la API decide cuáles proceden y las devuelve en allowed_actions). El segmento se arma por empresa,
 * sede, unidad, puesto o persona y el tamaño lo calcula el servidor. El seguimiento de lectura, los recordatorios, la
 * confirmación en físico y la exportación como evidencia están en el panel de cada comunicado.
 * Quien solo publica a su equipo (RN-CIN-05) usa las rutas de equipo: su segmento siempre es su equipo.
 */
export function PostsAdminTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (msg: string) => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const full = can('engagement.announcements.create')
  const team = !full && can('engagement.announcements.create_for_team')
  const base = full ? '/announcements' : '/team-announcements'
  const [items, setItems] = useState<Announcement[]>([])
  const [status, setStatus] = useState('')
  const [form, setForm] = useState<Form>(EMPTY)
  const [editing, setEditing] = useState<string | null>(null)
  const [size, setSize] = useState<number | null>(null)
  const [open, setOpen] = useState<Announcement | null>(null)
  const [reads, setReads] = useState<{ items: ReadItem[]; summary: ReadSummary } | null>(null)
  const [regs, setRegs] = useState<Registration[]>([])
  const [paperPerson, setPaperPerson] = useState<Person | null>(null)
  const [opts, setOpts] = useState<{ entities: Option[]; sites: Option[]; units: Option[]; jobs: Option[] }>({ entities: [], sites: [], units: [], jobs: [] })

  const load = useCallback(async () => {
    try {
      const q = status ? `?filter[status]=${status}` : ''
      setItems((await api.get<{ data: Announcement[] }>(`${base}${q}`)).data)
    } catch (e) { onError(e) }
  }, [base, status, onError])

  useEffect(() => { void load() }, [load])

  useEffect(() => {
    if (!full) return
    Promise.all([loadOptions('/legal-entities'), loadOptions('/sites'), loadOptions('/org-units'), loadOptions('/job-profiles')])
      .then(([entities, sites, units, jobs]) => setOpts({ entities, sites, units, jobs })).catch(onError)
  }, [full, onError])

  const payload = () => {
    const body: Record<string, unknown> = {
      title: form.title, body: form.body, kind: form.kind, requires_read_confirmation: form.requires_read_confirmation, is_pinned: form.is_pinned,
      publish_at: localToIso(form.publish_at) ?? null, expires_at: localToIso(form.expires_at) ?? null, channels: form.email ? ['in_app', 'email'] : ['in_app'],
    }
    if (full) { body.audience_all = form.audience_all; body.audience = form.audience_all ? [] : form.audience }
    if (form.kind === 'event') {
      body.event = {
        starts_at: localToIso(form.event.starts_at), ends_at: localToIso(form.event.ends_at) ?? null, location_text: form.event.location_text || null,
        registration_required: form.event.registration_required, capacity: form.event.capacity === '' ? null : Number(form.event.capacity),
        registration_closes_at: localToIso(form.event.registration_closes_at) ?? null,
      }
    }
    return body
  }

  const preview = async () => {
    try {
      const r = await api.post<{ data: { audience_size: number } }>('/announcement-audience/preview', full ? { audience_all: form.audience_all, audience: form.audience } : {})
      setSize(r.data.audience_size)
    } catch (e) { onError(e) }
  }

  const save = async () => {
    try {
      const r = editing
        ? await api.request<{ data: Announcement }>(`${base}/${editing}`, 'PATCH', payload())
        : await api.post<{ data: Announcement }>(base, payload())
      setForm(EMPTY); setEditing(null); setSize(null); setOpen(r.data)
      onDone(t('cin.saved')); await load()
    } catch (e) { onError(e) }
  }

  const edit = (a: Announcement) => {
    setEditing(a.id); setSize(a.audience_size)
    setForm({
      title: a.title, body: a.body ?? '', kind: a.kind, requires_read_confirmation: a.requires_read_confirmation, is_pinned: a.is_pinned,
      publish_at: isoToLocal(a.publish_at), expires_at: isoToLocal(a.expires_at), email: a.channels.includes('email'), audience_all: a.audience_all, audience: a.audience,
      event: a.event
        ? { starts_at: isoToLocal(a.event.starts_at), ends_at: isoToLocal(a.event.ends_at), location_text: a.event.location_text ?? '', registration_required: a.event.registration_required, capacity: a.event.capacity === null ? '' : String(a.event.capacity), registration_closes_at: isoToLocal(a.event.registration_closes_at) }
        : EMPTY.event,
    })
  }

  const show = async (a: Announcement) => {
    setReads(null); setRegs([]); setPaperPerson(null)
    try {
      const r = (await api.get<{ data: Announcement }>(`/announcements/${a.id}`)).data
      setOpen(r)
      if (r.requires_read_confirmation && r.status !== 'draft' && can('engagement.announcements.view_reads')) {
        const rr = await api.get<{ data: ReadItem[]; meta: { summary: ReadSummary } }>(`/announcements/${a.id}/reads`)
        setReads({ items: rr.data, summary: rr.meta.summary })
      }
      if (r.event && can('engagement.announcements.manage_events')) setRegs((await api.get<{ data: Registration[] }>(`/company-events/${r.event.id}/registrations`)).data)
    } catch (e) { onError(e) }
  }

  const act = async (a: Announcement, action: string) => {
    try {
      const body: Record<string, unknown> = {}
      if (action === 'return' || action === 'archive') {
        const reason = await askText(t(action === 'return' ? 'cin.prompt_return' : 'cin.prompt_archive'), { optional: action === 'archive' })
        if (reason === null) return
        if (reason !== '') body.reason = reason
      }
      const r = await api.post<{ data: Announcement }>(`/announcements/${a.id}/${action}`, body)
      onDone(t(`cin.done_${action}`)); await load(); await show(r.data)
      if (action === 'revise') edit(r.data)
    } catch (e) { onError(e) }
  }

  const remind = async (a: Announcement) => {
    try {
      const r = await api.post<{ data: { sent: number } }>(`/announcements/${a.id}/remind`)
      onDone(t('cin.reminded', { n: r.data.sent }))
    } catch (e) { onError(e) }
  }

  const paper = async (a: Announcement) => {
    if (!paperPerson) return
    try {
      await api.post(`/announcements/${a.id}/acknowledgements`, { employment_id: paperPerson.id, via: 'paper' })
      onDone(t('cin.paper_done')); await show(a)
    } catch (e) { onError(e) }
  }

  const attendance = async (a: Announcement, reg: Registration, attended: boolean) => {
    if (!a.event) return
    try {
      setRegs((await api.post<{ data: Registration[] }>(`/company-events/${a.event.id}/attendance`, { items: [{ user_id: reg.user_id, attended }] })).data)
    } catch (e) { onError(e) }
  }

  const cancelEvent = async (a: Announcement) => {
    if (!a.event) return
    const reason = await askText(t('cin.prompt_cancel_event'))
    if (!reason) return
    try {
      await api.post(`/company-events/${a.event.id}/cancel`, { reason })
      onDone(t('cin.event_cancel_done')); await show(a)
    } catch (e) { onError(e) }
  }

  const setRow = (i: number, patch: AudienceRow) => setForm({ ...form, audience: form.audience.map((r, j) => (j === i ? { ...r, ...patch } : r)) })
  const select = (id: string, label: string, value: string | null | undefined, list: Option[], on: (v: string | null) => void) => (
    <div><label className="form-label" htmlFor={id}>{label}</label>
      <select id={id} className="form-control" value={value ?? ''} onChange={(e) => on(e.target.value || null)}>
        <option value="">{t('cin.any')}</option>
        {list.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
      </select></div>
  )
  const canEvents = can('engagement.announcements.manage_events')

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {(full || team) && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{editing ? t('cin.edit_title') : t(team ? 'cin.new_team' : 'cin.new')}</h2>
          {team && <p className="sub2">{t('cin.team_hint')}</p>}
          <label className="form-label" htmlFor="cin-title">{t('cin.field_title')}</label>
          <input id="cin-title" className="form-control" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} />
          <label className="form-label" htmlFor="cin-body">{t('cin.field_body')}</label>
          <textarea id="cin-body" className="form-control" rows={5} value={form.body} onChange={(e) => setForm({ ...form, body: e.target.value })} />
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <div><label className="form-label" htmlFor="cin-kind">{t('cin.field_kind')}</label>
              <select id="cin-kind" className="form-control" value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })}>
                {POST_KINDS.filter((k) => k !== 'event' || canEvents).map((k) => <option key={k} value={k}>{t(`cin.kind_${k}`)}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="cin-pub">{t('cin.field_publish_at')}</label><input id="cin-pub" type="datetime-local" className="form-control" value={form.publish_at} onChange={(e) => setForm({ ...form, publish_at: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="cin-exp">{t('cin.field_expires_at')}</label><input id="cin-exp" type="datetime-local" className="form-control" value={form.expires_at} onChange={(e) => setForm({ ...form, expires_at: e.target.value })} /></div>
          </div>
          <div style={{ display: 'flex', gap: 16, flexWrap: 'wrap' }}>
            <label style={{ display: 'flex', gap: 6 }}><input type="checkbox" checked={form.requires_read_confirmation} onChange={(e) => setForm({ ...form, requires_read_confirmation: e.target.checked })} />{t('cin.field_ack')}</label>
            <label style={{ display: 'flex', gap: 6 }}><input type="checkbox" checked={form.is_pinned} onChange={(e) => setForm({ ...form, is_pinned: e.target.checked })} />{t('cin.field_pinned')}</label>
            <label style={{ display: 'flex', gap: 6 }}><input type="checkbox" checked={form.email} onChange={(e) => setForm({ ...form, email: e.target.checked })} />{t('cin.field_email')}</label>
          </div>

          {form.kind === 'event' && (
            <fieldset style={{ border: 0, padding: 0, display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <legend className="form-label">{t('cin.event')}</legend>
              <div><label className="form-label" htmlFor="cin-ev-s">{t('cin.event_starts')}</label><input id="cin-ev-s" type="datetime-local" className="form-control" value={form.event.starts_at} onChange={(e) => setForm({ ...form, event: { ...form.event, starts_at: e.target.value } })} /></div>
              <div><label className="form-label" htmlFor="cin-ev-e">{t('cin.event_ends')}</label><input id="cin-ev-e" type="datetime-local" className="form-control" value={form.event.ends_at} onChange={(e) => setForm({ ...form, event: { ...form.event, ends_at: e.target.value } })} /></div>
              <div><label className="form-label" htmlFor="cin-ev-l">{t('cin.event_location')}</label><input id="cin-ev-l" className="form-control" value={form.event.location_text} onChange={(e) => setForm({ ...form, event: { ...form.event, location_text: e.target.value } })} /></div>
              <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}><input type="checkbox" checked={form.event.registration_required} onChange={(e) => setForm({ ...form, event: { ...form.event, registration_required: e.target.checked } })} />{t('cin.event_registration')}</label>
              {form.event.registration_required && (
                <>
                  <div><label className="form-label" htmlFor="cin-ev-c">{t('cin.event_capacity_field')}</label><input id="cin-ev-c" type="number" min={1} className="form-control" value={form.event.capacity} onChange={(e) => setForm({ ...form, event: { ...form.event, capacity: e.target.value } })} /></div>
                  <div><label className="form-label" htmlFor="cin-ev-x">{t('cin.event_closes')}</label><input id="cin-ev-x" type="datetime-local" className="form-control" value={form.event.registration_closes_at} onChange={(e) => setForm({ ...form, event: { ...form.event, registration_closes_at: e.target.value } })} /></div>
                </>
              )}
            </fieldset>
          )}

          {full && (
            <fieldset style={{ border: 0, padding: 0, display: 'grid', gap: 8 }}>
              <legend className="form-label">{t('cin.audience')}</legend>
              <label style={{ display: 'flex', gap: 6 }}><input type="checkbox" checked={form.audience_all} onChange={(e) => { setForm({ ...form, audience_all: e.target.checked }); setSize(null) }} />{t('cin.audience_all')}</label>
              {!form.audience_all && form.audience.map((row, i) => (
                <div key={i} style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
                  {select(`cin-a-le-${i}`, t('cin.audience_entity'), row.legal_entity_id, opts.entities, (v) => setRow(i, { legal_entity_id: v }))}
                  {select(`cin-a-si-${i}`, t('cin.audience_site'), row.site_id, opts.sites, (v) => setRow(i, { site_id: v }))}
                  {select(`cin-a-ou-${i}`, t('cin.audience_unit'), row.org_unit_id, opts.units, (v) => setRow(i, { org_unit_id: v }))}
                  {select(`cin-a-jp-${i}`, t('cin.audience_job'), row.job_profile_id, opts.jobs, (v) => setRow(i, { job_profile_id: v }))}
                  <label style={{ display: 'flex', gap: 6 }}><input type="checkbox" checked={row.include_subunits !== false} onChange={(e) => setRow(i, { include_subunits: e.target.checked })} />{t('cin.audience_subunits')}</label>
                  <button type="button" className="btn btn-sec" onClick={() => setForm({ ...form, audience: form.audience.filter((_, j) => j !== i) })}>{t('cin.audience_remove')}</button>
                </div>
              ))}
              {!form.audience_all && <div><button type="button" className="btn btn-sec" onClick={() => setForm({ ...form, audience: [...form.audience, { include_subunits: true }] })}>{t('cin.audience_add')}</button></div>}
              {!form.audience_all && <p className="sub2">{t('cin.audience_hint')}</p>}
            </fieldset>
          )}
          <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
            <button type="button" className="btn btn-sec" onClick={() => void preview()}>{t('cin.preview')}</button>
            {size !== null && <span>{t('cin.audience_size', { n: size })}</span>}
          </div>
          <div style={{ display: 'flex', gap: 8 }}>
            <button type="button" className="btn btn-primary" disabled={!form.title || (form.kind === 'event' && !form.event.starts_at)} onClick={() => void save()}>{t(editing ? 'cin.save' : 'cin.create_draft')}</button>
            {editing && <button type="button" className="btn btn-sec" onClick={() => { setEditing(null); setForm(EMPTY); setSize(null) }}>{t('cin.cancel_edit')}</button>}
          </div>
        </section>
      )}

      <div>
        <label className="form-label" htmlFor="cin-status">{t('cin.status')}</label>
        <select id="cin-status" className="form-control" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">{t('cin.all')}</option>
          {POST_STATUSES.map((s) => <option key={s} value={s}>{t(`cin.status_${s}`)}</option>)}
        </select>
      </div>
      {items.length === 0 ? <EmptyState title={t('cin.list_empty_title')} text={t('cin.list_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('cin.field_title')}</th><th>{t('cin.field_kind')}</th><th>{t('cin.status')}</th><th>{t('cin.date')}</th><th>{t('cin.reach')}</th><th /></tr></thead>
          <tbody>
            {items.map((a) => (
              <tr key={a.id}>
                <td>{a.title}{a.version > 1 && <div className="sub2">{t('cin.version', { n: a.version })}</div>}{a.team_only && <div className="sub2">{t('cin.team_only')}</div>}</td>
                <td><Tag tone={a.kind === 'policy' ? 'pe' : 'gr'}>{t(`cin.kind_${a.kind}`)}</Tag>{a.requires_read_confirmation && <div className="sub2">{t('cin.ack_required')}</div>}</td>
                <td><StatusBadge tone={STATUS_TONE[a.status]}>{t(`cin.status_${a.status}`)}</StatusBadge></td>
                <td>{a.status === 'scheduled' ? formatDateTime(locale, a.publish_at) : formatDate(locale, a.published_at)}</td>
                <td>{a.audience_size ?? '—'}</td>
                <td><button type="button" className="btn btn-sm" onClick={() => void show(a)}>{t('cin.open')}</button></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {open && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }} aria-label={open.title}>
          <h2>{open.title}</h2>
          <p><StatusBadge tone={STATUS_TONE[open.status]}>{t(`cin.status_${open.status}`)}</StatusBadge> {open.author_name && <span className="sub2">{t('cin.author', { name: open.author_name })}</span>}</p>
          {open.review_comment && <p className="sub2">{t('cin.review_comment', { comment: open.review_comment })}</p>}
          {open.body && <div style={{ whiteSpace: 'pre-wrap' }}>{open.body}</div>}
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            {open.allowed_actions.includes('update') && <button type="button" className="btn btn-sec" onClick={() => edit(open)}>{t('cin.action_update')}</button>}
            {open.allowed_actions.filter((a) => ['submit', 'approve', 'return', 'publish', 'revise', 'archive'].includes(a)).map((a) => (
              <button key={a} type="button" className={a === 'archive' || a === 'return' ? 'btn btn-sec' : 'btn btn-primary'} onClick={() => void act(open, a)}>{t(`cin.action_${a}`)}</button>
            ))}
            <button type="button" className="btn btn-sec" onClick={() => setOpen(null)}>{t('cin.close_panel')}</button>
          </div>

          {reads && (
            <section style={{ display: 'grid', gap: 8 }} aria-label={t('cin.reads')}>
              <h3>{t('cin.reads')}</h3>
              <p>{t('cin.reads_summary', { confirmed: reads.summary.confirmed, recipients: reads.summary.recipients, pending: reads.summary.pending })}</p>
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
                {open.status === 'published' && reads.summary.pending > 0 && can('engagement.announcements.publish') && <button type="button" className="btn btn-sec" onClick={() => void remind(open)}>{t('cin.remind', { n: reads.summary.pending })}</button>}
                <ExportButton resource="announcement_reads" filters={{ post_id: open.id }} onError={(m) => onError(new Error(m))} onQueued={onDone} />
              </div>
              {open.status === 'published' && can('engagement.announcements.publish') && (
                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
                  <PersonPicker label={t('cin.paper_person')} value={paperPerson} onChange={setPaperPerson} search={searchEmployments} />
                  <button type="button" className="btn btn-sec" disabled={!paperPerson} onClick={() => void paper(open)}>{t('cin.paper_register')}</button>
                </div>
              )}
              <table className="table">
                <thead><tr><th>{t('cin.reads_person')}</th><th>{t('cin.status')}</th><th>{t('cin.reads_when')}</th><th>{t('cin.reads_via')}</th></tr></thead>
                <tbody>
                  {reads.items.map((r) => (
                    <tr key={r.user_id}>
                      <td>{r.name}{r.employee_code && <div className="sub2">{r.employee_code}</div>}{!r.in_audience && <div className="sub2">{t('cin.reads_left_audience')}</div>}</td>
                      <td><StatusBadge tone={READ_TONE[r.state]}>{t(`cin.read_${r.state}`)}</StatusBadge></td>
                      <td>{formatDateTime(locale, r.confirmed_at ?? r.read_at)}</td>
                      <td>{r.via ? t(`cin.via_${r.via}`) : '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </section>
          )}

          {open.event && canEvents && (
            <section style={{ display: 'grid', gap: 8 }} aria-label={t('cin.event')}>
              <h3>{t('cin.event')}</h3>
              <p>{formatDateTime(locale, open.event.starts_at)}{open.event.location_text ? ` · ${open.event.location_text}` : ''} {open.event.status === 'cancelled' && <StatusBadge tone="er">{t('cin.event_cancelled')}</StatusBadge>}</p>
              {open.event.registration_required && <p className="sub2">{open.event.capacity === null ? t('cin.event_registered_count', { n: open.event.registered_count }) : t('cin.event_capacity', { n: open.event.registered_count, max: open.event.capacity })}</p>}
              {regs.length > 0 && (
                <table className="table">
                  <thead><tr><th>{t('cin.reads_person')}</th><th>{t('cin.status')}</th><th /></tr></thead>
                  <tbody>
                    {regs.map((r) => (
                      <tr key={r.id}>
                        <td>{r.name}{r.employee_code && <div className="sub2">{r.employee_code}</div>}</td>
                        <td>{t(`cin.reg_${r.status}`)}</td>
                        <td>{r.status !== 'cancelled' && open.event?.status === 'scheduled' && (
                          <span style={{ display: 'flex', gap: 4 }}>
                            <button type="button" className="btn btn-sm" onClick={() => void attendance(open, r, true)}>{t('cin.reg_mark_attended')}</button>
                            <button type="button" className="btn btn-sm" onClick={() => void attendance(open, r, false)}>{t('cin.reg_mark_no_show')}</button>
                          </span>
                        )}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
              {open.event.status === 'scheduled' && <div><button type="button" className="btn btn-sec" onClick={() => void cancelEvent(open)}>{t('cin.event_cancel')}</button></div>}
            </section>
          )}
        </section>
      )}
    </div>
  )
}
