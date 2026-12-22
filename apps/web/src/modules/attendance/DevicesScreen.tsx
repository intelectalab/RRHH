'use client'

import { useEffect, useState, type FormEvent } from 'react'
import { api } from '@/lib/api'
import { formErrors } from '@/lib/errors'
import { formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { DataTable, type TableColumn, type TableFilter } from '@/ui/components/DataTable'
import { Modal } from '@/ui/components/Modal'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState } from '@/ui/components/States'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { GeofencesTab } from './GeofencesTab'
import { DEVICE_CONNECTORS, DEVICE_KINDS, deviceActions, type AttendanceNetwork, type IngestSummary, type PunchDevice, type UnmatchedPunch } from './attendance'

type Toast = (text: string, kind?: 'ok' | 'error') => void
type Option = { id: string; name: string }
type EmploymentOption = { id: string; person_name?: string | null; employee_code: string }

/**
 * Tiempo → Dispositivos de marcación (ASI-2, ASI-4, ASI-7): kioskos y relojes de cada sede con su credencial
 * (se muestra una sola vez), mapeo de identificadores del reloj, carga del archivo de marcas, redes permitidas
 * para la marcación web, geocercas de la marcación desde la app (ASI-3) y bandeja de marcas sin mapear.
 */
export function DevicesScreen() {
  const { t } = useT()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState('devices')
  const { can } = useSession()
  return (
    <>
      <PageHeader title={t('att.devices_title')} sub={t('att.devices_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs label={t('att.devices_title')} value={tab} onChange={setTab} items={[
          { id: 'devices', label: t('att.tab_devices'), content: <DevicesTab toast={toast} /> },
          { id: 'unmatched', label: t('att.tab_unmatched'), content: <UnmatchedTab toast={toast} /> },
          { id: 'networks', label: t('att.tab_networks'), content: <NetworksTab toast={toast} /> },
          ...(can('time.geofences.view') ? [{ id: 'geofences', label: t('att.tab_geofences'), content: <GeofencesTab toast={toast} /> }] : []),
        ]} />
      </main>
      {toastNode}
    </>
  )
}

function useSites(): Option[] {
  const [sites, setSites] = useState<Option[]>([])
  useEffect(() => {
    void api.get<{ data: Option[] }>('/sites?per_page=100').then((r) => setSites(r.data)).catch(() => setSites([]))
  }, [])
  return sites
}

function DevicesTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [reloadKey, setReloadKey] = useState(0)
  const [creating, setCreating] = useState(false)
  const [detail, setDetail] = useState<string | null>(null)
  const [token, setToken] = useState<{ device: PunchDevice; token: string } | null>(null)

  const columns: Array<TableColumn<PunchDevice>> = [
    { key: 'name', label: t('att.device'), hideable: false, render: (r) => <><b>{r.name}</b><span className="sub2">{r.code}</span></> },
    { key: 'kind', label: t('att.device_kind'), render: (r) => t(`att.device_kind_${r.kind}`) },
    { key: 'site', label: t('att.site'), render: (r) => r.site_name ?? '—' },
    { key: 'sync', label: t('att.last_sync'), render: (r) => r.last_sync_at ? formatDateTime(locale, r.last_sync_at) : '—' },
    { key: 'unmatched', label: t('att.pending_unmatched'), render: (r) => String(r.pending_unmatched ?? 0) },
    { key: 'status', label: t('att.status'), render: (r) => <span className={`st ${r.status === 'active' ? 'ok' : 'ne'}`}>{t(`att.device_status_${r.status}`)}</span> },
  ]
  const filters: TableFilter[] = [
    { key: 'status', label: t('att.status'), options: ['active', 'inactive', 'lost'].map((s) => ({ value: s, label: t(`att.device_status_${s}`) })) },
    { key: 'kind', label: t('att.device_kind'), options: DEVICE_KINDS.map((k) => ({ value: k, label: t(`att.device_kind_${k}`) })) },
  ]

  return (
    <>
      <DataTable<PunchDevice>
        resource="punch-devices"
        endpoint="/punch-devices"
        defaultSort="name"
        searchLabel={t('att.device_search')}
        reloadKey={reloadKey}
        rowKey={(r) => r.id}
        columns={columns}
        filters={filters}
        toolbar={can('time.devices.create') ? () => <button type="button" className="btn btn-primary" onClick={() => setCreating(true)}>{t('att.device_new')}</button> : undefined}
        empty={<EmptyState title={t('att.devices_empty_title')} text={t('att.devices_empty_text')} />}
        rowActions={(r) => <button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(r.id)}>{t('att.detail')}</button>}
      />
      {creating && <DeviceForm onClose={() => setCreating(false)} onSaved={(d) => { setCreating(false); setReloadKey((k) => k + 1); if (d.device_token) setToken({ device: d, token: d.device_token }) }} toast={toast} />}
      {detail && <DevicePanel id={detail} onClose={() => setDetail(null)} onChanged={() => setReloadKey((k) => k + 1)} onToken={(d, tk) => setToken({ device: d, token: tk })} toast={toast} />}
      {token && (
        <Modal title={t('att.token_title')} onClose={() => setToken(null)} footer={<button type="button" className="btn btn-primary" onClick={() => setToken(null)}>{t('att.token_done')}</button>}>
          <Notice tone="warn">{t('att.token_once')}</Notice>
          <p className="mb-1">{t('att.token_for', { name: token.device.name })}</p>
          <code className="d-block p-2 mb-2" style={{ wordBreak: 'break-all' }}>{token.token}</code>
          {token.device.kind === 'kiosk' && <p className="sub2 mb-0">{t('att.kiosk_url', { url: `/kiosko/${token.device.id}` })}</p>}
        </Modal>
      )}
    </>
  )
}

