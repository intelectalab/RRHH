'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { useToast } from '@/ui/components/Toast'

type Money = { amount: string; currency: string }
type Entity = { id: string; legal_name: string }
type KindTotals = { amount: Money; accumulated: Money; previous: Money; paid: Money; adjustment: Money }
type ProvisionRun = { id: string; period_code: string; status: string; totals: Record<string, KindTotals>; employments: number; journal_entry_id: string | null }
type EntryLine = { account_code: string; account_name: string | null; cost_center_id: string | null; cost_center_code: string | null; debit: Money; credit: Money }
type Entry = {
  id: string; source: string; period: string; status: string; balanced: boolean; complete: boolean
  missing_rules: Array<{ concept_code: string; concept_name: string; amount: Money }>
  total_debit: Money; total_credit: Money; external_reference: string | null; resend_required: boolean
  lines: EntryLine[]; allowed_actions: string[]
}
type Drill = { concepts: Array<{ concept_code: string | null; concept_name: string | null; debit: Money; credit: Money; employments: number }>; employments: Array<{ employee_name: string; concept_code: string | null; debit: Money; credit: Money }> | null }
type Template = { id: string; name: string; is_default: boolean; layout: string }
type LaborCost = { total: Money; by_unit: Array<{ org_unit_id: string | null; org_unit_name: string | null; headcount: number; remuneration: Money; employer_contributions: Money; provisions: Money; total: Money }>; detail_visible: boolean; by_cost_center?: Array<{ cost_center_code: string | null; total: Money }> }

const TABS = ['provisions', 'entries', 'cost', 'formats'] as const
const KINDS = ['gratification', 'extraordinary_bonus', 'cts', 'vacation'] as const

/**
 * Nómina → Contabilidad (PRV-1 a PRV-4). Provisiones del mes con su conciliación contra lo pagado, asientos con
 * cuadre, reglas que faltan y detalle hasta concepto y trabajador, exportación con formato configurable y costo
 * laboral por unidad. Todos los montos los calcula la API; la pantalla solo los formatea.
 */
