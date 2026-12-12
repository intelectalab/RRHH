'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { useT } from '@/lib/useT'
import { ExportButton } from '@/modules/exports/ExportButton'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'

type Entity = { id: string; legal_name: string }
type Bank = { id: string; name: string; legal_entity_name: string; registry_code: string | null; status: string; contains_sensitive: boolean; allowed_actions: string[] }
type Processor = { id: string; name: string; kind: string; country_code: string | null; integration_code: string | null; status: string; allowed_actions: string[] }
type Officer = { id: string; full_name: string; email: string; appointed_on: string; current: boolean; allowed_actions: string[] }
type Warning = { code: string; message: string }
type Purpose = { id: string; code: string; name: string; legal_basis: string; requires_consent: boolean; published_version: string | null; granted_count: number }
type ConsentText = { id: string; purpose_name: string; version: string; status: string; allowed_actions: string[] }
type Consent = { id: string; subject_name: string | null; purpose_name: string; version: string; status: string; granted_at: string; revoked_at: string | null; channel: string; allowed_actions: string[] }
type Request = { id: string; requester_name: string | null; kind: string; channel: string; received_on: string; due_on: string; due_basis: string; days_left: number | null; overdue: boolean; status: string; allowed_actions: string[] }
type Incident = { id: string; title: string; severity: string | null; detected_at: string; notification_due_at: string; hours_left: number | null; overdue: boolean; status: string; notification_receipt_file_id: string | null; allowed_actions: string[] }
type Assessment = { id: string; title: string; processing_kind: string; version: number; status: string; approved_on: string | null; allowed_actions: string[] }
type Policy = { id: string; code: string; name: string; entity_type: string; retention_years: number; action: string; status: string; requires_approval: boolean; allowed_actions: string[] }
type Run = { id: string; policy_name: string; executed_at: string; dry_run: boolean; affected_count: number; summary: Record<string, unknown>; allowed_actions: string[] }
type Hold = { id: string; name: string; reason: string; entity_type: string | null; starts_on: string; released_on: string | null; active: boolean; allowed_actions: string[] }
type Props = { onError: (e: unknown) => void; onDone: (msg: string) => void }

const tone = (s: string) => (['registered', 'granted', 'answered', 'approved', 'closed', 'active', 'notified'].includes(s) ? 'ok' : ['rejected', 'revoked', 'cancelled', 'ended', 'retired'].includes(s) ? 'gr' : 'wa')

/**
 * Privacidad (PRI-1 a PRI-7): registro de tratamientos, consentimientos, solicitudes de derechos, incidentes,
 * evaluaciones de impacto y retención. Los plazos, contrastes y vencimientos los calcula la API; aquí solo se muestran.
 */