function DeviceForm({ device, onClose, onSaved, toast }: { device?: PunchDevice; onClose: () => void; onSaved: (d: PunchDevice) => void; toast: Toast }) {
  const { t } = useT()
  const sites = useSites()
  const [form, setForm] = useState({ code: device?.code ?? '', name: device?.name ?? '', kind: device?.kind ?? 'kiosk', site_id: device?.site_id ?? '', connector: device?.connector ?? 'api_json', timezone: device?.timezone ?? '', serial_number: device?.serial_number ?? '' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [k]: e.target.value }))

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    const body = { ...form, site_id: form.site_id || null, timezone: form.timezone || null, serial_number: form.serial_number || null }
    try {
      const res = device
        ? await api.request<{ data: PunchDevice }>(`/punch-devices/${device.id}`, 'PATCH', body)
        : await api.post<{ data: PunchDevice }>('/punch-devices', body)
      toast(t('att.device_saved'))
      onSaved(res.data)
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    } finally {
      setBusy(false)
    }
  }

  const field = (k: 'code' | 'name' | 'timezone' | 'serial_number', required = false) => (
    <div className="mb-3">
      <label className="form-label" htmlFor={`dv-${k}`}>{t(`att.device_${k}`)}{required ? ' *' : ''}</label>
      <input id={`dv-${k}`} className={`form-control${errors[k] ? ' is-invalid' : ''}`} value={form[k]} onChange={set(k)} />
      {errors[k] && <div className="invalid-feedback" role="alert">{errors[k]}</div>}
    </div>
  )

  return (
    <Modal title={t(device ? 'att.device_edit' : 'att.device_new')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="att-device" className="btn btn-primary" disabled={busy}>{busy && <span className="spin" aria-hidden="true" />}{t('common.save')}</button>
    </>}>
      <form id="att-device" onSubmit={submit} noValidate>
        {field('code', true)}
        {field('name', true)}
        <div className="mb-3">
          <label className="form-label" htmlFor="dv-kind">{t('att.device_kind')} *</label>
          <select id="dv-kind" className="form-select" value={form.kind} onChange={set('kind')}>
            {DEVICE_KINDS.map((k) => <option key={k} value={k}>{t(`att.device_kind_${k}`)}</option>)}
          </select>
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="dv-site">{t('att.site')}</label>
          <select id="dv-site" className={`form-select${errors.site_id ? ' is-invalid' : ''}`} value={form.site_id} onChange={set('site_id')}>
            <option value="">{t('att.no_site')}</option>
            {sites.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
          {errors.site_id && <div className="invalid-feedback" role="alert">{errors.site_id}</div>}
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="dv-connector">{t('att.connector')}</label>
          <select id="dv-connector" className="form-select" value={form.connector} onChange={set('connector')}>
            {DEVICE_CONNECTORS.map((c) => <option key={c} value={c}>{t(`att.connector_${c}`)}</option>)}
          </select>
        </div>
        {field('timezone')}
        {field('serial_number')}
      </form>
    </Modal>
  )
}

