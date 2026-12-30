'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatMoney, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { ask, askConfirm, askText } from '@/ui/dialogs'
import { loadOptions, searchEmployments, type Option } from '@/modules/careers/careers'
import { useSession } from '@/modules/session/SessionProvider'
import { useCurrency } from '@/modules/session/useCurrency'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { PersonPicker, type Person } from '@/ui/components/PersonPicker'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { ASSET_KINDS, ASSET_TONE, type Asset, type AssetCategory, type ExpiringItem, type PpeItem, type PpeRequirement, type UniformOrder } from './types'

type Props = { onError: (e: unknown) => void; onDone: (msg: string) => void }

/**
 * Personas → Activos y EPP (ACT-1 a ACT-6): inventario con su ciclo de vida, asignación y devolución con acta, kit de
 * EPP por puesto con entregas firmadas, vencimientos y pedido de uniformes. Las transiciones, fechas de vencimiento y
 * kits los calcula la API; cada pestaña aparece con su permiso y el servidor lo vuelve a validar.
 */
export function AssetsScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('act.error')), [t])
  const onDone = useCallback((msg: string) => { setError(null); toast(msg) }, [toast])

  const items: TabItem[] = []
  if (can('assets.assets.view')) items.push({ id: 'inventory', label: t('act.tab_inventory'), content: <InventoryTab onError={onError} onDone={onDone} /> })
  if (can('assets.ppe_deliveries.view')) items.push({ id: 'ppe', label: t('act.tab_ppe'), content: <PpeTab onError={onError} onDone={onDone} /> })
  if (can('assets.ppe_deliveries.view')) items.push({ id: 'expiring', label: t('act.tab_expiring'), content: <ExpiringTab onError={onError} /> })
  if (can('assets.ppe_deliveries.create')) items.push({ id: 'uniforms', label: t('act.tab_uniforms'), content: <UniformsTab onError={onError} /> })
  const [tab, setTab] = useState(items[0]?.id ?? 'inventory')

  return (
    <>
      <PageHeader title={t('act.title')} sub={t('act.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length > 0 && <Tabs items={items} value={tab} onChange={setTab} label={t('act.title')} />}
        {toastNode}
      </main>
    </>
  )
}

const NEW_ASSET = { name: '', asset_category_id: '', serial_number: '', brand: '', model: '', site_id: '', purchased_on: '', amount: '', currency: '' }

function InventoryTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Asset[]>([])
  const [categories, setCategories] = useState<AssetCategory[]>([])
  const [sites, setSites] = useState<Option[]>([])
  const [status, setStatus] = useState('')
  const currency = useCurrency()
  const [form, setForm] = useState({ ...NEW_ASSET, currency })
  const [cat, setCat] = useState({ code: '', name: '', kind: 'equipment' })
  const [assignTo, setAssignTo] = useState<{ asset: Asset; person: Person | null; condition: string } | null>(null)

  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: Asset[] }>(`/assets${status ? `?filter[status]=${status}` : ''}`)).data)
      setCategories((await api.get<{ data: AssetCategory[] }>('/asset-categories')).data)
    } catch (e) { onError(e) }
  }, [status, onError])
  useEffect(() => { void load() }, [load])
  useEffect(() => { if (can('assets.assets.create')) loadOptions('/sites').then(setSites).catch(onError) }, [can, onError])

  const create = async () => {
    try {
      await api.post('/assets', {
        name: form.name, asset_category_id: form.asset_category_id, serial_number: form.serial_number || null, brand: form.brand || null, model: form.model || null,
        site_id: form.site_id || null, purchased_on: form.purchased_on || null, purchase_value: form.amount ? { amount: form.amount, currency: form.currency } : null,
      })
      setForm({ ...NEW_ASSET, currency }); onDone(t('act.created')); await load()
    } catch (e) { onError(e) }
  }

  const createCategory = async () => {
    try { await api.post('/asset-categories', cat); setCat({ code: '', name: '', kind: 'equipment' }); onDone(t('act.created')); await load() } catch (e) { onError(e) }
  }

  const act = async (a: Asset, action: string) => {
    const body: Record<string, string> = {}
    if (action === 'return') {
      const v = await ask({ title: t('act.action_return'), fields: [
        { name: 'condition', label: t('act.prompt_condition') },
        { name: 'outcome', label: t('act.return_outcome'), type: 'select', options: [{ value: 'available', label: t('act.st_available') }, { value: 'maintenance', label: t('act.st_maintenance') }] },
        { name: 'reason', label: t('act.prompt_reason'), type: 'textarea', when: { field: 'outcome', is: 'maintenance' } },
      ] })
      if (!v) return
      body.condition_in = v.condition
      body.outcome = v.outcome
      if (v.reason) body.reason = v.reason
    } else if (['send-to-maintenance', 'report-lost', 'retire', 'recover'].includes(action)) {
      const reason = await askText(t('act.prompt_reason'))
      if (!reason) return
      body.reason = reason
    }
    try { await api.post(`/assets/${a.id}/${action}`, body); onDone(t('act.done')); await load() } catch (e) { onError(e) }
  }

  const assign = async () => {
    if (!assignTo?.person) return
    try {
      await api.post(`/assets/${assignTo.asset.id}/assign`, { employment_id: assignTo.person.id, condition_out: assignTo.condition || null, assigned_on: localToday() })
      setAssignTo(null); onDone(t('act.assigned')); await load()
    } catch (e) { onError(e) }
  }

  const field = (k: keyof typeof NEW_ASSET, label: string, type = 'text') => (
    <div><label className="form-label" htmlFor={`act-${k}`}>{label}</label>
      <input id={`act-${k}`} className="form-control" type={type} value={form[k]} onChange={(e) => setForm({ ...form, [k]: e.target.value })} /></div>
  )

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('assets.assets.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('act.new_asset')}</h2>
          {field('name', t('act.name'))}
          <div><label className="form-label" htmlFor="act-cat">{t('act.category')}</label>
            <select id="act-cat" className="form-control" value={form.asset_category_id} onChange={(e) => setForm({ ...form, asset_category_id: e.target.value })}>
              <option value="">{t('act.choose')}</option>
              {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select></div>
          {field('serial_number', t('act.serial'))}
          {field('brand', t('act.brand'))}
          {field('model', t('act.model'))}
          <div><label className="form-label" htmlFor="act-site">{t('act.site')}</label>
            <select id="act-site" className="form-control" value={form.site_id} onChange={(e) => setForm({ ...form, site_id: e.target.value })}>
              <option value="">{t('act.none')}</option>
              {sites.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select></div>
          {field('purchased_on', t('act.purchased_on'), 'date')}
          {can('assets.assets.value.view') && field('amount', t('act.purchase_value', { currency }))}
          <button type="button" className="btn btn-primary" disabled={!form.name || !form.asset_category_id} onClick={() => void create()}>{t('act.create')}</button>
          <h3 style={{ width: '100%' }}>{t('act.new_category')}</h3>
          <div><label className="form-label" htmlFor="act-ccode">{t('act.code')}</label><input id="act-ccode" className="form-control" value={cat.code} onChange={(e) => setCat({ ...cat, code: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="act-cname">{t('act.name')}</label><input id="act-cname" className="form-control" value={cat.name} onChange={(e) => setCat({ ...cat, name: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="act-ckind">{t('act.kind')}</label>
            <select id="act-ckind" className="form-control" value={cat.kind} onChange={(e) => setCat({ ...cat, kind: e.target.value })}>
              {ASSET_KINDS.map((k) => <option key={k} value={k}>{t(`act.kind_${k}`)}</option>)}
            </select></div>
          <button type="button" className="btn btn-secondary" disabled={!cat.code || !cat.name} onClick={() => void createCategory()}>{t('act.create_category')}</button>
        </section>
      )}
      <div><label className="form-label" htmlFor="act-filter">{t('act.status')}</label>
        <select id="act-filter" className="form-control" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">{t('act.all')}</option>
          {(['available', 'assigned', 'maintenance', 'lost', 'retired'] as const).map((s) => <option key={s} value={s}>{t(`act.st_${s}`)}</option>)}
        </select></div>
      {rows.length === 0 ? <EmptyState title={t('act.empty_title')} text={t('act.empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('act.code')}</th><th>{t('act.name')}</th><th>{t('act.category')}</th><th>{t('act.holder')}</th><th>{t('act.status')}</th><th /></tr></thead>
          <tbody>
            {rows.map((a) => (
              <tr key={a.id}>
                <td className="mono">{a.label}</td>
                <td>{a.name}{a.serial_number && <div className="sub2">{t('act.serial')}: {a.serial_number}</div>}{a.purchase_value && <div className="sub2">{formatMoney(locale, a.purchase_value)}</div>}</td>
                <td>{a.category_name}</td>
                <td>{a.current_assignment ? (<>{a.current_assignment.person_name}<div className="sub2">{t('act.since', { date: formatDate(locale, a.current_assignment.assigned_on) })}{a.current_assignment.pending_signature && ` · ${t('act.pending_signature')}`}</div></>) : '—'}</td>
                <td><StatusBadge tone={ASSET_TONE[a.status]}>{t(`act.st_${a.status}`)}</StatusBadge>{a.status_reason && <div className="sub2">{a.status_reason}</div>}</td>
                <td style={{ display: 'flex', gap: 4, flexWrap: 'wrap' }}>
                  {a.allowed_actions.map((x) => (
                    <button key={x} type="button" className="btn btn-tertiary" onClick={() => (x === 'assign' ? setAssignTo({ asset: a, person: null, condition: '' }) : void act(a, x))}>{t(`act.action_${x.replaceAll('-', '_')}`)}</button>
                  ))}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {assignTo && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('act.assign_title', { name: assignTo.asset.name })}</h2>
          <PersonPicker label={t('act.employee')} value={assignTo.person} onChange={(p) => setAssignTo({ ...assignTo, person: p })} search={searchEmployments} required />
          <div><label className="form-label" htmlFor="act-cond">{t('act.condition_out')}</label>
            <input id="act-cond" className="form-control" value={assignTo.condition} onChange={(e) => setAssignTo({ ...assignTo, condition: e.target.value })} /></div>
          <p className="sub2">{t('act.assign_note')}</p>
          <div style={{ display: 'flex', gap: 8 }}>
            <button type="button" className="btn btn-secondary" onClick={() => setAssignTo(null)}>{t('act.close')}</button>
            <button type="button" className="btn btn-primary" disabled={!assignTo.person} onClick={() => void assign()}>{t('act.action_assign')}</button>
          </div>
        </section>
      )}
    </div>
  )
}

function PpeTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [items, setItems] = useState<PpeItem[]>([])
  const [reqs, setReqs] = useState<PpeRequirement[]>([])
  const [profiles, setProfiles] = useState<Option[]>([])
  const [item, setItem] = useState({ code: '', name: '', kind: 'ppe', size_scale: '', useful_life_days: '' })
  const [req, setReq] = useState({ ppe_item_id: '', job_profile_id: '', quantity: '1' })
  const [person, setPerson] = useState<Person | null>(null)
  const [chosen, setChosen] = useState<string[]>([])

  const load = useCallback(async () => {
    try {
      setItems((await api.get<{ data: PpeItem[] }>('/ppe-items')).data)
      setReqs((await api.get<{ data: PpeRequirement[] }>('/ppe-requirements')).data)
    } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])
  useEffect(() => { if (can('assets.assets.create')) loadOptions('/job-profiles').then(setProfiles).catch(onError) }, [can, onError])

  const createItem = async () => {
    try {
      await api.post('/ppe-items', { ...item, size_scale: item.size_scale || null, useful_life_days: item.useful_life_days ? Number.parseInt(item.useful_life_days, 10) : null })
      setItem({ code: '', name: '', kind: 'ppe', size_scale: '', useful_life_days: '' }); onDone(t('act.created')); await load()
    } catch (e) { onError(e) }
  }
  const createReq = async () => {
    try { await api.post('/ppe-requirements', { ...req, quantity: Number.parseInt(req.quantity, 10) }); onDone(t('act.created')); await load() } catch (e) { onError(e) }
  }
  const removeReq = async (r: PpeRequirement) => {
    if (!(await askConfirm(t('act.confirm_remove')))) return
    try { await api.request(`/ppe-requirements/${r.id}`, 'DELETE'); onDone(t('act.done')); await load() } catch (e) { onError(e) }
  }
  const deliver = async () => {
    if (!person || chosen.length === 0) return
    try {
      await api.post('/ppe-deliveries', { employment_id: person.id, delivered_on: localToday(), items: chosen.map((id) => ({ ppe_item_id: id, quantity: 1 })) })
      setPerson(null); setChosen([]); onDone(t('act.delivered'))
    } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('assets.assets.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('act.new_item')}</h2>
          <div><label className="form-label" htmlFor="ppe-code">{t('act.code')}</label><input id="ppe-code" className="form-control" value={item.code} onChange={(e) => setItem({ ...item, code: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="ppe-name">{t('act.name')}</label><input id="ppe-name" className="form-control" value={item.name} onChange={(e) => setItem({ ...item, name: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="ppe-kind">{t('act.kind')}</label>
            <select id="ppe-kind" className="form-control" value={item.kind} onChange={(e) => setItem({ ...item, kind: e.target.value })}>
              <option value="ppe">{t('act.kind_ppe')}</option><option value="uniform">{t('act.kind_uniform')}</option>
            </select></div>
          <div><label className="form-label" htmlFor="ppe-scale">{t('act.size_scale')}</label><input id="ppe-scale" className="form-control" value={item.size_scale} onChange={(e) => setItem({ ...item, size_scale: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="ppe-life">{t('act.useful_life')}</label><input id="ppe-life" className="form-control" type="number" value={item.useful_life_days} onChange={(e) => setItem({ ...item, useful_life_days: e.target.value })} /></div>
          <button type="button" className="btn btn-primary" disabled={!item.code || !item.name} onClick={() => void createItem()}>{t('act.create')}</button>
          <h3 style={{ width: '100%' }}>{t('act.new_requirement')}</h3>
          <div><label className="form-label" htmlFor="req-item">{t('act.item')}</label>
            <select id="req-item" className="form-control" value={req.ppe_item_id} onChange={(e) => setReq({ ...req, ppe_item_id: e.target.value })}>
              <option value="">{t('act.choose')}</option>{items.map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="req-profile">{t('act.job_profile')}</label>
            <select id="req-profile" className="form-control" value={req.job_profile_id} onChange={(e) => setReq({ ...req, job_profile_id: e.target.value })}>
              <option value="">{t('act.choose')}</option>{profiles.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select></div>
          <div><label className="form-label" htmlFor="req-qty">{t('act.quantity')}</label><input id="req-qty" className="form-control" type="number" value={req.quantity} onChange={(e) => setReq({ ...req, quantity: e.target.value })} /></div>
          <button type="button" className="btn btn-secondary" disabled={!req.ppe_item_id || !req.job_profile_id} onClick={() => void createReq()}>{t('act.add_to_kit')}</button>
        </section>
      )}
      <h2>{t('act.kits')}</h2>
      {reqs.length === 0 ? <EmptyState title={t('act.kits_empty_title')} text={t('act.kits_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('act.job_profile')}</th><th>{t('act.item')}</th><th>{t('act.quantity')}</th><th>{t('act.renewal')}</th><th /></tr></thead>
          <tbody>{reqs.map((r) => (
            <tr key={r.id}><td>{r.job_profile_name ?? '—'}</td><td>{r.item_name}</td><td className="num">{r.quantity}</td>
              <td>{r.effective_renewal_days ? t('act.days', { days: r.effective_renewal_days }) : '—'}</td>
              <td>{can('assets.assets.update') && <button type="button" className="btn btn-tertiary" onClick={() => void removeReq(r)}>{t('act.remove')}</button>}</td></tr>
          ))}</tbody>
        </table>
      )}
      {can('assets.ppe_deliveries.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('act.new_delivery')}</h2>
          <PersonPicker label={t('act.employee')} value={person} onChange={setPerson} search={searchEmployments} required />
          <fieldset><legend className="form-label">{t('act.items_delivered')}</legend>
            {items.map((i) => (
              <label key={i.id} style={{ display: 'block' }}>
                <input type="checkbox" checked={chosen.includes(i.id)} onChange={(e) => setChosen(e.target.checked ? [...chosen, i.id] : chosen.filter((x) => x !== i.id))} /> {i.name}
              </label>
            ))}
          </fieldset>
          <p className="sub2">{t('act.delivery_note', { date: formatDate(locale, localToday()) })}</p>
          <button type="button" className="btn btn-primary" disabled={!person || chosen.length === 0} onClick={() => void deliver()}>{t('act.deliver')}</button>
        </section>
      )}
    </div>
  )
}

function ExpiringTab({ onError }: { onError: (e: unknown) => void }) {
  const { t, locale } = useT()
  const [rows, setRows] = useState<ExpiringItem[]>([])
  useEffect(() => { api.get<{ data: ExpiringItem[] }>('/ppe-expiring?within_days=60').then((r) => setRows(r.data)).catch(onError) }, [onError])

  return rows.length === 0 ? <EmptyState title={t('act.expiring_empty_title')} text={t('act.expiring_empty_text')} /> : (
    <table className="table">
      <thead><tr><th>{t('act.employee')}</th><th>{t('act.item')}</th><th>{t('act.size')}</th><th>{t('act.expires_on')}</th></tr></thead>
      <tbody>{rows.map((r, i) => <tr key={r.delivery_item_id ?? i}><td>{r.person_name}</td><td>{r.item_name}</td><td>{r.size_value ?? '—'}</td><td>{formatDate(locale, r.expires_on)}</td></tr>)}</tbody>
    </table>
  )
}

function UniformsTab({ onError }: { onError: (e: unknown) => void }) {
  const { t, locale } = useT()
  const [order, setOrder] = useState<UniformOrder | null>(null)
  useEffect(() => { api.get<{ data: UniformOrder }>('/uniform-orders').then((r) => setOrder(r.data)).catch(onError) }, [onError])
  if (!order) return null

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <p className="sub2">{t('act.uniforms_window', { from: formatDate(locale, order.as_of), to: formatDate(locale, order.due_by) })}</p>
      {order.summary.length === 0 ? <EmptyState title={t('act.uniforms_empty_title')} text={t('act.uniforms_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('act.item')}</th><th>{t('act.size')}</th><th>{t('act.quantity')}</th></tr></thead>
          <tbody>{order.summary.map((s) => <tr key={`${s.ppe_item_id}-${s.size_value ?? ''}`}><td>{s.item_name}</td><td>{s.size_value ?? t('act.size_missing')}</td><td className="num">{s.quantity}</td></tr>)}</tbody>
        </table>
      )}
      <h2>{t('act.uniforms_detail')}</h2>
      <table className="table">
        <thead><tr><th>{t('act.employee')}</th><th>{t('act.item')}</th><th>{t('act.size')}</th><th>{t('act.next_due')}</th></tr></thead>
        <tbody>{order.lines.map((l) => (
          <tr key={`${l.employment_id}-${l.item_name}`}><td>{l.person_name}</td><td>{l.item_name}</td>
            <td>{l.missing_size ? <StatusBadge tone="wa">{t('act.size_missing')}</StatusBadge> : (l.size_value ?? '—')}</td>
            <td>{l.next_due_on ? formatDate(locale, l.next_due_on) : '—'}</td></tr>
        ))}</tbody>
      </table>
    </div>
  )
}
