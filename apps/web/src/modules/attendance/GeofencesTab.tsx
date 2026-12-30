'use client'

import { useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formErrors } from '@/lib/errors'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn } from '@/ui/components/DataTable'
import { Modal } from '@/ui/components/Modal'
import { Notice } from '@/ui/components/Notice'
import { EmptyState } from '@/ui/components/States'
import type { Geofence } from './attendance'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type Option = { id: string; name: string }

/**
 * ASI-3 · Geocercas para marcar desde la app: de una sede o puntos de trabajo sin sede (los de una cuadrilla).
 * El radio de la sede se edita en la sede; aquí van las zonas adicionales. Archivar no cambia lo ya marcado.
 */
export function GeofencesTab({ toast }: { toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const [sites, setSites] = useState<Option[]>([])
  const [reloadKey, setReloadKey] = useState(0)
  const [editing, setEditing] = useState<Geofence | 'new' | null>(null)

  useEffect(() => {
    void api.get<{ data: Option[] }>('/sites?per_page=100').then((r) => setSites(r.data)).catch(loadFailed(() => setSites([])))
  }, [])

  async function act(g: Geofence, action: 'archive' | 'restore') {
    try {
      await api.post(`/geofences/${g.id}/${action}`, {})
      setReloadKey((k) => k + 1)
      toast(t(action === 'archive' ? 'att.geofence_archived' : 'att.geofence_restored'))
    } catch (err) {
      toast(formErrors(err, t).general ?? t('att.error'), 'error')
    }
  }

  const columns: Array<TableColumn<Geofence>> = [
    { key: 'name', label: t('att.geofence_name'), hideable: false, render: (r) => <b>{r.name}</b> },
    { key: 'site', label: t('att.site'), render: (r) => r.site_name ?? t('att.geofence_work_point') },
    { key: 'radius', label: t('att.geofence_radius'), render: (r) => t('att.meters', { m: r.radius_m }) },
    { key: 'status', label: t('att.status'), render: (r) => <span className={`st ${r.status === 'active' ? 'ok' : 'ne'}`}>{t(`att.geofence_status_${r.status}`)}</span> },
  ]

  return (
    <>
      <Notice tone="info">{t('att.geofences_help')}</Notice>
      <DataTable<Geofence>
        resource="geofences"
        endpoint="/geofences"
        defaultSort="name"
        searchLabel={t('att.geofence_search')}
        reloadKey={reloadKey}
        rowKey={(r) => r.id}
        columns={columns}
        toolbar={can('time.geofences.create') ? () => <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>{t('att.geofence_new')}</button> : undefined}
        empty={<EmptyState title={t('att.geofences_empty_title')} text={t('att.geofences_empty_text')} />}
        rowActions={(r) => (
          <div className="d-flex gap-1">
            {can('time.geofences.update') && r.status === 'active' && <button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing(r)}>{t('att.geofence_edit')}</button>}
            {r.allowed_actions.includes('archive') && can('time.geofences.archive') && <button type="button" className="btn btn-ter btn-sm" onClick={() => { void act(r, 'archive') }}>{t('att.geofence_archive')}</button>}
            {r.allowed_actions.includes('restore') && can('time.geofences.restore') && <button type="button" className="btn btn-ter btn-sm" onClick={() => { void act(r, 'restore') }}>{t('att.geofence_restore')}</button>}
          </div>
        )}
      />
      {editing && <GeofenceForm geofence={editing === 'new' ? null : editing} sites={sites} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); setReloadKey((k) => k + 1); toast(t('att.geofence_saved')) }} toast={toast} />}
    </>
  )
}

function GeofenceForm({ geofence, sites, onClose, onSaved, toast }: { geofence: Geofence | null; sites: Option[]; onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const [form, setForm] = useState({
    name: geofence?.name ?? '', site_id: geofence?.site_id ?? '',
    latitude: geofence ? String(geofence.latitude) : '', longitude: geofence ? String(geofence.longitude) : '', radius_m: geofence ? String(geofence.radius_m) : '150',
  })
  const [errors, setErrors] = useState<Record<string, string>>({})

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setErrors({})
    const body = { name: form.name, site_id: form.site_id || null, latitude: form.latitude, longitude: form.longitude, radius_m: form.radius_m }
    try {
      if (geofence) await api.request(`/geofences/${geofence.id}`, 'PATCH', body)
      else await api.post('/geofences', body)
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }

  const field = (key: 'name' | 'latitude' | 'longitude' | 'radius_m', label: string, inputMode?: 'decimal' | 'numeric') => (
    <div className="mb-3">
      <label className="form-label" htmlFor={`gf-${key}`}>{label} *</label>
      <input id={`gf-${key}`} inputMode={inputMode} className={`form-control${errors[key] ? ' is-invalid' : ''}`} value={form[key]} onChange={(e) => setForm((f) => ({ ...f, [key]: e.target.value }))} />
      {errors[key] && <div className="invalid-feedback" role="alert">{errors[key]}</div>}
    </div>
  )

  return (
    <Modal title={t(geofence ? 'att.geofence_edit' : 'att.geofence_new')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="att-geofence" className="btn btn-primary">{t('common.save')}</button>
    </>}>
      <form id="att-geofence" onSubmit={submit} noValidate>
        {field('name', t('att.geofence_name'))}
        <div className="mb-3">
          <label className="form-label" htmlFor="gf-site">{t('att.site')}</label>
          <select id="gf-site" className="form-select" value={form.site_id} onChange={(e) => setForm((f) => ({ ...f, site_id: e.target.value }))}>
            <option value="">{t('att.geofence_work_point')}</option>
            {sites.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </div>
        <div className="row g-2">
          <div className="col-sm-6">{field('latitude', t('att.latitude'), 'decimal')}</div>
          <div className="col-sm-6">{field('longitude', t('att.longitude'), 'decimal')}</div>
        </div>
        {field('radius_m', t('att.geofence_radius'), 'numeric')}
      </form>
    </Modal>
  )
}
