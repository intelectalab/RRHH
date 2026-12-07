'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn } from '@/ui/components/DataTable'
import { Modal } from '@/ui/components/Modal'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'
import { PUNCH_KINDS, newIdempotencyKey, type AttendanceCrew, type CrewMember, type Geofence, type MyCrew, type PunchKind } from './attendance'
import { currentPosition, readImage } from './offlineQueue'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type Option = { id: string; name: string }
type EmploymentOption = { id: string; person_name?: string | null; employee_code: string }

/**
 * Tiempo → Cuadrillas (ASI-5). El supervisor marca la entrada o salida de los integrantes de su cuadrilla, uno a
 * uno o en bloque, con su ubicación y una foto del grupo; RRHH arma las cuadrillas con su punto de trabajo e
 * integrantes con vigencia. Quién puede marcar a quién lo decide el servidor.
 */
export function CrewsScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  return (
    <>
      <PageHeader title={t('crew.title')} sub={t('crew.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {can('time.punches.create_for_crew') && <MyCrews toast={toast} />}
        {can('time.crews.view') && <CrewsAdmin toast={toast} />}
      </main>
      {toastNode}
    </>
  )
}

function MyCrews({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const [crews, setCrews] = useState<MyCrew[] | null>(null)
  const [failed, setFailed] = useState(false)

  const load = useCallback(async () => {
    try {
      setCrews((await api.get<{ data: MyCrew[] }>('/me/crews')).data)
      setFailed(false)
    } catch {
      setFailed(true)
    }
  }, [])

  useEffect(() => { void load() }, [load])

  return (
    <section className="mb-4" aria-labelledby="crew-mine">
      <h2 className="h5" id="crew-mine">{t('crew.mine_title')}</h2>
      {failed && <Notice tone="error">{t('crew.load_error')}</Notice>}
      {crews && crews.length === 0 && <EmptyState title={t('crew.mine_empty_title')} text={t('crew.mine_empty_text')} />}
      {crews?.map((c) => <CrewPunchCard key={c.id} crew={c} dateLabel={formatDate(locale, c.date)} onDone={() => { void load() }} toast={toast} />)}
    </section>
  )
}

function CrewPunchCard({ crew, dateLabel, onDone, toast }: { crew: MyCrew; dateLabel: string; onDone: () => void; toast: Toast }) {
  const { t } = useT()
  const [selected, setSelected] = useState<string[]>([])
  const [photo, setPhoto] = useState<{ base64: string; mime: string } | null>(null)
  const [busy, setBusy] = useState<PunchKind | null>(null)

  const toggle = (id: string) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]))
  const all = crew.members.map((m) => m.employment_id)

  async function punch(kind: PunchKind) {
    setBusy(kind)
    try {
      const position = await currentPosition()
      const res = await api.post<{ data: { results: Array<{ status: string }> } }>(`/attendance-crews/${crew.id}/punches`, {
        kind, employment_ids: selected, client_id: newIdempotencyKey().slice(0, 36), ...(position ?? {}),
        ...(photo ? { photo: photo.base64, photo_mime: photo.mime } : {}),
      })
      toast(t('crew.punched', { n: res.data.results.length, kind: t(`att.kind_${kind}`) }))
      setSelected([])
      setPhoto(null)
      onDone()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('att.error'), 'error')
    } finally {
      setBusy(null)
    }
  }

  return (
    <section className="card mb-3" aria-labelledby={`crew-${crew.id}`}>
      <div className="card-body">
        <h3 className="h6" id={`crew-${crew.id}`}>{crew.name}{' '}<span className="sub2">{crew.geofence_name ? t('crew.card_meta_point', { date: dateLabel, point: crew.geofence_name }) : t('crew.card_meta', { date: dateLabel })}</span></h3>
        {crew.members.length === 0
          ? <p className="sub2">{t('crew.no_members')}</p>
          : (
            <>
              <div className="form-check mb-1">
                <input id={`crew-all-${crew.id}`} type="checkbox" className="form-check-input" checked={selected.length === all.length}
                  onChange={(e) => setSelected(e.target.checked ? all : [])} />
                <label className="form-check-label" htmlFor={`crew-all-${crew.id}`}>{t('crew.select_all')}</label>
              </div>
              <ul className="list-unstyled mb-2">
                {crew.members.map((m) => (
                  <li key={m.employment_id} className="form-check">
                    <input id={`crew-m-${crew.id}-${m.employment_id}`} type="checkbox" className="form-check-input" checked={selected.includes(m.employment_id)} onChange={() => toggle(m.employment_id)} />
                    <label className="form-check-label" htmlFor={`crew-m-${crew.id}-${m.employment_id}`}>
                      {m.employee_name}
                      <span className="sub2">{m.last_kind ? t('crew.last', { kind: t(`att.kind_${m.last_kind}`), time: (m.last_time ?? '').slice(0, 5) }) : t('crew.no_punch')}</span>
                    </label>
                  </li>
                ))}
              </ul>
              <div className="mb-2">
                <label className="form-label" htmlFor={`crew-photo-${crew.id}`}>{t('crew.photo')}</label>
                <input id={`crew-photo-${crew.id}`} type="file" accept="image/jpeg,image/png,image/webp" capture="environment" className="form-control"
                  onChange={(e) => { const f = e.target.files?.[0]; if (f) void readImage(f).then(setPhoto) }} />
              </div>
              <div className="d-flex flex-wrap gap-2" role="group" aria-label={t('att.punch_group')}>
                {PUNCH_KINDS.map((k) => (
                  <button key={k} type="button" className={k === 'in' ? 'btn btn-primary' : 'btn btn-sec'} disabled={busy !== null || selected.length === 0} onClick={() => { void punch(k) }}>
                    {busy === k && <span className="spin" aria-hidden="true" />}{t(`att.kind_${k}`)}
                  </button>
                ))}
              </div>
            </>
          )}
      </div>
    </section>
  )
}