function DevicePanel({ id, onClose, onChanged, onToken, toast }: { id: string; onClose: () => void; onChanged: () => void; onToken: (d: PunchDevice, token: string) => void; toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [device, setDevice] = useState<PunchDevice | null>(null)
  const [maps, setMaps] = useState<Array<{ id: string; device_user_id: string; employee_name: string; employee_code: string }>>([])
  const [employments, setEmployments] = useState<EmploymentOption[]>([])
  const [mapForm, setMapForm] = useState({ device_user_id: '', employment_id: '' })
  const [editing, setEditing] = useState(false)
  const [summary, setSummary] = useState<IngestSummary | null>(null)
  const [busy, setBusy] = useState(false)

  const load = async () => {
    const [d, m] = await Promise.all([
      api.get<{ data: PunchDevice }>(`/punch-devices/${id}`),
      api.get<{ data: Array<{ id: string; device_user_id: string; employee_name: string; employee_code: string }> }>(`/punch-devices/${id}/user-maps`),
    ])
    setDevice(d.data)
    setMaps(m.data)
  }
  useEffect(() => {
    void load().catch(() => toast(t('att.load_error'), 'error'))
    if (can('time.devices.update')) void api.get<{ data: EmploymentOption[] }>('/employments?filter[status]=active&sort=person_name&per_page=100').then((r) => setEmployments(r.data)).catch(() => setEmployments([]))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id])

  async function act(action: 'disable' | 'enable' | 'rotate_token') {
    if (!device) return
    setBusy(true)
    try {
      if (action === 'rotate_token') {
        const res = await api.post<{ data: PunchDevice }>(`/punch-devices/${device.id}/rotate-token`, {})
        if (res.data.device_token) onToken(res.data, res.data.device_token)
      } else {
        await api.post(`/punch-devices/${device.id}/${action}`, {})
        toast(t(`att.device_done_${action}`))
      }
      await load()
      onChanged()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('att.error'), 'error')
    } finally {
      setBusy(false)
    }
  }

  async function saveMap(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    try {
      await api.post(`/punch-devices/${id}/user-maps`, mapForm)
      setMapForm({ device_user_id: '', employment_id: '' })
      toast(t('att.map_saved'))
      await load()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('att.error'), 'error')
    }
  }

  async function upload(file: File | undefined) {
    if (!file) return
    setBusy(true)
    try {
      const res = await api.upload<{ data: IngestSummary }>(`/punch-devices/${id}/punch-file`, file, file.name)
      setSummary(res.data)
      await load()
      onChanged()
    } catch (err) {
      toast(formErrors(err, t).general ?? t('att.error'), 'error')
    } finally {
      setBusy(false)
    }
  }

  const actions = device ? deviceActions(device) : []
  return (
    <SidePanel title={device?.name ?? t('att.detail')} onClose={onClose} closeLabel={t('common.close')} footer={device && actions.length > 0 ? <>
      {can('time.devices.update') && <button type="button" className="btn btn-sec" onClick={() => setEditing(true)}>{t('att.device_edit')}</button>}
      {actions.map((a) => <button key={a} type="button" className="btn btn-sec" disabled={busy} onClick={() => { void act(a) }}>{t(`att.device_action_${a}`)}</button>)}
    </> : undefined}>
      {!device && <span className="esq" style={{ width: 240 }} />}
      {device && (
        <>
          <dl className="ficha mb-3">
            <dt>{t('att.status')}</dt><dd>{t(`att.device_status_${device.status}`)}</dd>
            <dt>{t('att.device_kind')}</dt><dd>{t(`att.device_kind_${device.kind}`)} · {t(`att.connector_${device.connector}`)}</dd>
            <dt>{t('att.site')}</dt><dd>{device.site_name ?? '—'}{device.timezone && <span className="sub2"> · {device.timezone}</span>}</dd>
            <dt>{t('att.last_sync')}</dt><dd>{device.last_sync_at ? formatDateTime(locale, device.last_sync_at) : '—'}</dd>
          </dl>
          {device.kind === 'kiosk' && <p className="sub2">{t('att.kiosk_url', { url: `/kiosko/${device.id}` })}</p>}
          {device.kind !== 'kiosk' && (
            <>
              <h3 className="h6">{t('att.maps_title')}</h3>
              {maps.length === 0 ? <p className="sub2">{t('att.maps_empty')}</p> : (
                <ul className="list-unstyled">
                  {maps.map((m) => <li key={m.id}><b>{m.device_user_id}</b> → {m.employee_name} <span className="sub2">{m.employee_code}</span></li>)}
                </ul>
              )}
              {can('time.devices.update') && (
                <form className="row g-2 mb-3" onSubmit={saveMap} noValidate>
                  <div className="col-4">
                    <label className="form-label" htmlFor="map-user">{t('att.device_user_id')}</label>
                    <input id="map-user" className="form-control" value={mapForm.device_user_id} onChange={(e) => setMapForm((f) => ({ ...f, device_user_id: e.target.value }))} />
                  </div>
                  <div className="col-8">
                    <label className="form-label" htmlFor="map-emp">{t('att.employee')}</label>
                    <select id="map-emp" className="form-select" value={mapForm.employment_id} onChange={(e) => setMapForm((f) => ({ ...f, employment_id: e.target.value }))}>
                      <option value="">—</option>
                      {employments.map((o) => <option key={o.id} value={o.id}>{o.person_name ?? o.employee_code} · {o.employee_code}</option>)}
                    </select>
                  </div>
                  <div className="col-12"><button type="submit" className="btn btn-sec btn-sm">{t('att.map_save')}</button></div>
                </form>
              )}
              {can('time.devices.update') && (
                <div className="mb-3">
                  <label className="form-label" htmlFor="punch-file">{t('att.upload_file')}</label>
                  <input id="punch-file" type="file" className="form-control" disabled={busy} accept=".csv,.txt,.dat" onChange={(e) => { void upload(e.target.files?.[0]) }} />
                  <div className="form-text">{t(`att.upload_hint_${device.connector}`)}</div>
                </div>
              )}
              {summary && (
                <Notice tone={summary.rejected.length > 0 || summary.unmatched > 0 ? 'warn' : 'ok'}>
                  {t('att.ingest_summary', { recorded: summary.recorded, already: summary.already_received, unmatched: summary.unmatched, rejected: summary.rejected.length })}
                </Notice>
              )}
            </>
          )}
        </>
      )}
      {editing && device && <DeviceForm device={device} onClose={() => setEditing(false)} onSaved={() => { setEditing(false); void load(); onChanged() }} toast={toast} />}
    </SidePanel>
  )
}