export function PrivacyScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('pri.error')), [t])
  const onDone = useCallback((msg: string) => { setError(null); toast(msg) }, [toast])
  const items: TabItem[] = []
  if (can('privacy.processing_register.view')) items.push({ id: 'register', label: t('pri.tab_register'), content: <RegisterTab onError={onError} onDone={onDone} /> })
  if (can('privacy.consents.view')) items.push({ id: 'consents', label: t('pri.tab_consents'), content: <ConsentsTab onError={onError} onDone={onDone} /> })
  if (can('privacy.subject_requests.view')) items.push({ id: 'requests', label: t('pri.tab_requests'), content: <RequestsTab onError={onError} onDone={onDone} /> })
  if (can('privacy.incidents.view')) items.push({ id: 'incidents', label: t('pri.tab_incidents'), content: <IncidentsTab onError={onError} onDone={onDone} /> })
  if (can('privacy.impact_assessments.view')) items.push({ id: 'assessments', label: t('pri.tab_assessments'), content: <AssessmentsTab onError={onError} onDone={onDone} /> })
  if (can('privacy.retention_policies.view')) items.push({ id: 'retention', label: t('pri.tab_retention'), content: <RetentionTab onError={onError} onDone={onDone} /> })
  const [tab, setTab] = useState(items[0]?.id ?? 'register')

  return (
    <>
      <PageHeader title={t('pri.title')} sub={t('pri.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length === 0 ? <EmptyState title={t('pri.no_access')} text={t('pri.no_access_text')} /> : <Tabs items={items} value={tab} onChange={setTab} label={t('pri.title')} />}
        {toastNode}
      </main>
    </>
  )
}

function Field({ id, label, children }: { id: string; label: string; children: React.ReactNode }) {
  return <div><label className="form-label" htmlFor={id}>{label}</label>{children}</div>
}

function RegisterTab({ onError, onDone }: Props) {
  const { t } = useT()
  const { can } = useSession()
  const [banks, setBanks] = useState<Bank[]>([])
  const [processors, setProcessors] = useState<Processor[]>([])
  const [officers, setOfficers] = useState<Officer[]>([])
  const [warnings, setWarnings] = useState<Warning[]>([])
  const [entities, setEntities] = useState<Entity[]>([])
  const [bank, setBank] = useState({ legal_entity_id: '', name: '', purpose: '' })
  const [proc, setProc] = useState({ name: '', kind: 'processor', country_code: '', integration_code: '' })
  const [officer, setOfficer] = useState({ full_name: '', email: '' })
  const [registry, setRegistry] = useState<Record<string, string>>({})
  const edit = can('privacy.processing_register.update')

  const load = useCallback(async () => {
    try {
      const inv = (await api.get<{ data: { data_banks: Bank[]; processors: Processor[]; officers: Officer[]; warnings: Warning[] } }>('/privacy/inventory')).data
      setBanks(inv.data_banks); setProcessors(inv.processors); setOfficers(inv.officers); setWarnings(inv.warnings)
    } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => {
    void load()
    void api.get<{ data: Entity[] }>('/legal-entities?per_page=100').then((r) => setEntities(r.data)).catch(onError)
  }, [load, onError])
  const run = async (fn: () => Promise<unknown>, msg: string) => { try { await fn(); onDone(msg); await load() } catch (e) { onError(e) } }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {warnings.length > 0 && <Notice tone="warn">{warnings.map((w) => <div key={w.code + w.message}>{w.message}</div>)}</Notice>}
      <div style={{ display: 'flex', justifyContent: 'flex-end' }}><ExportButton resource="privacy_inventory" filters={{}} /></div>
      <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
        <h2>{t('pri.banks')}</h2>
        {edit && (
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <Field id="pb-entity" label={t('pri.company')}>
              <select id="pb-entity" className="form-control" value={bank.legal_entity_id} onChange={(e) => setBank({ ...bank, legal_entity_id: e.target.value })}>
                <option value="">{t('pri.choose')}</option>{entities.map((e) => <option key={e.id} value={e.id}>{e.legal_name}</option>)}
              </select></Field>
            <Field id="pb-name" label={t('pri.name')}><input id="pb-name" className="form-control" value={bank.name} onChange={(e) => setBank({ ...bank, name: e.target.value })} /></Field>
            <Field id="pb-purpose" label={t('pri.purpose')}><input id="pb-purpose" className="form-control" value={bank.purpose} onChange={(e) => setBank({ ...bank, purpose: e.target.value })} /></Field>
            <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/privacy/data-banks', bank), t('pri.saved'))}>{t('pri.add')}</button>
          </div>
        )}
        {banks.length === 0 ? <p className="muted">{t('pri.empty')}</p> : (
          <table className="table table-sm"><thead><tr><th>{t('pri.name')}</th><th>{t('pri.company')}</th><th>{t('pri.registry_code')}</th><th>{t('pri.status')}</th><th /></tr></thead>
            <tbody>{banks.map((b) => (
              <tr key={b.id}><td>{b.name}</td><td>{b.legal_entity_name}</td><td>{b.registry_code ?? '—'}</td>
                <td><StatusBadge tone={tone(b.status)}>{t(`pri.bank_${b.status}`)}</StatusBadge></td>
                <td style={{ display: 'flex', gap: 4 }}>{edit && b.allowed_actions.includes('register') && (<>
                  <input aria-label={t('pri.registry_code')} className="form-control" value={registry[b.id] ?? b.registry_code ?? ''} onChange={(e) => setRegistry({ ...registry, [b.id]: e.target.value })} />
                  <button type="button" className="btn btn-tertiary" onClick={() => void run(() => api.post(`/privacy/data-banks/${b.id}/register`, { registry_code: registry[b.id] ?? b.registry_code }), t('pri.saved'))}>{t('pri.register')}</button></>)}
                  {edit && b.allowed_actions.includes('cancel') && <button type="button" className="btn btn-tertiary" onClick={() => void run(() => api.post(`/privacy/data-banks/${b.id}/cancel`), t('pri.saved'))}>{t('pri.cancel')}</button>}</td></tr>
            ))}</tbody></table>
        )}
      </section>
      <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
        <h2>{t('pri.processors')}</h2>
        {edit && (
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <Field id="pp-name" label={t('pri.name')}><input id="pp-name" className="form-control" value={proc.name} onChange={(e) => setProc({ ...proc, name: e.target.value })} /></Field>
            <Field id="pp-kind" label={t('pri.kind')}>
              <select id="pp-kind" className="form-control" value={proc.kind} onChange={(e) => setProc({ ...proc, kind: e.target.value })}>
                <option value="processor">{t('pri.processor')}</option><option value="transfer">{t('pri.transfer')}</option>
              </select></Field>
            <Field id="pp-country" label={t('pri.country')}><input id="pp-country" className="form-control" maxLength={2} value={proc.country_code} onChange={(e) => setProc({ ...proc, country_code: e.target.value.toUpperCase() })} /></Field>
            <Field id="pp-int" label={t('pri.integration')}><input id="pp-int" className="form-control" value={proc.integration_code} onChange={(e) => setProc({ ...proc, integration_code: e.target.value })} /></Field>
            <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/privacy/processors', { ...proc, country_code: proc.country_code || null, integration_code: proc.integration_code || null }), t('pri.saved'))}>{t('pri.add')}</button>
          </div>
        )}
        <table className="table table-sm"><tbody>{processors.map((p) => (
          <tr key={p.id}><td>{p.name}</td><td>{t(`pri.${p.kind}`)}</td><td>{p.country_code ?? '—'}</td><td>{p.integration_code ?? '—'}</td>
            <td>{edit && p.allowed_actions.includes('end') && <button type="button" className="btn btn-tertiary" onClick={() => void run(() => api.post(`/privacy/processors/${p.id}/end`), t('pri.saved'))}>{t('pri.end')}</button>}</td></tr>
        ))}</tbody></table>
      </section>
      <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
        <h2>{t('pri.officer')}</h2>
        {edit && (
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <Field id="po-name" label={t('pri.full_name')}><input id="po-name" className="form-control" value={officer.full_name} onChange={(e) => setOfficer({ ...officer, full_name: e.target.value })} /></Field>
            <Field id="po-email" label={t('pri.email')}><input id="po-email" type="email" className="form-control" value={officer.email} onChange={(e) => setOfficer({ ...officer, email: e.target.value })} /></Field>
            <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/privacy/officers', officer), t('pri.saved'))}>{t('pri.appoint')}</button>
          </div>
        )}
        <table className="table table-sm"><tbody>{officers.map((o) => (
          <tr key={o.id}><td>{o.full_name}</td><td>{o.email}</td><td>{o.appointed_on}</td>
            <td>{o.current ? <StatusBadge tone="ok">{t('pri.current')}</StatusBadge> : <StatusBadge tone="gr">{t('pri.ended')}</StatusBadge>}</td>
            <td>{edit && o.allowed_actions.includes('end') && <button type="button" className="btn btn-tertiary" onClick={() => void run(() => api.post(`/privacy/officers/${o.id}/end`), t('pri.saved'))}>{t('pri.end')}</button>}</td></tr>
        ))}</tbody></table>
      </section>
    </div>
  )
}

function ConsentsTab({ onError, onDone }: Props) {
  const { t } = useT()
  const { can } = useSession()
  const [purposes, setPurposes] = useState<Purpose[]>([])
  const [texts, setTexts] = useState<ConsentText[]>([])
  const [consents, setConsents] = useState<Consent[]>([])
  const [purpose, setPurpose] = useState({ code: '', name: '', legal_basis: 'consent' })
  const [text, setText] = useState({ processing_purpose_id: '', version: '', body: '' })
  const configure = can('privacy.consents.configure')

  const load = useCallback(async () => {
    try {
      setConsents((await api.get<{ data: Consent[] }>('/privacy/consents')).data)
      setTexts((await api.get<{ data: ConsentText[] }>('/privacy/consent-texts')).data)
      if (can('privacy.processing_register.view')) setPurposes((await api.get<{ data: Purpose[] }>('/privacy/purposes')).data)
    } catch (e) { onError(e) }
  }, [onError, can])
  useEffect(() => { void load() }, [load])
  const run = async (fn: () => Promise<unknown>, msg: string) => { try { await fn(); onDone(msg); await load() } catch (e) { onError(e) } }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('privacy.processing_register.view') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('pri.purposes')}</h2>
          {can('privacy.processing_register.update') && (
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
              <Field id="pu-code" label={t('pri.code')}><input id="pu-code" className="form-control" value={purpose.code} onChange={(e) => setPurpose({ ...purpose, code: e.target.value })} /></Field>
              <Field id="pu-name" label={t('pri.name')}><input id="pu-name" className="form-control" value={purpose.name} onChange={(e) => setPurpose({ ...purpose, name: e.target.value })} /></Field>
              <Field id="pu-basis" label={t('pri.legal_basis')}>
                <select id="pu-basis" className="form-control" value={purpose.legal_basis} onChange={(e) => setPurpose({ ...purpose, legal_basis: e.target.value })}>
                  {['consent', 'contract', 'legal_obligation', 'legitimate_interest', 'vital_interest'].map((b) => <option key={b} value={b}>{t(`pri.basis_${b}`)}</option>)}
                </select></Field>
              <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/privacy/purposes', purpose), t('pri.saved'))}>{t('pri.add')}</button>
            </div>
          )}
          <table className="table table-sm"><tbody>{purposes.map((p) => (
            <tr key={p.id}><td>{p.name}<div className="muted">{p.code}</div></td><td>{t(`pri.basis_${p.legal_basis}`)}</td>
              <td>{p.published_version ? t('pri.version_n', { v: p.published_version }) : '—'}</td><td>{t('pri.granted_n', { n: p.granted_count })}</td></tr>
          ))}</tbody></table>
        </section>
      )}
      <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
        <h2>{t('pri.texts')}</h2>
        {configure && purposes.length > 0 && (
          <div style={{ display: 'grid', gap: 8 }}>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
              <Field id="ct-p" label={t('pri.purpose')}>
                <select id="ct-p" className="form-control" value={text.processing_purpose_id} onChange={(e) => setText({ ...text, processing_purpose_id: e.target.value })}>
                  <option value="">{t('pri.choose')}</option>{purposes.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                </select></Field>
              <Field id="ct-v" label={t('pri.version')}><input id="ct-v" className="form-control" value={text.version} onChange={(e) => setText({ ...text, version: e.target.value })} /></Field>
            </div>
            <Field id="ct-b" label={t('pri.body')}><textarea id="ct-b" className="form-control" rows={4} value={text.body} onChange={(e) => setText({ ...text, body: e.target.value })} /></Field>
            <div><button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/privacy/consent-texts', text), t('pri.saved'))}>{t('pri.save_draft')}</button></div>
          </div>
        )}
        <table className="table table-sm"><tbody>{texts.map((x) => (
          <tr key={x.id}><td>{x.purpose_name}</td><td>{t('pri.version_n', { v: x.version })}</td><td><StatusBadge tone={tone(x.status)}>{t(`pri.text_${x.status}`)}</StatusBadge></td>
            <td>{configure && x.allowed_actions.includes('publish') && <button type="button" className="btn btn-tertiary" onClick={() => void run(() => api.post(`/privacy/consent-texts/${x.id}/publish`), t('pri.published'))}>{t('pri.publish')}</button>}</td></tr>
        ))}</tbody></table>
      </section>
      <section className="card" style={{ padding: 16 }}>
        <h2>{t('pri.consents')}</h2>
        {consents.length === 0 ? <p className="muted">{t('pri.empty')}</p> : (
          <table className="table table-sm"><thead><tr><th>{t('pri.subject')}</th><th>{t('pri.purpose')}</th><th>{t('pri.version')}</th><th>{t('pri.channel')}</th><th>{t('pri.status')}</th><th /></tr></thead>
            <tbody>{consents.map((c) => (
              <tr key={c.id}><td>{c.subject_name ?? '—'}</td><td>{c.purpose_name}</td><td>{c.version}</td><td>{t(`pri.channel_${c.channel}`)}</td>
                <td><StatusBadge tone={tone(c.status)}>{t(`pri.consent_${c.status}`)}</StatusBadge></td>
                <td>{configure && c.allowed_actions.includes('revoke') && <button type="button" className="btn btn-tertiary" onClick={() => void run(() => api.post(`/privacy/consents/${c.id}/revoke`, { reason: t('pri.revoke_reason_staff') }), t('pri.revoked'))}>{t('pri.revoke')}</button>}</td></tr>
            ))}</tbody></table>
        )}
      </section>
    </div>
  )
}