export function AccountingScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState<(typeof TABS)[number]>('provisions')
  const [entities, setEntities] = useState<Entity[]>([])
  const [entity, setEntity] = useState('')
  const [period, setPeriod] = useState(() => new Date().toISOString().slice(0, 7))
  const [runs, setRuns] = useState<ProvisionRun[]>([])
  const [entries, setEntries] = useState<Entry[]>([])
  const [entry, setEntry] = useState<Entry | null>(null)
  const [drill, setDrill] = useState<Drill | null>(null)
  const [templates, setTemplates] = useState<Template[]>([])
  const [template, setTemplate] = useState('')
  const [cost, setCost] = useState<LaborCost | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [fmtName, setFmtName] = useState('')
  const [fmtDelimiter, setFmtDelimiter] = useState(';')
  const [fmtDecimal, setFmtDecimal] = useState(',')
  const money = (m?: Money | null) => (m ? `${m.currency} ${formatNumber(locale, m.amount)}` : '—')
  const fail = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('acc.error')), [t])

  useEffect(() => {
    api.get<{ data: Entity[] }>('/legal-entities?per_page=100')
      .then((r) => { setEntities(r.data); if (r.data[0]) setEntity(r.data[0].id) })
      .catch(fail)
  }, [fail])

  const load = useCallback(async () => {
    if (!entity) return
    try {
      setError(null)
      if (tab === 'provisions') setRuns((await api.get<{ data: ProvisionRun[] }>(`/provision-runs?legal_entity_id=${entity}`)).data)
      if (tab === 'entries') {
        setEntries((await api.get<{ data: Entry[] }>(`/accounting-entries?legal_entity_id=${entity}`)).data)
        const tp = (await api.get<{ data: Template[] }>(`/accounting-export-templates?legal_entity_id=${entity}`)).data
        setTemplates(tp)
        setTemplate(tp.find((x) => x.is_default)?.id ?? tp[0]?.id ?? '')
      }
      if (tab === 'formats') setTemplates((await api.get<{ data: Template[] }>(`/accounting-export-templates?legal_entity_id=${entity}`)).data)
      if (tab === 'cost') setCost((await api.get<{ data: LaborCost }>(`/labor-cost?legal_entity_id=${entity}&period=${period}`)).data)
    } catch (e) { fail(e) }
  }, [entity, tab, period, fail])

  useEffect(() => { void load() }, [load])

  const calculate = async () => {
    try {
      await api.post('/provision-runs', { legal_entity_id: entity, period_code: period })
      toast(t('acc.calculated'))
      await load()
    } catch (e) { toast(e instanceof Error ? e.message : t('acc.error'), 'error') }
  }

  const open = async (id: string) => {
    try {
      setDrill(null)
      setEntry((await api.get<{ data: Entry }>(`/accounting-entries/${id}`)).data)
    } catch (e) { fail(e) }
  }

  const openLine = async (l: EntryLine) => {
    if (!entry) return
    const q = new URLSearchParams({ account_code: l.account_code, ...(l.cost_center_id ? { cost_center_id: l.cost_center_id } : {}) })
    try { setDrill((await api.get<{ data: Drill }>(`/accounting-entries/${entry.id}/drilldown?${q.toString()}`)).data) } catch (e) { fail(e) }
  }

  const act = async (action: 'export' | 'post' | 'reverse' | 'send') => {
    if (!entry) return
    try {
      if (action === 'export') {
        const r = await api.post<{ data: Entry & { export: { id: string } } }>(`/accounting-entries/${entry.id}/export`, { channel: 'file', template_id: template || null })
        const file = await api.download(`/accounting-exports/${r.data.export.id}/download`)
        const url = URL.createObjectURL(file.blob)
        const a = document.createElement('a')
        a.href = url
        a.download = file.filename
        a.click()
        URL.revokeObjectURL(url)
      } else if (action === 'send') {
        await api.post(`/accounting-entries/${entry.id}/export`, { channel: 'api' })
      } else if (action === 'post') {
        const ref = window.prompt(t('acc.reference_prompt')) ?? ''
        await api.post(`/accounting-entries/${entry.id}/post`, { external_reference: ref || null })
      } else {
        const reason = window.prompt(t('acc.reverse_prompt')) ?? ''
        if (!reason) return
        await api.post(`/accounting-entries/${entry.id}/reverse`, { reason })
      }
      toast(t(`acc.done_${action}`))
      await open(entry.id)
      await load()
    } catch (e) { toast(e instanceof Error ? e.message : t('acc.error'), 'error') }
  }

  const saveFormat = async () => {
    try {
      await api.post('/accounting-export-templates', {
        name: fmtName, legal_entity_id: entity, format: 'csv', delimiter: fmtDelimiter, decimal_separator: fmtDecimal, date_format: 'd/m/Y',
        include_header: true, layout: 'summary', is_default: templates.length === 0,
        columns: ['entry_date', 'account_code', 'cost_center_code', 'debit', 'credit', 'description'].map((field) => ({ field, header: t(`acc.field_${field}`) })),
      })
      setFmtName('')
      toast(t('acc.format_saved'))
      await load()
    } catch (e) { toast(e instanceof Error ? e.message : t('acc.error'), 'error') }
  }

  return (
    <>
      <PageHeader title={t('acc.title')} sub={t('acc.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <div className="card" style={{ padding: 16, display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'flex-end' }}>
          <div>
            <label className="form-label" htmlFor="acc-entity">{t('acc.entity')}</label>
            <select id="acc-entity" className="form-control" value={entity} onChange={(e) => setEntity(e.target.value)}>
              {entities.map((e) => <option key={e.id} value={e.id}>{e.legal_name}</option>)}
            </select>
          </div>
          <div>
            <label className="form-label" htmlFor="acc-period">{t('acc.period')}</label>
            <input id="acc-period" type="month" className="form-control" value={period} onChange={(e) => setPeriod(e.target.value)} />
          </div>
        </div>
        <div className="tabs" role="tablist">
          {TABS.map((k) => <button key={k} type="button" role="tab" aria-selected={tab === k} className={`tab${tab === k ? ' on' : ''}`} onClick={() => { setTab(k); setEntry(null) }}>{t(`acc.tab_${k}`)}</button>)}
        </div>
        {error && <Notice tone="error">{error}</Notice>}

        {tab === 'provisions' && (
          <section className="card">
            {can('payroll.accounting_entries.create') && <div style={{ padding: 12 }}><button type="button" className="btn btn-pri" onClick={() => void calculate()}>{t('acc.calculate', { period })}</button></div>}
            {runs.length === 0 ? <EmptyState title={t('acc.no_runs_title')} text={t('acc.no_runs_text')} /> : (
              <table className="table">
                <thead><tr><th>{t('acc.col_period')}</th><th>{t('acc.col_kind')}</th><th>{t('acc.col_month')}</th><th>{t('acc.col_accumulated')}</th><th>{t('acc.col_paid')}</th><th>{t('acc.col_adjustment')}</th></tr></thead>
                <tbody>
                  {runs.flatMap((r) => KINDS.filter((k) => r.totals[k]).map((k) => (
                    <tr key={r.id + k}>
                      <td>{r.period_code} <span className="tag gr">{t(`acc.status_${r.status}`)}</span></td>
                      <td>{t(`acc.kind_${k}`)}</td>
                      <td>{money(r.totals[k].amount)}</td>
                      <td>{money(r.totals[k].accumulated)}</td>
                      <td>{money(r.totals[k].paid)}</td>
                      <td>{money(r.totals[k].adjustment)}</td>
                    </tr>
                  )))}
                </tbody>
              </table>
            )}
          </section>
        )}

        {tab === 'entries' && !entry && (
          <section className="card">
            {entries.length === 0 ? <EmptyState title={t('acc.no_entries_title')} text={t('acc.no_entries_text')} /> : (
              <table className="table">
                <thead><tr><th>{t('acc.col_period')}</th><th>{t('acc.col_source')}</th><th>{t('acc.col_status')}</th><th>{t('acc.col_debit')}</th><th>{t('acc.col_credit')}</th><th>{t('acc.col_check')}</th><th /></tr></thead>
                <tbody>
                  {entries.map((e) => (
                    <tr key={e.id}>
                      <td>{e.period}</td>
                      <td>{t(`acc.source_${e.source}`)}</td>
                      <td>{t(`acc.entry_${e.status}`)}{e.resend_required && <span className="tag wa">{t('acc.resend')}</span>}</td>
                      <td>{money(e.total_debit)}</td>
                      <td>{money(e.total_credit)}</td>
                      <td><span className={`tag ${e.balanced && e.complete ? 'ok' : 'er'}`}>{t(e.balanced && e.complete ? 'acc.balanced' : 'acc.incomplete')}</span></td>
                      <td><button type="button" className="btn btn-ter" onClick={() => void open(e.id)}>{t('acc.see')}</button></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </section>
        )}

        {tab === 'entries' && entry && (
          <section className="card" style={{ padding: 16 }}>
            <button type="button" className="btn btn-ter" onClick={() => setEntry(null)}>{t('acc.back')}</button>
            <h2>{t(`acc.source_${entry.source}`)} · {entry.period} · {t(`acc.entry_${entry.status}`)}</h2>
            {entry.missing_rules.length > 0 && (
              <Notice tone="error">{t('acc.missing_rules', { concepts: entry.missing_rules.map((m) => `${m.concept_code} (${money(m.amount)})`).join(', ') })}</Notice>
            )}
            <table className="table">
              <thead><tr><th>{t('acc.col_account')}</th><th>{t('acc.col_cost_center')}</th><th>{t('acc.col_debit')}</th><th>{t('acc.col_credit')}</th></tr></thead>
              <tbody>
                {entry.lines.map((l) => (
                  <tr key={l.account_code + (l.cost_center_id ?? '')} onClick={() => void openLine(l)} style={{ cursor: 'pointer' }}>
                    <td>{l.account_code} {l.account_name}</td><td>{l.cost_center_code ?? '—'}</td><td>{money(l.debit)}</td><td>{money(l.credit)}</td>
                  </tr>
                ))}
                <tr><th colSpan={2}>{t('acc.total')}</th><th>{money(entry.total_debit)}</th><th>{money(entry.total_credit)}</th></tr>
              </tbody>
            </table>
            {drill && (
              <div className="card" style={{ padding: 12 }}>
                <h3>{t('acc.drill_title')}</h3>
                <ul>{drill.concepts.map((c) => <li key={(c.concept_code ?? '') + c.debit.amount}>{c.concept_code} {c.concept_name}: {money(c.debit)} / {money(c.credit)} · {t('acc.people', { count: c.employments })}</li>)}</ul>
                {drill.employments === null ? <p className="sub2">{t('acc.no_salary_permission')}</p>
                  : <ul>{drill.employments.map((w, i) => <li key={i}>{w.employee_name} · {w.concept_code}: {money(w.debit)} / {money(w.credit)}</li>)}</ul>}
              </div>
            )}
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
              {entry.allowed_actions.includes('export') && can('payroll.accounting_entries.export') && (
                <>
                  <select aria-label={t('acc.format')} className="form-control" style={{ maxWidth: 260 }} value={template} onChange={(e) => setTemplate(e.target.value)}>
                    {templates.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                  </select>
                  <button type="button" className="btn btn-pri" disabled={!template} onClick={() => void act('export')}>{t('acc.export_file')}</button>
                  <button type="button" className="btn btn-sec" onClick={() => void act('send')}>{t('acc.export_api')}</button>
                </>
              )}
              {entry.allowed_actions.includes('post') && can('payroll.accounting_entries.post') && <button type="button" className="btn btn-sec" onClick={() => void act('post')}>{t('acc.post')}</button>}
              {entry.allowed_actions.includes('reverse') && can('payroll.accounting_entries.create') && <button type="button" className="btn btn-ter" onClick={() => void act('reverse')}>{t('acc.reverse')}</button>}
            </div>
          </section>
        )}

        {tab === 'cost' && cost && (
          <section className="card">
            <table className="table">
              <thead><tr><th>{t('acc.col_unit')}</th><th>{t('acc.col_headcount')}</th><th>{t('acc.col_remuneration')}</th><th>{t('acc.col_contributions')}</th><th>{t('acc.col_provisions')}</th><th>{t('acc.total')}</th></tr></thead>
              <tbody>
                {cost.by_unit.map((u) => (
                  <tr key={u.org_unit_id ?? 'none'}><td>{u.org_unit_name ?? t('acc.no_unit')}</td><td>{u.headcount}</td><td>{money(u.remuneration)}</td><td>{money(u.employer_contributions)}</td><td>{money(u.provisions)}</td><td>{money(u.total)}</td></tr>
                ))}
                <tr><th colSpan={5}>{t('acc.total')}</th><th>{money(cost.total)}</th></tr>
              </tbody>
            </table>
            {!cost.detail_visible && <p className="sub2" style={{ padding: 12 }}>{t('acc.no_salary_permission')}</p>}
            {cost.by_cost_center && <ul style={{ padding: 12 }}>{cost.by_cost_center.map((c) => <li key={c.cost_center_code ?? 'none'}>{c.cost_center_code ?? t('acc.no_cost_center')}: {money(c.total)}</li>)}</ul>}
          </section>
        )}

        {tab === 'formats' && (
          <section className="card" style={{ padding: 16 }}>
            <ul>{templates.map((x) => <li key={x.id}>{x.name}{x.is_default && <span className="tag ok">{t('acc.default')}</span>}</li>)}</ul>
            {can('payroll.accounting_accounts.update') && (
              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
                <div><label className="form-label" htmlFor="acc-fmt-name">{t('acc.format_name')}</label><input id="acc-fmt-name" className="form-control" value={fmtName} onChange={(e) => setFmtName(e.target.value)} /></div>
                <div><label className="form-label" htmlFor="acc-fmt-del">{t('acc.delimiter')}</label>
                  <select id="acc-fmt-del" className="form-control" value={fmtDelimiter} onChange={(e) => setFmtDelimiter(e.target.value)}>{[';', ',', '|', 'tab'].map((d) => <option key={d} value={d}>{d}</option>)}</select></div>
                <div><label className="form-label" htmlFor="acc-fmt-dec">{t('acc.decimal')}</label>
                  <select id="acc-fmt-dec" className="form-control" value={fmtDecimal} onChange={(e) => setFmtDecimal(e.target.value)}>{[',', '.'].map((d) => <option key={d} value={d}>{d}</option>)}</select></div>
                <button type="button" className="btn btn-pri" disabled={!fmtName} onClick={() => void saveFormat()}>{t('acc.save_format')}</button>
              </div>
            )}
          </section>
        )}
        {toastNode}
      </main>
    </>
  )
}
