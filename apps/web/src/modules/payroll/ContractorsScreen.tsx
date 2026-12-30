'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatMoney, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { ask, askText } from '@/ui/dialogs'
import { EntitySelect, useEntityChoice } from '@/modules/session/EntitySelect'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { useToast } from '@/ui/components/Toast'

type Money = { amount: string; currency: string }
type Engagement = { id: string; title: string; starts_on: string; ends_on: string | null; fee?: Money; status: string; responsible_name?: string | null; is_exclusive: boolean; has_fixed_schedule: boolean; allowed_actions: string[] }
type Suspension = { id: string; fiscal_year: number; reference: string; valid_from: string; valid_to: string | null; status: string; allowed_actions: string[] }
type Contractor = {
  id: string; person_name?: string; business_name?: string | null; tax_id_masked?: string; legal_entity_name?: string | null; status: string; fee?: Money
  active_engagement?: Engagement | null; has_active_suspension: boolean; engagements?: Engagement[]; suspensions?: Suspension[]; employment_ids?: string[]; allowed_actions: string[]
}
type Invoice = {
  id: string; contractor_name?: string; engagement_title?: string | null; number: string; issued_on: string; period_code?: string | null; gross?: Money; withholding?: Money; net?: Money
  withholding_reason?: string | null; pending_validation: boolean; has_file: boolean; status: string; managed_by_flow: boolean; allowed_actions: string[]
}
type Batch = { id: string; status: string; bank_code: string | null; payment_date: string | null; items_count: number; total?: Money; allowed_actions: string[] }
type Indicator = { code: string; met: boolean; explanation: string }
type IndicatorRow = { contractor_id: string; contractor_name: string; alert: boolean; met_count: number; threshold: number; explanation: string; indicators: Indicator[] }
type Report = {
  lines: { contractor_invoice_id: string; contractor_name: string; number: string; paid_on: string; gross?: Money; withholding?: Money; net?: Money; withheld: boolean }[]
  totals: { count: number; contractors: number; gross?: Money; withholding?: Money; net?: Money }
  file: { files: { file_kind: string; file_name: string; record_count: number }[]; errors: unknown[]; draft_only: boolean; matches_paid: boolean }
}

const TABS = ['contractors', 'invoices', 'payments', 'reports'] as const

/**
 * Nómina → Locadores (LOC-1 a LOC-4). Prestadores con su contrato de servicios (vigencia, responsable y honorario con
 * permiso), constancias de suspensión, recibos por honorarios con conformidad, pago por lotes bancarios, cuarta
 * categoría del mes e indicios de relación laboral. La retención, los cuadres y los indicios los calcula la API.
 */