function UnmatchedTab({ toast }: { toast: Toast }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [reloadKey, setReloadKey] = useState(0)
  const [resolving, setResolving] = useState<UnmatchedPunch | null>(null)

  async function discard(r: UnmatchedPunch) {
    try {
      await api.post(`/attendance-unmatched-punches/${r.id}/discard`, {})
      toast(t('att.unmatched_discarded'))
      setReloadKey((k) => k + 1)
    } catch (err) {
      toast(formErrors(err, t).general ?? t('att.error'), 'error')
    }
  }

  const columns: Array<TableColumn<UnmatchedPunch>> = [
    { key: 'device', label: t('att.device'), hideable: false, render: (r) => r.device_name ?? '—' },
    { key: 'user', label: t('att.device_user_id'), render: (r) => <b>{r.device_user_id}</b> },
    { key: 'when', label: t('att.when'), render: (r) => formatDateTime(locale, r.punched_at) },
    { key: 'kind', label: t('att.kind'), render: (r) => r.kind ? t(`att.kind_${r.kind}`) : '—' },
    { key: 'source', label: t('att.source'), render: (r) => t(`att.source_${r.source}`) },
  ]
  const filters: TableFilter[] = [
    { key: 'status', label: t('att.status'), options: ['pending', 'resolved', 'discarded'].map((s) => ({ value: s, label: t(`att.unmatched_status_${s}`) })) },
  ]

  return (
    <>
      <DataTable<UnmatchedPunch>
        resource="attendance-unmatched-punches"
        endpoint="/attendance-unmatched-punches"
        defaultSort="punched_at"
        searchLabel={t('att.unmatched_search')}
        reloadKey={reloadKey}
        rowKey={(r) => r.id}
        columns={columns}
        filters={filters}
        empty={<EmptyState title={t('att.unmatched_empty_title')} text={t('att.unmatched_empty_text')} />}
        rowActions={(r) => r.status === 'pending' && can('time.attendance_corrections.approve') ? <>
          <button type="button" className="btn btn-ter btn-sm" onClick={() => setResolving(r)}>{t('att.resolve')}</button>
          <button type="button" className="btn btn-ter btn-sm" onClick={() => { void discard(r) }}>{t('att.discard')}</button>
        </> : null}
      />
      {resolving && <ResolveModal item={resolving} onClose={() => setResolving(null)} onDone={() => { setResolving(null); setReloadKey((k) => k + 1) }} toast={toast} />}
    </>
  )
}