function RequestsTab({ onError, onDone }: Props) {
  const { t } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Request[]>([])
  const [note, setNote] = useState<Record<string, string>>({})
  const [form, setForm] = useState({ kind: 'access', requester_name: '', requester_contact: '', description: '' })
  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Request[] }>('/privacy/subject-requests')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])
  const act = async (id: string, action: string) => {
    const text = note[id] ?? ''
    const body: Record<string, string> = action === 'admit' ? { identity_evidence: text } : action === 'resolve' ? { resolution: text } : action === 'reject' ? { reason: text } : {}
    try { await api.post(`/privacy/subject-requests/${id}/${action}`, body); onDone(t('pri.saved')); await load() } catch (e) { onError(e) }
  }
  const create = async () => {
    try { await api.post('/privacy/subject-requests', { ...form, channel: 'paper' }); onDone(t('pri.saved')); await load() } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('privacy.subject_requests.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('pri.new_request')}</h2>
          <Field id="rq-kind" label={t('pri.kind')}>
            <select id="rq-kind" className="form-control" value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })}>
              {['access', 'rectification', 'cancellation', 'opposition', 'portability', 'information'].map((k) => <option key={k} value={k}>{t(`pri.kind_${k}`)}</option>)}
            </select></Field>
          <Field id="rq-name" label={t('pri.requester')}><input id="rq-name" className="form-control" value={form.requester_name} onChange={(e) => setForm({ ...form, requester_name: e.target.value })} /></Field>
          <Field id="rq-contact" label={t('pri.contact')}><input id="rq-contact" className="form-control" value={form.requester_contact} onChange={(e) => setForm({ ...form, requester_contact: e.target.value })} /></Field>
          <button type="button" className="btn btn-primary" onClick={() => void create()}>{t('pri.add')}</button>
        </section>
      )}
      {rows.length === 0 ? <EmptyState title={t('pri.no_requests')} text={t('pri.no_requests_text')} /> : (
        <table className="table table-sm"><thead><tr><th>{t('pri.requester')}</th><th>{t('pri.kind')}</th><th>{t('pri.due_on')}</th><th>{t('pri.status')}</th><th /></tr></thead>
          <tbody>{rows.map((r) => (
            <tr key={r.id}><td>{r.requester_name ?? '—'}<div className="muted">{t(`pri.channel_${r.channel}`)} · {r.received_on}</div></td><td>{t(`pri.kind_${r.kind}`)}</td>
              <td>{r.due_on}{r.days_left !== null && <div>{r.overdue ? <StatusBadge tone="er">{t('pri.overdue')}</StatusBadge> : t('pri.days_left', { n: r.days_left })}</div>}
                {r.due_basis === 'internal' && <div className="muted">{t('pri.internal_deadline')}</div>}</td>
              <td><StatusBadge tone={tone(r.status)}>{t(`pri.request_${r.status}`)}</StatusBadge></td>
              <td style={{ display: 'flex', gap: 4, flexWrap: 'wrap' }}>
                {r.allowed_actions.length > 0 && r.allowed_actions.some((a) => ['admit', 'resolve', 'reject'].includes(a)) && <input aria-label={t('pri.note')} placeholder={t('pri.note')} className="form-control" value={note[r.id] ?? ''} onChange={(e) => setNote({ ...note, [r.id]: e.target.value })} />}
                {r.allowed_actions.includes('export') && can('privacy.subject_requests.resolve') && <button type="button" className="btn btn-tertiary" onClick={() => void act(r.id, 'export')}>{t('pri.action_export')}</button>}
                {r.allowed_actions.filter((a) => a !== 'export').map((a) => <button key={a} type="button" className="btn btn-tertiary" onClick={() => void act(r.id, a)}>{t(`pri.action_${a.replace('-', '_')}`)}</button>)}
              </td></tr>
          ))}</tbody></table>
      )}
    </div>
  )
}

