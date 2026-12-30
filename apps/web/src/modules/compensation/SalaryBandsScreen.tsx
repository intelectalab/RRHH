'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { notifyLoadError } from '@/lib/loadErrors'
import { formatDate, formatMoney, formatNumber, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { ask } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { useCurrency } from '@/modules/session/useCurrency'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import type { BandOutlier, Money, SalaryBand } from './types'

type Option = { id: string; name: string; code?: string }

const CATALOGS = { job_profile_id: '/job-profiles', job_level_id: '/job-levels', job_category_id: '/job-categories' } as const

const EMPTY = { name: '', job_profile_id: '', job_level_id: '', job_category_id: '', min: '', mid: '', max: '', currency: '', valid_from: '' }

export function money(m: Money | null | undefined, locale: string): string {
  return m ? formatMoney(locale, m) : '—'
}

/**
 * Compensación → Bandas salariales (COM-2) y casos fuera de banda (COM-3). Cada cambio crea una versión con fecha
 * efectiva; el compa-ratio y la posición los calcula la API. Sin permiso de sueldo no se piden los casos.
 */
export function SalaryBandsScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState('bands')
  const [error, setError] = useState<string | null>(null)
  const [asOf, setAsOf] = useState(localToday())
  const [bands, setBands] = useState<SalaryBand[]>([])
  const currency = useCurrency()
  const [form, setForm] = useState({ ...EMPTY, currency })
  const [history, setHistory] = useState<{ band: SalaryBand; versions: SalaryBand[] } | null>(null)
  const [outliers, setOutliers] = useState<BandOutlier[]>([])
  const [catalogs, setCatalogs] = useState<Record<'job_profile_id' | 'job_level_id' | 'job_category_id', Option[]>>({ job_profile_id: [], job_level_id: [], job_category_id: [] })
  const salary = can('people.employments.salary.view')

  const fail = (e: unknown) => setError(e instanceof Error ? e.message : t('com.error'))

  const load = useCallback(async () => {
    try {
      setBands((await api.get<{ data: SalaryBand[] }>(`/salary-bands?as_of=${asOf}`)).data)
      if (salary) setOutliers((await api.get<{ data: BandOutlier[] }>(`/band-outliers?as_of=${asOf}`)).data)
      setError(null)
    } catch (e) { setError(e instanceof Error ? e.message : t('com.error')) }
  }, [asOf, salary, t])

  useEffect(() => { void load() }, [load])
  useEffect(() => {
    if (!can('compensation.bands.create')) return
    void (async () => {
      try {
        const out = { job_profile_id: [] as Option[], job_level_id: [] as Option[], job_category_id: [] as Option[] }
        for (const [k, path] of Object.entries(CATALOGS) as Array<[keyof typeof CATALOGS, string]>) out[k] = (await api.get<{ data: Option[] }>(`${path}?per_page=100`)).data
        setCatalogs(out)
      } catch (e) { notifyLoadError(e) }
    })()
  }, [can])

  const amount = (v: string) => (v ? { amount: v, currency: form.currency } : undefined)

  const create = async () => {
    try {
      await api.post('/salary-bands', {
        name: form.name, job_profile_id: form.job_profile_id || undefined, job_level_id: form.job_level_id || undefined, job_category_id: form.job_category_id || undefined,
        min: amount(form.min), mid: amount(form.mid), max: amount(form.max), valid_from: form.valid_from,
      })
      setForm({ ...EMPTY, currency }); toast(t('com.band_created')); await load()
    } catch (e) { fail(e) }
  }

  const newVersion = async (b: SalaryBand) => {
    const v = await ask({ title: t('com.new_version'), fields: [
      { name: 'effective', label: t('com.prompt_effective_on'), type: 'date', value: localToday() },
      { name: 'min', label: `${t('com.prompt_min')} (${b.min?.currency ?? currency})`, type: 'money', value: b.min?.amount ?? '' },
      { name: 'max', label: `${t('com.prompt_max')} (${b.max?.currency ?? currency})`, type: 'money', value: b.max?.amount ?? '' },
      { name: 'reason', label: t('com.prompt_reason'), type: 'textarea' },
    ] })
    if (!v) return
    try {
      await api.request(`/salary-bands/${b.id}`, 'PATCH', { effective_on: v.effective, min: { amount: v.min, currency: b.min?.currency ?? currency }, max: { amount: v.max, currency: b.max?.currency ?? currency }, change_reason: v.reason })
      toast(t('com.band_versioned')); await load()
    } catch (e) { fail(e) }
  }

  const archive = async (b: SalaryBand) => {
    const v = await ask({ title: t('com.archive'), fields: [
      { name: 'last_day', label: t('com.prompt_last_day'), type: 'date', value: localToday() }, { name: 'reason', label: t('com.prompt_reason'), type: 'textarea' },
    ] })
    if (!v) return
    try { await api.post(`/salary-bands/${b.id}/archive`, v); toast(t('com.band_archived')); await load() } catch (e) { fail(e) }
  }

  const openHistory = async (b: SalaryBand) => {
    try { setHistory({ band: b, versions: (await api.get<{ data: SalaryBand[] }>(`/salary-bands/${b.id}/history`)).data }) } catch (e) { fail(e) }
  }

  const pick = (id: keyof typeof CATALOGS) => (
    <div><label className="form-label" htmlFor={`sb-${id}`}>{t(`com.f_${id}`)}</label>
      <select id={`sb-${id}`} className="form-control" value={form[id]} onChange={(e) => setForm({ ...form, [id]: e.target.value })}>
        <option value="">{t('com.any')}</option>
        {catalogs[id].map((o) => <option key={o.id} value={o.id}>{o.code ? `${o.code} · ${o.name}` : o.name}</option>)}
      </select></div>
  )

  const field = (id: keyof typeof EMPTY, type = 'text') => (
    <div><label className="form-label" htmlFor={`sb-${id}`}>{t(`com.f_${id}`)}</label>
      <input id={`sb-${id}`} type={type} className="form-control" value={form[id]} onChange={(e) => setForm({ ...form, [id]: e.target.value })} /></div>
  )

  const bandsTab = (
    <>
      <div style={{ display: 'flex', gap: 8, alignItems: 'end' }}>
        <div><label className="form-label" htmlFor="sb-asof">{t('com.as_of')}</label>
          <input id="sb-asof" type="date" className="form-control" value={asOf} onChange={(e) => setAsOf(e.target.value)} /></div>
      </div>
      {can('compensation.bands.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('com.new_band')}</h2>
          <p className="sub2">{t('com.new_band_hint')}</p>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            {field('name')}{pick('job_profile_id')}{pick('job_level_id')}{pick('job_category_id')}
            {field('min', 'number')}{field('mid', 'number')}{field('max', 'number')}{field('currency')}{field('valid_from', 'date')}
          </div>
          <div><button type="button" className="btn btn-primary" disabled={!form.name || !form.min || !form.max || !form.valid_from} onClick={() => void create()}>{t('com.create')}</button></div>
        </section>
      )}
      <section className="card">
        {bands.length === 0 ? <EmptyState title={t('com.bands_empty_title')} text={t('com.bands_empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('com.f_name')}</th><th>{t('com.f_min')}</th><th>{t('com.f_mid')}</th><th>{t('com.f_max')}</th><th>{t('com.validity')}</th><th /></tr></thead>
              <tbody>
                {bands.map((b) => (
                  <tr key={b.id}>
                    <td><b>{b.name}</b>{b.change_reason && <div className="sub2">{b.change_reason}</div>}</td>
                    <td>{money(b.min, locale)}</td><td>{money(b.mid, locale)}</td><td>{money(b.max, locale)}</td>
                    <td>{formatDate(locale, b.valid_from)}{b.valid_to ? ` – ${formatDate(locale, b.valid_to)}` : ''}</td>
                    <td style={{ whiteSpace: 'nowrap' }}>
                      <button type="button" className="btn btn-ter btn-sm" onClick={() => void openHistory(b)}>{t('com.history')}</button>
                      {can('compensation.bands.update') && <button type="button" className="btn btn-ter btn-sm" onClick={() => void newVersion(b)}>{t('com.new_version')}</button>}
                      {can('compensation.bands.update') && !b.valid_to && <button type="button" className="btn btn-ter btn-sm" onClick={() => void archive(b)}>{t('com.archive')}</button>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
      {history && (
        <section className="card" style={{ padding: 16 }}>
          <h2>{t('com.history_of', { name: history.band.name })}</h2>
          <ol>{history.versions.map((v) => <li key={v.id}>{formatDate(locale, v.valid_from)}{v.valid_to ? ` – ${formatDate(locale, v.valid_to)}` : ''}: {money(v.min, locale)} · {money(v.mid, locale)} · {money(v.max, locale)}{v.change_reason ? ` (${v.change_reason})` : ''}</li>)}</ol>
        </section>
      )}
    </>
  )

  const outliersTab = (
    <section className="card">
      {outliers.length === 0 ? <EmptyState title={t('com.outliers_empty_title')} text={t('com.outliers_empty_text')} /> : (
        <div className="tabla-wrap">
          <table className="table">
            <thead><tr><th>{t('com.person')}</th><th>{t('com.unit')}</th><th>{t('com.band')}</th><th>{t('com.salary')}</th><th>{t('com.compa_ratio')}</th><th>{t('com.position')}</th></tr></thead>
            <tbody>
              {outliers.map((o) => (
                <tr key={o.employment_id}>
                  <td>{o.full_name}<div className="sub2">{o.employee_code ?? ''}</div></td>
                  <td>{o.org_unit_name ?? '—'}</td>
                  <td>{o.band?.name ?? '—'}<div className="sub2">{money(o.band?.min, locale)} – {money(o.band?.max, locale)}</div></td>
                  <td>{money(o.base_salary, locale)}</td>
                  <td>{o.compa_ratio !== null ? formatNumber(locale, o.compa_ratio) : '—'}</td>
                  <td><StatusBadge tone={o.band_position === 'below' ? 'wa' : 'er'}>{t(`com.position_${o.band_position}`)}</StatusBadge></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )

  const items = [
    { id: 'bands', label: t('com.tab_bands'), content: bandsTab },
    ...(salary ? [{ id: 'outliers', label: t('com.tab_outliers'), content: outliersTab, count: outliers.length }] : []),
  ]

  return (
    <>
      <PageHeader title={t('com.bands_title')} sub={t('com.bands_sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        <Tabs items={items} value={tab} onChange={setTab} label={t('com.bands_title')} />
        {toastNode}
      </main>
    </>
  )
}