function ResolveModal({ item, onClose, onDone, toast }: { item: UnmatchedPunch; onClose: () => void; onDone: () => void; toast: Toast }) {
  const { t } = useT()
  const [employments, setEmployments] = useState<EmploymentOption[]>([])
  const [employment, setEmployment] = useState('')
  const [remember, setRemember] = useState(true)
  const [error, setError] = useState<string | null>(null)
  useEffect(() => {
    void api.get<{ data: EmploymentOption[] }>('/employments?filter[status]=active&sort=person_name&per_page=100').then((r) => setEmployments(r.data)).catch(() => setEmployments([]))
  }, [])

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    try {
      const res = await api.post<{ data: { resolved: number } }>(`/attendance-unmatched-punches/${item.id}/resolve`, { employment_id: employment, remember })
      toast(t('att.unmatched_resolved', { n: res.data.resolved }))
      onDone()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setError(fields.employment_id ?? general ?? t('att.error'))
    }
  }

  return (
    <Modal title={t('att.resolve_title', { id: item.device_user_id })} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="att-resolve" className="btn btn-primary" disabled={employment === ''}>{t('att.resolve')}</button>
    </>}>
      <form id="att-resolve" onSubmit={submit} noValidate>
        <div className="mb-3">
          <label className="form-label" htmlFor="rs-emp">{t('att.employee')} *</label>
          <select id="rs-emp" className={`form-select${error ? ' is-invalid' : ''}`} value={employment} onChange={(e) => setEmployment(e.target.value)}>
            <option value="">—</option>
            {employments.map((o) => <option key={o.id} value={o.id}>{o.person_name ?? o.employee_code} · {o.employee_code}</option>)}
          </select>
          {error && <div className="invalid-feedback" role="alert">{error}</div>}
        </div>
        <div className="form-check">
          <input id="rs-remember" type="checkbox" className="form-check-input" checked={remember} onChange={(e) => setRemember(e.target.checked)} />
          <label className="form-check-label" htmlFor="rs-remember">{t('att.remember_map')}</label>
        </div>
      </form>
    </Modal>
  )
}