function IncidentsTab({ onError, onDone }: Props) {
  const { t } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Incident[]>([])
  const [form, setForm] = useState({ title: '', description: '', severity: 'medium' })
  const [note, setNote] = useState<Record<string, string>>({})
  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Incident[] }>('/privacy/incidents')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])
  const run = async (fn: () => Promise<unknown>) => { try { await fn(); onDone(t('pri.saved')); await load() } catch (e) { onError(e) } }
  const act = (id: string, action: string) => {
    const text = note[id] ?? ''
    const body = action === 'contain' ? { containment: text } : action === 'mark-notified' ? { notification_reference: text } : { measures: text || undefined }
    return run(() => api.post(`/privacy/incidents/${id}/${action}`, body))
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('privacy.incidents.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('pri.new_incident')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <Field id="in-title" label={t('pri.incident_title')}><input id="in-title" className="form-control" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></Field>
            <Field id="in-sev" label={t('pri.severity')}>
              <select id="in-sev" className="form-control" value={form.severity} onChange={(e) => setForm({ ...form, severity: e.target.value })}>
                {['low', 'medium', 'high'].map((s) => <option key={s} value={s}>{t(`pri.severity_${s}`)}</option>)}
              </select></Field>
          </div>
          <Field id="in-desc" label={t('pri.description')}><textarea id="in-desc" className="form-control" rows={3} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></Field>
          <div><button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/privacy/incidents', form))}>{t('pri.register_incident')}</button></div>
        </section>
      )}
      {rows.length === 0 ? <EmptyState title={t('pri.no_incidents')} text={t('pri.no_incidents_text')} /> : (
        <table className="table table-sm"><thead><tr><th>{t('pri.incident_title')}</th><th>{t('pri.notify_before')}</th><th>{t('pri.status')}</th><th /></tr></thead>
          <tbody>{rows.map((i) => (
            <tr key={i.id}><td>{i.title}<div className="muted">{i.severity ? t(`pri.severity_${i.severity}`) : '—'}</div></td>
              <td>{new Date(i.notification_due_at).toLocaleString()}{i.hours_left !== null && <div>{i.overdue ? <StatusBadge tone="er">{t('pri.overdue')}</StatusBadge> : t('pri.hours_left', { n: i.hours_left })}</div>}</td>
              <td><StatusBadge tone={tone(i.status)}>{t(`pri.incident_${i.status}`)}</StatusBadge></td>
              <td style={{ display: 'flex', gap: 4, flexWrap: 'wrap' }}>
                {i.allowed_actions.length > 0 && <input aria-label={t('pri.note')} placeholder={t('pri.note')} className="form-control" value={note[i.id] ?? ''} onChange={(e) => setNote({ ...note, [i.id]: e.target.value })} />}
                {i.allowed_actions.includes('mark-notified') && can('privacy.incidents.mark_notified') && (
                  <label className="btn btn-tertiary">{i.notification_receipt_file_id ? t('pri.receipt_attached') : t('pri.attach_receipt')}
                    <input type="file" hidden onChange={(e) => { const f = e.target.files?.[0]; if (f) void run(() => api.upload(`/privacy/incidents/${i.id}/receipt`, f, f.name)) }} /></label>
                )}
                {i.allowed_actions.map((a) => <button key={a} type="button" className="btn btn-tertiary" onClick={() => void act(i.id, a)}>{t(`pri.action_${a.replace('-', '_')}`)}</button>)}
              </td></tr>
          ))}</tbody></table>
      )}
    </div>
  )
}