export function ContractorsScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState<(typeof TABS)[number]>('contractors')
  const company = useEntityChoice()
  const entity = company.value
  const [period, setPeriod] = useState(() => new Date().toISOString().slice(0, 7))
  const [contractors, setContractors] = useState<Contractor[]>([])
  const [contractor, setContractor] = useState<Contractor | null>(null)
  const [invoices, setInvoices] = useState<Invoice[]>([])
  const [batches, setBatches] = useState<Batch[]>([])
  const [report, setReport] = useState<Report | null>(null)
  const [indicators, setIndicators] = useState<IndicatorRow[]>([])
  const [error, setError] = useState<string | null>(null)
  const [form, setForm] = useState({ tax_id: '', business_name: '', first_names: '', paternal_surname: '', bank_code: '', bank_account_number: '' })
  const [eng, setEng] = useState({ title: '', starts_on: '', ends_on: '', fee: '' })
  const [inv, setInv] = useState({ engagement: '', series: '', number: '', issued_on: '', service_from: '', service_to: '', gross: '' })
  const [file, setFile] = useState<File | null>(null)
  const money = (m?: Money | null) => (m ? formatMoney(locale, m) : '—')
  const fail = useCallback((e: unknown) => toast(e instanceof Error ? e.message : t('loc.error'), 'error'), [toast, t])

  const load = useCallback(async () => {
    try {
      setError(null)
      if (tab === 'contractors' && can('payroll.contractors.view')) setContractors((await api.get<{ data: Contractor[] }>('/contractors')).data)
      if (tab === 'invoices') {
        setInvoices((await api.get<{ data: Invoice[] }>('/contractor-invoices')).data)
        if (can('payroll.contractors.view')) setContractors((await api.get<{ data: Contractor[] }>('/contractors?status=active')).data)
      }
      if (tab === 'payments') setBatches((await api.get<{ data: Batch[] }>('/contractor-payment-batches')).data)
      if (tab === 'reports' && entity) {
        if (can('payroll.contractor_invoices.view')) setReport((await api.get<{ data: Report }>(`/contractor-reports/fourth-category?legal_entity_id=${entity}&period=${period}`)).data)
        if (can('payroll.contractors.view')) setIndicators((await api.get<{ data: IndicatorRow[] }>(`/contractor-labor-indicators?legal_entity_id=${entity}`)).data)
      }
    } catch (e) { setError(e instanceof Error ? e.message : t('loc.error')) }
  }, [tab, entity, period, can, t])

  useEffect(() => { void load() }, [load])

  const open = async (id: string) => {
    try { setContractor((await api.get<{ data: Contractor }>(`/contractors/${id}`)).data) } catch (e) { fail(e) }
  }

  const createContractor = async () => {
    try {
      const r = await api.post<{ data: Contractor }>('/contractors', {
        legal_entity_id: entity, tax_id: form.tax_id, business_name: form.business_name,
        person: { first_names: form.first_names, paternal_surname: form.paternal_surname },
        bank_code: form.bank_code || null, bank_account_number: form.bank_account_number || null,
      })
      toast(t('loc.created'))
      setForm({ tax_id: '', business_name: '', first_names: '', paternal_surname: '', bank_code: '', bank_account_number: '' })
      await load()
      await open(r.data.id)
    } catch (e) { fail(e) }
  }

  const createEngagement = async () => {
    if (!contractor) return
    try {
      await api.post(`/contractors/${contractor.id}/engagements`, { title: eng.title, starts_on: eng.starts_on, ends_on: eng.ends_on || null, fee: eng.fee || null })
      toast(t('loc.done'))
      setEng({ title: '', starts_on: '', ends_on: '', fee: '' })
      await open(contractor.id)
    } catch (e) { fail(e) }
  }

  const engagementAction = async (e: Engagement, action: string) => {
    if (!contractor) return
    try {
      const body: Record<string, unknown> = {}
      if (action === 'end' || action === 'cancel') {
        const reason = await askText(t('loc.reason_prompt'))
        if (!reason) return
        body.reason = reason
      }
      if (action === 'renew') {
        const endsOn = await askText(t('loc.renew_prompt'), { type: 'date', optional: true })
        if (endsOn === null) return
        body.ends_on = endsOn || null
      }
      await api.post(`/contractor-engagements/${e.id}/${action}`, body)
      toast(t('loc.done'))
      await open(contractor.id)
    } catch (err) { fail(err) }
  }

  const contractorAction = async (action: 'end' | 'suspension') => {
    if (!contractor) return
    try {
      if (action === 'end') {
        const reason = await askText(t('loc.reason_prompt'))
        if (!reason) return
        await api.post(`/contractors/${contractor.id}/end`, { reason })
      } else {
        const year = localToday().slice(0, 4)
        const v = await ask({ title: t('loc.suspensions'), fields: [
          { name: 'reference', label: t('loc.suspension_prompt') }, { name: 'valid_from', label: t('loc.valid_from_prompt'), type: 'date', value: `${year}-01-01` },
        ] })
        if (!v) return
        await api.post(`/contractors/${contractor.id}/withholding-suspensions`, {
          fiscal_year: Number(year), ...v,
        })
      }
      toast(t('loc.done'))
      await open(contractor.id)
      await load()
    } catch (e) { fail(e) }
  }

  const revoke = async (s: Suspension) => {
    if (!contractor) return
    try {
      const reason = await askText(t('loc.reason_prompt'))
      if (!reason) return
      await api.post(`/contractor-withholding-suspensions/${s.id}/revoke`, { reason })
      toast(t('loc.done'))
      await open(contractor.id)
    } catch (e) { fail(e) }
  }

  const toBase64 = (f: File) => new Promise<string>((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(String(reader.result).split(',')[1] ?? '')
    reader.onerror = () => reject(reader.error)
    reader.readAsDataURL(f)
  })

  const createInvoice = async () => {
    try {
      await api.post('/contractor-invoices', {
        contractor_engagement_id: inv.engagement, invoice_series: inv.series || null, invoice_number: inv.number, issued_on: inv.issued_on,
        service_from: inv.service_from || null, service_to: inv.service_to || null, gross: inv.gross,
        ...(file ? { file_base64: await toBase64(file), file_name: file.name } : {}),
      })
      toast(t('loc.invoice_created'))
      setInv({ engagement: inv.engagement, series: inv.series, number: '', issued_on: '', service_from: '', service_to: '', gross: '' })
      setFile(null)
      await load()
    } catch (e) { fail(e) }
  }

  const invoiceAction = async (i: Invoice, action: string) => {
    try {
      const body: Record<string, unknown> = {}
      if (action === 'reject' || action === 'void') {
        const reason = await askText(t('loc.reason_prompt'))
        if (!reason) return
        body.reason = reason
      }
      if (action === 'mark-paid') {
        const v = await ask({ title: t('loc.action_mark_paid'), fields: [
          { name: 'payment_reference', label: t('loc.reference_prompt') }, { name: 'paid_on', label: t('loc.paid_on_prompt'), type: 'date', value: localToday() },
        ] })
        if (!v) return
        Object.assign(body, v)
      }
      await api.post(`/contractor-invoices/${i.id}/${action}`, body)
      toast(t('loc.done'))
      await load()
    } catch (e) { fail(e) }
  }

  const download = async (endpoint: string) => {
    try {
      const f = await api.download(endpoint)
      const url = URL.createObjectURL(f.blob)
      const a = document.createElement('a')
      a.href = url
      a.download = f.filename
      a.click()
      URL.revokeObjectURL(url)
    } catch (e) { fail(e) }
  }

  const prepare = async () => {
    try {
      const date = await askText(t('loc.payment_date_prompt'), { type: 'date', value: localToday() })
      if (!date) return
      const r = await api.post<{ data: { batches: Batch[]; without_account: unknown[] } }>('/contractor-payment-batches', { legal_entity_id: entity, payment_date: date })
      toast(r.data.without_account.length > 0 ? t('loc.batches_without_account', { count: r.data.without_account.length }) : t('loc.batches_created'))
      await load()
    } catch (e) { fail(e) }
  }

  const batchAction = async (b: Batch, action: string) => {
    try {
      if (action === 'confirm') {
        const reference = await askText(t('loc.reference_prompt'), { type: 'text' })
        if (!reference) return
        await api.post(`/contractor-payment-batches/${b.id}/confirm`, { external_reference: reference })
      } else if (action === 'cancel') {
        const reason = await askText(t('loc.reason_prompt'))
        if (!reason) return
        await api.post(`/contractor-payment-batches/${b.id}/cancel`, { reason })
      } else await api.post(`/contractor-payment-batches/${b.id}/generate`, {})
      toast(t('loc.done'))
      await load()
    } catch (e) { fail(e) }
  }

  const visibleTabs = TABS.filter((k) => k === 'contractors' ? can('payroll.contractors.view') : can('payroll.contractor_invoices.view') || (k === 'reports' && can('payroll.contractors.view')))

  return (
    <>
      <PageHeader title={t('loc.title')} sub={t('loc.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <div className="tabs" role="tablist">
          {visibleTabs.map((k) => <button key={k} type="button" role="tab" aria-selected={tab === k} className={`tab${tab === k ? ' on' : ''}`} onClick={() => { setTab(k); setContractor(null) }}>{t(`loc.tab_${k}`)}</button>)}
        </div>
        {error && <Notice tone="error">{error}</Notice>}
        {(tab === 'payments' || tab === 'reports' || (tab === 'contractors' && can('payroll.contractors.create'))) && (company.entities.length > 1 || company.failed) && (
          <EntitySelect id="loc-entity" label={t('loc.entity')} choice={company} />
        )}

        {tab === 'contractors' && !contractor && (
          <>
            {can('payroll.contractors.create') && (
              <div className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
                {(['tax_id', 'business_name', 'first_names', 'paternal_surname', 'bank_code', 'bank_account_number'] as const).map((k) => (
                  <div key={k}><label className="form-label" htmlFor={`loc-${k}`}>{t(`loc.f_${k}`)}</label>
                    <input id={`loc-${k}`} className="form-control" inputMode={k === 'tax_id' ? 'numeric' : undefined} value={form[k]} onChange={(e) => setForm({ ...form, [k]: e.target.value })} /></div>
                ))}
                <button type="button" className="btn btn-pri" disabled={!entity || !form.tax_id || !form.first_names || !form.paternal_surname} onClick={() => void createContractor()}>{t('loc.new_contractor')}</button>
              </div>
            )}
            <section className="card">
              {contractors.length === 0 ? <EmptyState title={t('loc.no_contractors_title')} text={t('loc.no_contractors_text')} /> : (
                <table className="table">
                  <thead><tr><th>{t('loc.col_contractor')}</th><th>{t('loc.f_tax_id')}</th><th>{t('loc.col_engagement')}</th><th>{t('loc.col_fee')}</th><th>{t('loc.col_status')}</th><th /></tr></thead>
                  <tbody>
                    {contractors.map((c) => (
                      <tr key={c.id}><td>{c.business_name ?? c.person_name}</td><td>{c.tax_id_masked}</td>
                        <td>{c.active_engagement ? `${c.active_engagement.title} · ${formatDate(locale, c.active_engagement.starts_on)}${c.active_engagement.ends_on ? ` – ${formatDate(locale, c.active_engagement.ends_on)}` : ''}` : '—'}</td>
                        <td>{money(c.fee)}</td><td>{t(`loc.status_${c.status}`)}{c.has_active_suspension && <div className="sub2">{t('loc.suspended')}</div>}</td>
                        <td><button type="button" className="btn btn-ter" onClick={() => void open(c.id)}>{t('loc.open')}</button></td></tr>
                    ))}
                  </tbody>
                </table>
              )}
            </section>
          </>
        )}

        {tab === 'contractors' && contractor && (
          <section className="card" style={{ padding: 16 }}>
            <button type="button" className="btn btn-ter" onClick={() => setContractor(null)}>{t('loc.back')}</button>
            <h2>{contractor.business_name ?? contractor.person_name} · {contractor.tax_id_masked} · {t(`loc.status_${contractor.status}`)}</h2>
            {(contractor.employment_ids ?? []).length > 0 && <Notice tone="info">{t('loc.also_employee')}</Notice>}
            <h3>{t('loc.engagements')}</h3>
            <table className="table">
              <thead><tr><th>{t('loc.col_engagement')}</th><th>{t('loc.col_validity')}</th><th>{t('loc.col_responsible')}</th><th>{t('loc.col_fee')}</th><th>{t('loc.col_status')}</th><th /></tr></thead>
              <tbody>
                {(contractor.engagements ?? []).map((e) => (
                  <tr key={e.id}><td>{e.title}{(e.is_exclusive || e.has_fixed_schedule) && <div className="sub2">{[e.is_exclusive ? t('loc.exclusive') : null, e.has_fixed_schedule ? t('loc.fixed_schedule') : null].filter(Boolean).join(' · ')}</div>}</td>
                    <td>{formatDate(locale, e.starts_on)}{e.ends_on ? ` – ${formatDate(locale, e.ends_on)}` : ''}</td><td>{e.responsible_name ?? '—'}</td><td>{money(e.fee)}</td><td>{t(`loc.eng_${e.status}`)}</td>
                    <td>{e.allowed_actions.filter((a) => (a === 'end' ? can('payroll.contractors.end') : a === 'renew' ? can('payroll.contractors.create') : can('payroll.contractors.update'))).map((a) => (
                      <button key={a} type="button" className="btn btn-ter" onClick={() => void engagementAction(e, a)}>{t(`loc.action_${a}`)}</button>))}</td></tr>
                ))}
              </tbody>
            </table>
            {can('payroll.contractors.create') && contractor.status === 'active' && (
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
                <div><label className="form-label" htmlFor="eng-title">{t('loc.f_title')}</label><input id="eng-title" className="form-control" value={eng.title} onChange={(e) => setEng({ ...eng, title: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="eng-start">{t('loc.f_starts_on')}</label><input id="eng-start" type="date" className="form-control" value={eng.starts_on} onChange={(e) => setEng({ ...eng, starts_on: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="eng-end">{t('loc.f_ends_on')}</label><input id="eng-end" type="date" className="form-control" value={eng.ends_on} onChange={(e) => setEng({ ...eng, ends_on: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="eng-fee">{t('loc.col_fee')}</label><input id="eng-fee" inputMode="decimal" className="form-control" value={eng.fee} onChange={(e) => setEng({ ...eng, fee: e.target.value })} /></div>
                <button type="button" className="btn btn-sec" disabled={!eng.title || !eng.starts_on} onClick={() => void createEngagement()}>{t('loc.new_engagement')}</button>
              </div>
            )}
            <h3>{t('loc.suspensions')}</h3>
            {(contractor.suspensions ?? []).length === 0 ? <p className="sub2">{t('loc.no_suspensions')}</p> : (
              <ul>{(contractor.suspensions ?? []).map((s) => (
                <li key={s.id}>{s.fiscal_year} · {s.reference} · {formatDate(locale, s.valid_from)}{s.valid_to ? ` – ${formatDate(locale, s.valid_to)}` : ''} · {t(`loc.susp_${s.status}`)}
                  {s.allowed_actions.includes('revoke') && can('payroll.contractors.update') && <button type="button" className="btn btn-ter" onClick={() => void revoke(s)}>{t('loc.action_revoke')}</button>}</li>
              ))}</ul>
            )}
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              {can('payroll.contractors.update') && contractor.status === 'active' && <button type="button" className="btn btn-sec" onClick={() => void contractorAction('suspension')}>{t('loc.add_suspension')}</button>}
              {can('payroll.contractors.end') && contractor.allowed_actions.includes('end') && <button type="button" className="btn btn-sec" onClick={() => void contractorAction('end')}>{t('loc.end_contractor')}</button>}
            </div>
          </section>
        )}

        {tab === 'invoices' && (
          <>
            {can('payroll.contractor_invoices.create') && (
              <div className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
                <div><label className="form-label" htmlFor="inv-eng">{t('loc.col_engagement')}</label>
                  <select id="inv-eng" className="form-control" value={inv.engagement} onChange={(e) => setInv({ ...inv, engagement: e.target.value })}>
                    <option value="">{t('loc.choose')}</option>
                    {contractors.filter((c) => c.active_engagement).map((c) => <option key={c.id} value={c.active_engagement?.id}>{`${c.business_name ?? c.person_name} · ${c.active_engagement?.title ?? ''}`}</option>)}
                  </select></div>
                <div><label className="form-label" htmlFor="inv-series">{t('loc.f_series')}</label><input id="inv-series" className="form-control" value={inv.series} onChange={(e) => setInv({ ...inv, series: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="inv-number">{t('loc.f_number')}</label><input id="inv-number" inputMode="numeric" className="form-control" value={inv.number} onChange={(e) => setInv({ ...inv, number: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="inv-issued">{t('loc.f_issued_on')}</label><input id="inv-issued" type="date" className="form-control" value={inv.issued_on} onChange={(e) => setInv({ ...inv, issued_on: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="inv-from">{t('loc.f_service_from')}</label><input id="inv-from" type="date" className="form-control" value={inv.service_from} onChange={(e) => setInv({ ...inv, service_from: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="inv-to">{t('loc.f_service_to')}</label><input id="inv-to" type="date" className="form-control" value={inv.service_to} onChange={(e) => setInv({ ...inv, service_to: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="inv-gross">{t('loc.col_gross')}</label><input id="inv-gross" inputMode="decimal" className="form-control" value={inv.gross} onChange={(e) => setInv({ ...inv, gross: e.target.value })} /></div>
                <div><label className="form-label" htmlFor="inv-file">{t('loc.f_file')}</label><input id="inv-file" type="file" accept=".pdf,.xml,.png,.jpg,.jpeg" className="form-control" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></div>
                <button type="button" className="btn btn-pri" disabled={!inv.engagement || !inv.number || !inv.issued_on || !inv.gross} onClick={() => void createInvoice()}>{t('loc.new_invoice')}</button>
              </div>
            )}
            <section className="card">
              {invoices.length === 0 ? <EmptyState title={t('loc.no_invoices_title')} text={t('loc.no_invoices_text')} /> : (
                <table className="table">
                  <thead><tr><th>{t('loc.col_contractor')}</th><th>{t('loc.f_number')}</th><th>{t('loc.f_issued_on')}</th><th>{t('loc.col_gross')}</th><th>{t('loc.col_withholding')}</th><th>{t('loc.col_net')}</th><th>{t('loc.col_status')}</th><th /></tr></thead>
                  <tbody>
                    {invoices.map((i) => (
                      <tr key={i.id}><td>{i.contractor_name}<div className="sub2">{i.engagement_title}</div></td><td>{i.number}</td><td>{formatDate(locale, i.issued_on)}</td><td>{money(i.gross)}</td>
                        <td>{money(i.withholding)}{i.withholding_reason && <div className="sub2">{t(`loc.reason_${i.withholding_reason}`)}</div>}{i.pending_validation && <div className="sub2">{t('loc.pending_validation')}</div>}</td>
                        <td>{money(i.net)}</td><td>{t(`loc.inv_${i.status}`)}{i.managed_by_flow && <div className="sub2">{t('loc.in_flow')}</div>}</td>
                        <td>
                          {i.has_file && <button type="button" className="btn btn-ter" onClick={() => void download(`/contractor-invoices/${i.id}/file`)}>{t('loc.file')}</button>}
                          {i.allowed_actions.filter((a) => can(`payroll.contractor_invoices.${a === 'void' ? 'update' : a}`)).map((a) => (
                            <button key={a} type="button" className="btn btn-ter" onClick={() => void invoiceAction(i, a === 'mark_paid' ? 'mark-paid' : a)}>{t(`loc.action_${a}`)}</button>))}
                        </td></tr>
                    ))}
                  </tbody>
                </table>
              )}
            </section>
          </>
        )}

        {tab === 'payments' && (
          <section className="card" style={{ padding: 16 }}>
            {can('payroll.contractor_invoices.mark_paid') && <button type="button" className="btn btn-pri" disabled={!entity} onClick={() => void prepare()}>{t('loc.prepare_batches')}</button>}
            {batches.length === 0 ? <EmptyState title={t('loc.no_batches_title')} text={t('loc.no_batches_text')} /> : (
              <table className="table">
                <thead><tr><th>{t('loc.col_bank')}</th><th>{t('loc.col_payment_date')}</th><th>{t('loc.col_items')}</th><th>{t('loc.col_total')}</th><th>{t('loc.col_status')}</th><th /></tr></thead>
                <tbody>
                  {batches.map((b) => (
                    <tr key={b.id}><td>{b.bank_code ?? '—'}</td><td>{b.payment_date ? formatDate(locale, b.payment_date) : '—'}</td><td>{b.items_count}</td><td>{money(b.total)}</td><td>{t(`loc.batch_${b.status}`)}</td>
                      <td>
                        {can('payroll.contractor_invoices.mark_paid') && b.allowed_actions.map((a) => <button key={a} type="button" className="btn btn-ter" onClick={() => void batchAction(b, a)}>{t(`loc.batch_action_${a}`)}</button>)}
                        {can('payroll.contractor_invoices.mark_paid') && b.status !== 'draft' && b.status !== 'cancelled' && <button type="button" className="btn btn-ter" onClick={() => void download(`/contractor-payment-batches/${b.id}/file`)}>{t('loc.file')}</button>}
                      </td></tr>
                  ))}
                </tbody>
              </table>
            )}
          </section>
        )}

        {tab === 'reports' && (
          <>
            {report && (
              <section className="card" style={{ padding: 16 }}>
                <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end' }}>
                  <div><label className="form-label" htmlFor="loc-period">{t('loc.period')}</label><input id="loc-period" type="month" className="form-control" value={period} onChange={(e) => setPeriod(e.target.value)} /></div>
                </div>
                <h3>{t('loc.fourth_title')}</h3>
                <p className="sub2">{t('loc.fourth_totals', { count: report.totals.count, contractors: report.totals.contractors })} {report.totals.gross && `· ${money(report.totals.gross)} · ${t('loc.col_withholding')} ${money(report.totals.withholding)}`}</p>
                <Notice tone={report.file.matches_paid ? 'ok' : 'error'}>{t(report.file.matches_paid ? 'loc.file_matches' : 'loc.file_mismatch')}</Notice>
                {report.file.draft_only && <Notice tone="warn">{t('loc.file_draft')}</Notice>}
                <ul>{report.file.files.map((f) => <li key={f.file_kind}>{f.file_name} · {t('loc.records', { count: f.record_count })}</li>)}</ul>
                {report.lines.length > 0 && (
                  <table className="table">
                    <thead><tr><th>{t('loc.col_contractor')}</th><th>{t('loc.f_number')}</th><th>{t('loc.col_payment_date')}</th><th>{t('loc.col_gross')}</th><th>{t('loc.col_withholding')}</th></tr></thead>
                    <tbody>{report.lines.map((l) => <tr key={l.contractor_invoice_id}><td>{l.contractor_name}</td><td>{l.number}</td><td>{formatDate(locale, l.paid_on)}</td><td>{money(l.gross)}</td><td>{money(l.withholding)}</td></tr>)}</tbody>
                  </table>
                )}
              </section>
            )}
            {can('payroll.contractors.view') && (
              <section className="card" style={{ padding: 16 }}>
                <h3>{t('loc.indicators_title')}</h3>
                <p className="sub2">{t('loc.indicators_sub')}</p>
                {indicators.length === 0 ? <EmptyState title={t('loc.no_indicators_title')} text={t('loc.no_indicators_text')} /> : (
                  <table className="table">
                    <thead><tr><th>{t('loc.col_contractor')}</th><th>{t('loc.col_indicators')}</th><th>{t('loc.col_explanation')}</th></tr></thead>
                    <tbody>{indicators.map((r) => (
                      <tr key={r.contractor_id}><td>{r.contractor_name}{r.alert && <div><StatusBadge tone="wa">{t('loc.alert')}</StatusBadge></div>}</td><td>{r.met_count} / {r.threshold}</td><td>{r.explanation}</td></tr>
                    ))}</tbody>
                  </table>
                )}
              </section>
            )}
          </>
        )}
        {toastNode}
      </main>
    </>
  )
}