function NetworksTab({ toast }: { toast: Toast }) {
  const { t } = useT()
  const { can } = useSession()
  const sites = useSites()
  const [reloadKey, setReloadKey] = useState(0)
  const [editing, setEditing] = useState<AttendanceNetwork | 'new' | null>(null)

  const columns: Array<TableColumn<AttendanceNetwork>> = [
    { key: 'name', label: t('att.network_name'), hideable: false, render: (r) => <b>{r.name}</b> },
    { key: 'cidr', label: t('att.network_cidr'), render: (r) => <code>{r.cidr}</code> },
    { key: 'site', label: t('att.site'), render: (r) => sites.find((s) => s.id === r.site_id)?.name ?? t('att.all_sites') },
    { key: 'active', label: t('att.status'), render: (r) => <span className={`st ${r.is_active ? 'ok' : 'ne'}`}>{t(r.is_active ? 'att.network_active' : 'att.network_inactive')}</span> },
  ]

  return (
    <>
      <Notice tone="info">{t('att.networks_help')}</Notice>
      <DataTable<AttendanceNetwork>
        resource="attendance-networks"
        endpoint="/attendance-networks"
        defaultSort="name"
        searchLabel={t('att.network_search')}
        reloadKey={reloadKey}
        rowKey={(r) => r.id}
        columns={columns}
        toolbar={can('time.devices.create') ? () => <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>{t('att.network_new')}</button> : undefined}
        empty={<EmptyState title={t('att.networks_empty_title')} text={t('att.networks_empty_text')} />}
        rowActions={(r) => can('time.devices.update') ? <button type="button" className="btn btn-ter btn-sm" onClick={() => setEditing(r)}>{t('att.network_edit')}</button> : null}
      />
      {editing && <NetworkForm network={editing === 'new' ? null : editing} sites={sites} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); setReloadKey((k) => k + 1); toast(t('att.network_saved')) }} toast={toast} />}
    </>
  )
}

function NetworkForm({ network, sites, onClose, onSaved, toast }: { network: AttendanceNetwork | null; sites: Option[]; onClose: () => void; onSaved: () => void; toast: Toast }) {
  const { t } = useT()
  const [form, setForm] = useState({ name: network?.name ?? '', cidr: network?.cidr ?? '', site_id: network?.site_id ?? '', is_active: network?.is_active ?? true })
  const [errors, setErrors] = useState<Record<string, string>>({})

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setErrors({})
    const body = { ...form, site_id: form.site_id || null }
    try {
      if (network) await api.request(`/attendance-networks/${network.id}`, 'PATCH', body)
      else await api.post('/attendance-networks', body)
      onSaved()
    } catch (err) {
      const { fields, general } = formErrors(err, t)
      setErrors(fields)
      if (general) toast(general, 'error')
    }
  }

  return (
    <Modal title={t(network ? 'att.network_edit' : 'att.network_new')} onClose={onClose} footer={<>
      <button type="button" className="btn btn-sec" onClick={onClose}>{t('common.cancel')}</button>
      <button type="submit" form="att-network" className="btn btn-primary">{t('common.save')}</button>
    </>}>
      <form id="att-network" onSubmit={submit} noValidate>
        <div className="mb-3">
          <label className="form-label" htmlFor="nw-name">{t('att.network_name')} *</label>
          <input id="nw-name" className={`form-control${errors.name ? ' is-invalid' : ''}`} value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} />
          {errors.name && <div className="invalid-feedback" role="alert">{errors.name}</div>}
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="nw-cidr">{t('att.network_cidr')} *</label>
          <input id="nw-cidr" className={`form-control${errors.cidr ? ' is-invalid' : ''}`} value={form.cidr} placeholder="190.12.0.0/16" onChange={(e) => setForm((f) => ({ ...f, cidr: e.target.value }))} />
          {errors.cidr && <div className="invalid-feedback" role="alert">{errors.cidr}</div>}
        </div>
        <div className="mb-3">
          <label className="form-label" htmlFor="nw-site">{t('att.site')}</label>
          <select id="nw-site" className="form-select" value={form.site_id} onChange={(e) => setForm((f) => ({ ...f, site_id: e.target.value }))}>
            <option value="">{t('att.all_sites')}</option>
            {sites.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </div>
        <div className="form-check">
          <input id="nw-active" type="checkbox" className="form-check-input" checked={form.is_active} onChange={(e) => setForm((f) => ({ ...f, is_active: e.target.checked }))} />
          <label className="form-check-label" htmlFor="nw-active">{t('att.network_active')}</label>
        </div>
      </form>
    </Modal>
  )
}