function AssessmentsTab({ onError, onDone }: Props) {
  const { t } = useT()
  const { can } = useSession()
  const [rows, setRows] = useState<Assessment[]>([])
  const [form, setForm] = useState({ title: '', processing_kind: 'biometric', conclusion: '', risk: '' })
  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Assessment[] }>('/privacy/impact-assessments')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])
  const run = async (fn: () => Promise<unknown>) => { try { await fn(); onDone(t('pri.saved')); await load() } catch (e) { onError(e) } }
  const permission = (a: string) => (['approve', 'reject'].includes(a) ? can('privacy.impact_assessments.approve') : can('privacy.impact_assessments.update'))

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <Notice tone="info">{t('pri.assessment_note')}</Notice>
      {can('privacy.impact_assessments.update') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('pri.new_assessment')}</h2>
          <Field id="ia-title" label={t('pri.name')}><input id="ia-title" className="form-control" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></Field>
          <Field id="ia-kind" label={t('pri.kind')}>
            <select id="ia-kind" className="form-control" value={form.processing_kind} onChange={(e) => setForm({ ...form, processing_kind: e.target.value })}>
              {['biometric', 'ai_profiling', 'large_scale', 'sensitive_data', 'cross_border', 'other'].map((k) => <option key={k} value={k}>{t(`pri.processing_${k}`)}</option>)}
            </select></Field>
          <Field id="ia-risk" label={t('pri.risk')}><input id="ia-risk" className="form-control" value={form.risk} onChange={(e) => setForm({ ...form, risk: e.target.value })} /></Field>
          <Field id="ia-conc" label={t('pri.conclusion')}><input id="ia-conc" className="form-control" value={form.conclusion} onChange={(e) => setForm({ ...form, conclusion: e.target.value })} /></Field>
          <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/privacy/impact-assessments', { title: form.title, processing_kind: form.processing_kind, conclusion: form.conclusion || null, risks: form.risk ? [form.risk] : null }))}>{t('pri.add')}</button>
        </section>
      )}
      <table className="table table-sm"><thead><tr><th>{t('pri.name')}</th><th>{t('pri.kind')}</th><th>{t('pri.version')}</th><th>{t('pri.status')}</th><th /></tr></thead>
        <tbody>{rows.map((a) => (
          <tr key={a.id}><td>{a.title}</td><td>{t(`pri.processing_${a.processing_kind}`)}</td><td>{a.version}</td>
            <td><StatusBadge tone={tone(a.status)}>{t(`pri.assessment_${a.status}`)}</StatusBadge></td>
            <td style={{ display: 'flex', gap: 4 }}>{a.allowed_actions.filter(permission).map((x) => (
              <button key={x} type="button" className="btn btn-tertiary" onClick={() => void run(() => api.post(`/privacy/impact-assessments/${a.id}/${x}`, x === 'reject' ? { reason: t('pri.reject_reason_default') } : {}))}>{t(`pri.action_${x.replace('-', '_')}`)}</button>
            ))}</td></tr>
        ))}</tbody></table>
    </div>
  )
}