function CrewsAdmin({ toast }: { toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const [reloadKey, setReloadKey] = useState(0)
  const [editing, setEditing] = useState<AttendanceCrew | 'new' | null>(null)
  const [detail, setDetail] = useState<string | null>(null)

  const columns: Array<TableColumn<AttendanceCrew>> = [
    { key: 'name', label: t('crew.name'), hideable: false, render: (r) => <b>{r.name}</b> },
    { key: 'supervisor', label: t('crew.supervisor'), render: (r) => r.supervisor_name ?? '' },
    { key: 'point', label: t('crew.work_point'), render: (r) => r.geofence_name ?? r.site_name ?? t('crew.no_point') },
    { key: 'members', label: t('crew.members'), render: (r) => String(r.member_count) },
    { key: 'status', label: t('att.status'), render: (r) => <span className={`st ${r.status === 'active' ? 'ok' : 'ne'}`}>{t(`crew.status_${r.status}`)}</span> },
  ]

  return (
    <section aria-labelledby="crew-admin">
      <h2 className="h5" id="crew-admin">{t('crew.admin_title')}</h2>
      <DataTable<AttendanceCrew>
        resource="attendance-crews"
        endpoint="/attendance-crews"
        defaultSort="name"
        searchLabel={t('crew.search')}
        reloadKey={reloadKey}
        rowKey={(r) => r.id}
        columns={columns}
        toolbar={can('time.crews.create') ? () => <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>{t('crew.new')}</button> : undefined}
        empty={<EmptyState title={t('crew.empty_title')} text={t('crew.empty_text')} />}
        rowActions={(r) => <button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(r.id)}>{t('crew.detail')}</button>}
      />
      {editing && <CrewForm crew={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); setReloadKey((k) => k + 1); toast(t('crew.saved')) }} toast={toast} />}
      {detail && <CrewPanel id={detail} onClose={() => setDetail(null)} onEdit={(c) => setEditing(c)} onChanged={() => setReloadKey((k) => k + 1)} toast={toast} />}
    </section>
  )
}

