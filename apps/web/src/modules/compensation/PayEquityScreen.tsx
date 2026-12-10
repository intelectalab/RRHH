'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatNumber, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { money } from './SalaryBandsScreen'
import type { CategoryChart, EquityLine, EquityReport, PolicyCommunication, SalaryPolicy } from './types'

type Option = { id: string; name: string }

const POLICY_TONE = { draft: 'gr', published: 'ok', archived: 'in' } as const

/**
 * Compensación → Igualdad salarial (COM-7, COM-8 · Ley 30709): cuadro de categorías y funciones, política remunerativa
 * con su comunicación y acuse, y reporte de brecha por categoría y sexo. Los promedios, la supresión de grupos pequeños
 * y la marca de justificación los calcula la API.
 */
export function PayEquityScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState('chart')
  const [error, setError] = useState<string | null>(null)
  const [chart, setChart] = useState<CategoryChart | null>(null)
  const [entities, setEntities] = useState<Option[]>([])
  const [policies, setPolicies] = useState<SalaryPolicy[]>([])
  const [comms, setComms] = useState<PolicyCommunication[]>([])
  const [policyForm, setPolicyForm] = useState({ legal_entity_id: '', title: '', criteria: '', valid_from: '' })
  const [reports, setReports] = useState<EquityReport[]>([])
  const [reportForm, setReportForm] = useState({ legal_entity_id: '', reference_date: localToday() })
  const [report, setReport] = useState<EquityReport | null>(null)
  const canEdit = can('compensation.pay_equity.update')

  const fail = (e: unknown) => setError(e instanceof Error ? e.message : t('com.error'))

  const load = useCallback(async () => {
    try {
      setChart((await api.get<{ data: CategoryChart }>('/pay-equity/category-chart')).data)
      setPolicies((await api.get<{ data: SalaryPolicy[] }>('/salary-policies')).data)
      setComms((await api.get<{ data: PolicyCommunication[] }>('/salary-policy-communications?per_page=200')).data)
      setReports((await api.get<{ data: EquityReport[] }>('/pay-equity-reports')).data)
      setEntities((await api.get<{ data: Option[] }>('/legal-entities?per_page=200')).data)
      setError(null)
    } catch (e) { setError(e instanceof Error ? e.message : t('com.error')) }
  }, [t])

  useEffect(() => { void load() }, [load])

  const createPolicy = async () => {
    try {
      await api.post('/salary-policies', { ...policyForm, criteria: policyForm.criteria || undefined })
      setPolicyForm({ legal_entity_id: '', title: '', criteria: '', valid_from: '' }); toast(t('com.policy_created')); await load()
    } catch (e) { fail(e) }
  }

  const publish = async (p: SalaryPolicy) => {
    if (!window.confirm(t('com.confirm_publish'))) return
    try { await api.post(`/salary-policies/${p.id}/publish`); toast(t('com.policy_publish_done')); await load() } catch (e) { fail(e) }
  }

  const openReport = async (id: string) => {
    try { setReport((await api.get<{ data: EquityReport }>(`/pay-equity-reports/${id}`)).data) } catch (e) { fail(e) }
  }

  const generate = async () => {
    try {
      const r = await api.post<{ data: EquityReport }>('/pay-equity-reports', reportForm)
      setReport(r.data); toast(t('com.report_generated')); await load()
    } catch (e) { fail(e) }
  }

  const justify = async (l: EquityLine) => {
    const justification = window.prompt(t('com.prompt_justification'), l.justification ?? '') ?? ''
    const plan = window.prompt(t('com.prompt_plan'), l.correction_plan ?? '') ?? ''
    if (!justification && !plan) return
    try {
      const r = await api.request<{ data: EquityReport }>(`/pay-equity-report-lines/${l.id}`, 'PATCH', { justification: justification || null, correction_plan: plan || null })
      setReport(r.data)
    } catch (e) { fail(e) }
  }

  const finalize = async () => {
    if (!report) return
    try { const r = await api.post<{ data: EquityReport }>(`/pay-equity-reports/${report.id}/finalize`); setReport(r.data); toast(t('com.report_finalized')); await load() } catch (e) { fail(e) }
  }

  const entitySelect = (id: string, value: string, onChange: (v: string) => void) => (
    <div><label className="form-label" htmlFor={id}>{t('com.legal_entity')}</label>
      <select id={id} className="form-control" value={value} onChange={(e) => onChange(e.target.value)}>
        <option value="">{t('com.choose')}</option>
        {entities.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
      </select></div>
  )

  const chartTab = chart && (
    <>
      {chart.compliant ? <Notice tone="ok">{t('com.chart_ok')}</Notice> : <Notice tone="warn" title={t('com.chart_issues', { n: chart.issues.length })}><ul>{chart.issues.map((i, k) => <li key={k}>{i.message}</li>)}</ul></Notice>}
      <section className="card">
        {chart.categories.length === 0 ? <EmptyState title={t('com.chart_empty_title')} text={t('com.chart_empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('com.category')}</th><th>{t('com.functions')}</th><th>{t('com.responsibility')}</th><th>{t('com.requirements')}</th><th>{t('com.profiles')}</th></tr></thead>
              <tbody>{chart.categories.map((c) => (
                <tr key={c.id}>
                  <td><b>{c.name}</b><div className="sub2">{c.code}</div>{!c.complete && <StatusBadge tone="wa">{t('com.incomplete')}</StatusBadge>}</td>
                  <td>{c.functions ?? '—'}</td><td>{c.responsibility_level ?? '—'}</td><td>{c.requirements ?? '—'}</td>
                  <td>{c.job_profiles.map((p) => p.name).join(', ') || '—'}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        )}
      </section>
    </>
  )

  const policiesTab = (
    <>
      {can('compensation.pay_equity.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('com.new_policy')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            {entitySelect('pe-entity', policyForm.legal_entity_id, (v) => setPolicyForm({ ...policyForm, legal_entity_id: v }))}
            <div><label className="form-label" htmlFor="pe-title">{t('com.title')}</label><input id="pe-title" className="form-control" value={policyForm.title} onChange={(e) => setPolicyForm({ ...policyForm, title: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="pe-from">{t('com.f_valid_from')}</label><input id="pe-from" type="date" className="form-control" value={policyForm.valid_from} onChange={(e) => setPolicyForm({ ...policyForm, valid_from: e.target.value })} /></div>
          </div>
          <label className="form-label" htmlFor="pe-criteria">{t('com.criteria')}</label>
          <textarea id="pe-criteria" className="form-control" rows={4} value={policyForm.criteria} onChange={(e) => setPolicyForm({ ...policyForm, criteria: e.target.value })} />
          <div><button type="button" className="btn btn-primary" disabled={!policyForm.legal_entity_id || !policyForm.title || !policyForm.valid_from} onClick={() => void createPolicy()}>{t('com.create')}</button></div>
        </section>
      )}
      <section className="card">
        {policies.length === 0 ? <EmptyState title={t('com.policies_empty_title')} text={t('com.policies_empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('com.title')}</th><th>{t('com.version')}</th><th>{t('com.validity')}</th><th>{t('com.acknowledged')}</th><th>{t('com.status')}</th><th /></tr></thead>
              <tbody>{policies.map((p) => (
                <tr key={p.id}>
                  <td>{p.title}</td><td>{p.version}</td>
                  <td>{formatDate(locale, p.valid_from)}{p.valid_to ? ` – ${formatDate(locale, p.valid_to)}` : ''}</td>
                  <td>{p.communications.acknowledged} / {p.communications.total}</td>
                  <td><StatusBadge tone={POLICY_TONE[p.status]}>{t(`com.policy_${p.status}`)}</StatusBadge></td>
                  <td>{p.status === 'draft' && canEdit && <button type="button" className="btn btn-ter btn-sm" onClick={() => void publish(p)}>{t('com.publish')}</button>}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        )}
      </section>
      <section className="card">
        <h2 style={{ padding: '16px 16px 0' }}>{t('com.communications')}</h2>
        {comms.length === 0 ? <EmptyState title={t('com.comms_empty_title')} text={t('com.comms_empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('com.person')}</th><th>{t('com.title')}</th><th>{t('com.trigger')}</th><th>{t('com.communicated_at')}</th><th>{t('com.acknowledged')}</th></tr></thead>
              <tbody>{comms.map((c) => (
                <tr key={c.id}>
                  <td>{c.full_name ?? '—'}</td><td>{c.policy_title ?? '—'}</td><td>{t(`com.trigger_${c.trigger_kind}`)}</td>
                  <td>{formatDate(locale, c.communicated_at)}</td>
                  <td>{c.acknowledged_at ? <StatusBadge tone="ok">{formatDate(locale, c.acknowledged_at)}</StatusBadge> : <StatusBadge tone="wa">{t('com.pending')}</StatusBadge>}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        )}
      </section>
    </>
  )

  const reportsTab = (
    <>
      {can('compensation.pay_equity.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          {entitySelect('pr-entity', reportForm.legal_entity_id, (v) => setReportForm({ ...reportForm, legal_entity_id: v }))}
          <div><label className="form-label" htmlFor="pr-date">{t('com.reference_date')}</label><input id="pr-date" type="date" className="form-control" value={reportForm.reference_date} onChange={(e) => setReportForm({ ...reportForm, reference_date: e.target.value })} /></div>
          <button type="button" className="btn btn-primary" disabled={!reportForm.legal_entity_id} onClick={() => void generate()}>{t('com.generate')}</button>
        </section>
      )}
      <section className="card">
        {reports.length === 0 ? <EmptyState title={t('com.reports_empty_title')} text={t('com.reports_empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('com.reference_date')}</th><th>{t('com.status')}</th><th /></tr></thead>
              <tbody>{reports.map((r) => (
                <tr key={r.id}>
                  <td>{formatDate(locale, r.reference_date)}</td>
                  <td><StatusBadge tone={r.status === 'final' ? 'ok' : 'gr'}>{t(`com.report_${r.status}`)}</StatusBadge></td>
                  <td><button type="button" className="btn btn-ter btn-sm" onClick={() => void openReport(r.id)}>{t('com.open')}</button></td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        )}
      </section>
      {report?.lines && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('com.report_of', { date: formatDate(locale, report.reference_date) })}</h2>
          <p className="sub2">{t('com.report_rules', { n: report.min_group_size, pct: report.threshold_pct ? formatNumber(locale, report.threshold_pct) : '—' })}</p>
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('com.category')}</th><th>{t('com.women')}</th><th>{t('com.men')}</th><th>{t('com.gap')}</th><th>{t('com.previous_gap')}</th><th>{t('com.justification')}</th><th /></tr></thead>
              <tbody>{report.lines.map((l) => (
                <tr key={l.id}>
                  <td>{l.job_category_name ?? '—'}</td>
                  <td>{l.headcount_female}{!l.is_suppressed && <div className="sub2">{money(l.avg_salary_female, locale)}</div>}</td>
                  <td>{l.headcount_male}{!l.is_suppressed && <div className="sub2">{money(l.avg_salary_male, locale)}</div>}</td>
                  <td>{l.is_suppressed ? <StatusBadge tone="gr">{t('com.suppressed')}</StatusBadge> : l.gap_pct !== null ? `${formatNumber(locale, l.gap_pct)} %` : '—'}
                    {l.requires_justification && <div><StatusBadge tone="wa">{t('com.needs_justification')}</StatusBadge></div>}</td>
                  <td>{l.previous_gap_pct !== null ? `${formatNumber(locale, l.previous_gap_pct)} %` : '—'}</td>
                  <td>{l.justification ?? l.correction_plan ?? '—'}</td>
                  <td>{report.status === 'draft' && canEdit && <button type="button" className="btn btn-ter btn-sm" onClick={() => void justify(l)}>{t('com.justify')}</button>}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
          {report.status === 'draft' && canEdit && <div><button type="button" className="btn btn-primary" onClick={() => void finalize()}>{t('com.finalize')}</button></div>}
        </section>
      )}
    </>
  )

  const items = [
    { id: 'chart', label: t('com.tab_chart'), content: chartTab },
    { id: 'policies', label: t('com.tab_policies'), content: policiesTab },
    { id: 'reports', label: t('com.tab_reports'), content: reportsTab },
  ]

  return (
    <>
      <PageHeader title={t('com.equity_title')} sub={t('com.equity_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        <Tabs items={items} value={tab} onChange={setTab} label={t('com.equity_title')} />
        {toastNode}
      </main>
    </>
  )
}