function RetentionTab({ onError, onDone }: Props) {
  const { t } = useT()
  const { can } = useSession()
  const [policies, setPolicies] = useState<Policy[]>([])
  const [runs, setRuns] = useState<Run[]>([])
  const [holds, setHolds] = useState<Hold[]>([])
  const [types, setTypes] = useState<Array<{ code: string; name: string; actions: string[] }>>([])
  const [form, setForm] = useState({ code: '', name: '', entity_type: 'candidate', retention_years: '2', action: 'anonymize' })
  const [hold, setHold] = useState({ name: '', reason: '', person_id: '' })
  const load = useCallback(async () => {
    try {
      setPolicies((await api.get<{ data: Policy[] }>('/privacy/retention-policies')).data)
      setRuns((await api.get<{ data: Run[] }>('/privacy/retention-runs')).data)
      setHolds((await api.get<{ data: Hold[] }>('/privacy/legal-holds')).data)
      setTypes((await api.get<{ data: Array<{ code: string; name: string; actions: string[] }> }>('/privacy/retention-types')).data)
    } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])
  const run = async (fn: () => Promise<unknown>) => { try { await fn(); onDone(t('pri.saved')); await load() } catch (e) { onError(e) } }
  const execute = can('privacy.retention_policies.execute')

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <Notice tone="info">{t('pri.retention_note')}</Notice>
      {can('privacy.retention_policies.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('pri.new_policy')}</h2>
          <Field id="rp-code" label={t('pri.code')}><input id="rp-code" className="form-control" value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} /></Field>
          <Field id="rp-name" label={t('pri.name')}><input id="rp-name" className="form-control" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></Field>
          <Field id="rp-type" label={t('pri.data_type')}>
            <select id="rp-type" className="form-control" value={form.entity_type} onChange={(e) => setForm({ ...form, entity_type: e.target.value })}>
              {types.map((x) => <option key={x.code} value={x.code}>{x.name}</option>)}
            </select></Field>
          <Field id="rp-years" label={t('pri.years')}><input id="rp-years" inputMode="decimal" className="form-control" value={form.retention_years} onChange={(e) => setForm({ ...form, retention_years: e.target.value })} /></Field>
          <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/privacy/retention-policies', form))}>{t('pri.add')}</button>
        </section>
      )}
      <table className="table table-sm"><thead><tr><th>{t('pri.name')}</th><th>{t('pri.data_type')}</th><th>{t('pri.years')}</th><th>{t('pri.status')}</th><th /></tr></thead>
        <tbody>{policies.map((p) => (
          <tr key={p.id}><td>{p.name}</td><td>{types.find((x) => x.code === p.entity_type)?.name ?? p.entity_type}</td><td>{p.retention_years}</td>
            <td><StatusBadge tone={tone(p.status)}>{t(`pri.policy_${p.status}`)}</StatusBadge></td>
            <td style={{ display: 'flex', gap: 4 }}>
              {execute && p.allowed_actions.includes('simulate') && <button type="button" className="btn btn-tertiary" onClick={() => void run(() => api.post(`/privacy/retention-policies/${p.id}/simulate`))}>{t('pri.action_simulate')}</button>}
              {can('privacy.retention_policies.update') && p.allowed_actions.includes('retire') && <button type="button" className="btn btn-tertiary" onClick={() => void run(() => api.post(`/privacy/retention-policies/${p.id}/retire`))}>{t('pri.action_retire')}</button>}
            </td></tr>
        ))}</tbody></table>
      <section className="card" style={{ padding: 16 }}>
        <h2>{t('pri.runs')}</h2>
        {runs.length === 0 ? <p className="muted">{t('pri.empty')}</p> : (
          <table className="table table-sm"><tbody>{runs.map((r) => (
            <tr key={r.id}><td>{r.policy_name}</td><td>{new Date(r.executed_at).toLocaleString()}</td>
              <td>{r.dry_run ? <StatusBadge tone="wa">{t('pri.simulation')}</StatusBadge> : <StatusBadge tone="ok">{t('pri.execution')}</StatusBadge>}</td>
              <td>{t('pri.affected_n', { n: r.affected_count })}{typeof r.summary.held === 'number' && r.summary.held > 0 && <div className="muted">{t('pri.held_n', { n: r.summary.held })}</div>}</td>
              <td>{execute && r.allowed_actions.includes('approve') && <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post(`/privacy/retention-runs/${r.id}/approve`))}>{t('pri.action_approve')}</button>}</td></tr>
          ))}</tbody></table>
        )}
      </section>
      <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
        <h2>{t('pri.holds')}</h2>
        {can('privacy.retention_policies.update') && (
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <Field id="lh-name" label={t('pri.name')}><input id="lh-name" className="form-control" value={hold.name} onChange={(e) => setHold({ ...hold, name: e.target.value })} /></Field>
            <Field id="lh-reason" label={t('pri.reason')}><input id="lh-reason" className="form-control" value={hold.reason} onChange={(e) => setHold({ ...hold, reason: e.target.value })} /></Field>
            <Field id="lh-person" label={t('pri.person_id')}><input id="lh-person" className="form-control" value={hold.person_id} onChange={(e) => setHold({ ...hold, person_id: e.target.value })} /></Field>
            <button type="button" className="btn btn-primary" onClick={() => void run(() => api.post('/privacy/legal-holds', hold))}>{t('pri.add')}</button>
          </div>
        )}
        <table className="table table-sm"><tbody>{holds.map((h) => (
          <tr key={h.id}><td>{h.name}<div className="muted">{h.reason}</div></td><td>{h.starts_on}</td>
            <td>{h.active ? <StatusBadge tone="wa">{t('pri.hold_active')}</StatusBadge> : <StatusBadge tone="gr">{t('pri.hold_released')}</StatusBadge>}</td>
            <td>{can('privacy.retention_policies.update') && h.allowed_actions.includes('release') && <button type="button" className="btn btn-tertiary" onClick={() => void run(() => api.post(`/privacy/legal-holds/${h.id}/release`))}>{t('pri.action_release')}</button>}</td></tr>
        ))}</tbody></table>
      </section>
    </div>
  )
}