function useEmployments(): EmploymentOption[] {
  const [rows, setRows] = useState<EmploymentOption[]>([])
  useEffect(() => {
    void api.get<{ data: EmploymentOption[] }>('/employments?filter[status]=active&sort=person_name&per_page=100').then((r) => setRows(r.data)).catch(() => setRows([]))
  }, [])
  return rows
}

function CrewForm({ crew, onClose, onSaved, toast }: { crew: AttendanceCrew | null; onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const employments = useEmployments()
  const [sites, setSites] = useState<Option[]>([])
  const [points, setPoints] = useState<Geofence[]>([])
  const [form, setForm] = useState({ name: crew?.name ?? '', supervisor_employment_id: crew?.supervisor_employment_id ?? '', site_id: crew?.site_id ?? '', geofence_id: crew?.geofence_id ?? '' })
  const [errors, setErrors] = useState<Record<string, string>>({})

  useEffect(() => {
    void api.get<{ data: Option[] }>('/sites?per_page=100').then((r) => setSites(r.data)).catch(() => setSites([]))
    void api.get<{ data: Geofence[] }>('/geofences?filter[status]=active').then((r) => setPoints(r.data)).catch(() => setPoints([]))
  }, [])

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setErrors({})
    const body = { name: form.name, supervisor_employment_id: form.supervisor_employment_id, site_id: form.site_id || null, geofence_id: form.geofence_id || null }
    try {
      if (crew) await api.request(`/attendance-crews/${crew.id}`, 'PATCH', body)
      else await api.post('/attendance-crews', body)
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }

  return (
    <Modal title={t(crew ? 'crew.edit' : 'crew.new')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="crew-form" className="btn btn-primary">{t('common.save')}</button>
    </>}>
      <form id="crew-form" onSubmit={submit} noValidate>
        <div className="mb-3">
          <label className="form-label" htmlFor="crew-name">{t('crew.name')} *</label>
          <input id="crew-name" className={`form-control${errors.name ? ' is-invalid' : ''}`} value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} />
          {errors.name && <div className="invalid-feedback" role="alert">{errors.name}</div>}
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="crew-sup">{t('crew.supervisor')} *</label>
          <select id="crew-sup" className={`form-select${errors.supervisor_employment_id ? ' is-invalid' : ''}`} value={form.supervisor_employment_id} onChange={(e) => setForm((f) => ({ ...f, supervisor_employment_id: e.target.value }))}>
            <option value="">{t('crew.choose')}</option>
            {employments.map((m) => <option key={m.id} value={m.id}>{m.person_name ?? m.employee_code}</option>)}
          </select>
          {errors.supervisor_employment_id && <div className="invalid-feedback" role="alert">{errors.supervisor_employment_id}</div>}
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="crew-site">{t('att.site')}</label>
          <select id="crew-site" className="form-select" value={form.site_id} onChange={(e) => setForm((f) => ({ ...f, site_id: e.target.value }))}>
            <option value="">{t('att.no_site')}</option>
            {sites.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="crew-point">{t('crew.work_point')}</label>
          <select id="crew-point" className="form-select" value={form.geofence_id} onChange={(e) => setForm((f) => ({ ...f, geofence_id: e.target.value }))}>
            <option value="">{t('crew.no_point')}</option>
            {points.map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}
          </select>
        </div>
      </form>
    </Modal>
  )
}

function CrewPanel({ id, onClose, onEdit, onChanged, toast }: { id: string; onClose: () => void; onEdit: (c: AttendanceCrew) => void; onChanged: () => void; toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const employments = useEmployments()
  const [crew, setCrew] = useState<AttendanceCrew | null>(null)
  const [form, setForm] = useState({ employment_id: '', valid_from: '' })
  const [errors, setErrors] = useState<Record<string, string>>({})

  const load = useCallback(async () => {
    setCrew((await api.get<{ data: AttendanceCrew }>(`/attendance-crews/${id}`)).data)
  }, [id])
  useEffect(() => { void load().catch(() => setCrew(null)) }, [load])

  async function run(fn: () => Promise<unknown>, done: string) {
    try {
      await fn()
      toast(t(done))
      await load()
      onChanged()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }

  const canEdit = can('time.crews.update') && crew?.status === 'active'
  return (
    <SidePanel title={crew?.name ?? t('crew.detail')} onClose={onClose} closeLabel={t('common.close')} footer={crew && (
      <div className="d-flex gap-2">
        {canEdit && <button type="button" className="btn btn-sec" onClick={() => onEdit(crew)}>{t('crew.edit')}</button>}
        {crew.allowed_actions.includes('archive') && can('time.crews.archive') && <button type="button" className="btn btn-ter" onClick={() => { void run(() => api.post(`/attendance-crews/${crew.id}/archive`, {}), 'crew.archived') }}>{t('crew.archive')}</button>}
        {crew.allowed_actions.includes('restore') && can('time.crews.restore') && <button type="button" className="btn btn-ter" onClick={() => { void run(() => api.post(`/attendance-crews/${crew.id}/restore`, {}), 'crew.restored') }}>{t('crew.restore')}</button>}
      </div>
    )}>
      {!crew && <span className="esq" style={{ width: 240 }} />}
      {crew && (
        <>
          <dl className="ficha mb-3">
            <dt>{t('crew.supervisor')}</dt><dd>{crew.supervisor_name}</dd>
            <dt>{t('crew.work_point')}</dt><dd>{crew.geofence_name ?? crew.site_name ?? t('crew.no_point')}</dd>
            <dt>{t('att.status')}</dt><dd>{t(`crew.status_${crew.status}`)}</dd>
          </dl>
          <h3 className="h6">{t('crew.members')}</h3>
          {(crew.members ?? []).length === 0 && <p className="sub2">{t('crew.no_members')}</p>}
          <ul className="list-unstyled">
            {(crew.members ?? []).map((m: CrewMember) => (
              <li key={m.id} className="mb-1">
                <b>{m.employee_name}</b>{' '}
                <span className="sub2">{m.valid_to ? t('crew.period_closed', { from: formatDate(locale, m.valid_from), to: formatDate(locale, m.valid_to) }) : t('crew.period_open', { from: formatDate(locale, m.valid_from) })}</span>
                {canEdit && !m.valid_to && <button type="button" className="btn btn-link btn-sm" onClick={() => { void run(() => api.post(`/attendance-crews/${crew.id}/members/${m.id}/end`, {}), 'crew.member_ended') }}>{t('crew.end_member')}</button>}
              </li>
            ))}
          </ul>
          {canEdit && (
            <form onSubmit={(e) => { e.preventDefault(); void run(() => api.post(`/attendance-crews/${crew.id}/members`, { employment_id: form.employment_id, ...(form.valid_from ? { valid_from: form.valid_from } : {}) }), 'crew.member_added') }} noValidate>
              <div className="mb-2">
                <label className="form-label" htmlFor="crew-add">{t('crew.add_member')}</label>
                <select id="crew-add" className={`form-select${errors.employment_id ? ' is-invalid' : ''}`} value={form.employment_id} onChange={(e) => setForm((f) => ({ ...f, employment_id: e.target.value }))}>
                  <option value="">{t('crew.choose')}</option>
                  {employments.map((m) => <option key={m.id} value={m.id}>{m.person_name ?? m.employee_code}</option>)}
                </select>
                {errors.employment_id && <div className="invalid-feedback" role="alert">{errors.employment_id}</div>}
              </div>
              <div className="mb-2">
                <label className="form-label" htmlFor="crew-from">{t('crew.valid_from')}</label>
                <input id="crew-from" type="date" className="form-control" value={form.valid_from} onChange={(e) => setForm((f) => ({ ...f, valid_from: e.target.value }))} />
              </div>
              <button type="submit" className="btn btn-sec btn-sm" disabled={!form.employment_id}>{t('crew.add')}</button>
            </form>
          )}
        </>
      )}
    </SidePanel>
  )
}
