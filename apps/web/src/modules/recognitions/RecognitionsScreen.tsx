'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { loadOptions, type Option } from '@/modules/careers/careers'
import { ExportButton } from '@/modules/exports/ExportButton'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import type { CompanyValue, RecognitionReport } from './types'
import { Wall } from './Wall'

type Props = { onError: (e: unknown) => void; onDone: (msg: string) => void }

/**
 * Experiencia → Reconocimientos (REC-1 a REC-4): muro, valores e insignias, y reporte por valor y unidad. Configurar y
 * reportar exige engagement.recognitions.configure; el servidor lo vuelve a validar.
 */
export function RecognitionsScreen({ portal = false }: { portal?: boolean }) {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('rec.error')), [t])
  const onDone = useCallback((msg: string) => { setError(null); toast(msg) }, [toast])

  const items: TabItem[] = [{ id: 'wall', label: t('rec.tab_wall'), content: <Wall onError={onError} onDone={onDone} /> }]
  if (!portal && can('engagement.recognitions.configure')) {
    items.push({ id: 'values', label: t('rec.tab_values'), content: <ValuesTab onError={onError} onDone={onDone} /> })
    items.push({ id: 'report', label: t('rec.tab_report'), content: <ReportTab onError={onError} /> })
  }
  const [tab, setTab] = useState('wall')

  return (
    <>
      <PageHeader title={t('rec.title')} sub={t('rec.sub')} />
      <main className={portal ? 'main portal-main' : 'main'} id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length > 1 ? <Tabs items={items} value={tab} onChange={setTab} label={t('rec.title')} /> : <Wall onError={onError} onDone={onDone} />}
        {toastNode}
      </main>
    </>
  )
}

function ValuesTab({ onError, onDone }: Props) {
  const { t } = useT()
  const [rows, setRows] = useState<CompanyValue[]>([])
  const [value, setValue] = useState({ name: '', description: '', icon: '' })
  const [badge, setBadge] = useState({ company_value_id: '', name: '', description: '', icon: '' })

  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: CompanyValue[] }>('/company-values?filter[status]=all')).data) } catch (e) { onError(e) }
  }, [onError])
  useEffect(() => { void load() }, [load])

  const createValue = async () => {
    try { await api.post('/company-values', value); setValue({ name: '', description: '', icon: '' }); onDone(t('rec.value_created')); await load() } catch (e) { onError(e) }
  }
  const createBadge = async () => {
    try { await api.post('/recognition-badges', badge); setBadge({ ...badge, name: '', description: '', icon: '' }); onDone(t('rec.badge_created')); await load() } catch (e) { onError(e) }
  }
  const act = async (path: string) => {
    try { await api.post(path); onDone(t('rec.done')); await load() } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <Notice tone="info">{t('rec.values_note')}</Notice>
      <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <h2 style={{ width: '100%' }}>{t('rec.new_value')}</h2>
        <div><label className="form-label" htmlFor="rv-name">{t('rec.name')}</label>
          <input id="rv-name" className="form-control" value={value.name} onChange={(e) => setValue({ ...value, name: e.target.value })} /></div>
        <div><label className="form-label" htmlFor="rv-desc">{t('rec.description')}</label>
          <input id="rv-desc" className="form-control" value={value.description} onChange={(e) => setValue({ ...value, description: e.target.value })} /></div>
        <div><label className="form-label" htmlFor="rv-icon">{t('rec.icon')}</label>
          <input id="rv-icon" className="form-control" value={value.icon} onChange={(e) => setValue({ ...value, icon: e.target.value })} /></div>
        <button type="button" className="btn btn-primary" disabled={!value.name} onClick={() => void createValue()}>{t('rec.create')}</button>
      </section>
      <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <h2 style={{ width: '100%' }}>{t('rec.new_badge')}</h2>
        <div><label className="form-label" htmlFor="rb-value">{t('rec.value')}</label>
          <select id="rb-value" className="form-control" value={badge.company_value_id} onChange={(e) => setBadge({ ...badge, company_value_id: e.target.value })}>
            <option value="">{t('rec.choose')}</option>
            {rows.filter((v) => v.status === 'active').map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
          </select></div>
        <div><label className="form-label" htmlFor="rb-name">{t('rec.name')}</label>
          <input id="rb-name" className="form-control" value={badge.name} onChange={(e) => setBadge({ ...badge, name: e.target.value })} /></div>
        <div><label className="form-label" htmlFor="rb-icon">{t('rec.icon')}</label>
          <input id="rb-icon" className="form-control" value={badge.icon} onChange={(e) => setBadge({ ...badge, icon: e.target.value })} /></div>
        <button type="button" className="btn btn-primary" disabled={!badge.name || !badge.company_value_id} onClick={() => void createBadge()}>{t('rec.create')}</button>
      </section>
      {rows.length === 0 ? <EmptyState title={t('rec.values_empty_title')} text={t('rec.values_empty_text')} /> : (
        <table className="table">
          <thead><tr><th>{t('rec.value')}</th><th>{t('rec.badges')}</th><th>{t('rec.count')}</th><th>{t('rec.status')}</th><th /></tr></thead>
          <tbody>
            {rows.map((v) => (
              <tr key={v.id}>
                <td>{v.name}{v.description && <div className="sub2">{v.description}</div>}</td>
                <td>{v.badges.map((b) => (
                  <span key={b.id} style={{ marginRight: 8 }}>
                    <StatusBadge tone={b.status === 'active' ? 'ok' : 'gr'}>{b.name}</StatusBadge>
                    <button type="button" className="btn btn-tertiary" onClick={() => void act(`/recognition-badges/${b.id}/${b.status === 'active' ? 'deactivate' : 'activate'}`)}>
                      {t(b.status === 'active' ? 'rec.action_deactivate' : 'rec.action_activate')}
                    </button>
                  </span>
                ))}</td>
                <td>{v.recognitions_count}</td>
                <td><StatusBadge tone={v.status === 'active' ? 'ok' : 'gr'}>{t(`rec.status_${v.status}`)}</StatusBadge></td>
                <td>{v.allowed_actions.map((a) => (
                  <button key={a} type="button" className="btn btn-tertiary" onClick={() => void act(`/company-values/${v.id}/${a}`)}>{t(`rec.action_${a}`)}</button>
                ))}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </div>
  )
}

function ReportTab({ onError }: { onError: (e: unknown) => void }) {
  const { t } = useT()
  const today = localToday()
  const [range, setRange] = useState({ from: `${today.slice(0, 8)}01`, to: today, legal_entity_id: '', site_id: '' })
  const [entities, setEntities] = useState<Option[]>([])
  const [sites, setSites] = useState<Option[]>([])
  const [data, setData] = useState<RecognitionReport | null>(null)

  useEffect(() => {
    api.get<{ data: Array<{ id: string; legal_name: string }> }>('/legal-entities?per_page=100').then((r) => setEntities(r.data.map((x) => ({ id: x.id, name: x.legal_name })))).catch(() => setEntities([]))
    loadOptions('/sites').then(setSites).catch(() => setSites([]))
  }, [])
  useEffect(() => {
    const p = new URLSearchParams({ from: range.from, to: range.to })
    if (range.legal_entity_id) p.set('filter[legal_entity_id]', range.legal_entity_id)
    if (range.site_id) p.set('filter[site_id]', range.site_id)
    api.get<{ data: RecognitionReport }>(`/recognition-report?${p.toString()}`).then((r) => setData(r.data)).catch(onError)
  }, [range, onError])

  const filters: Record<string, string> = { from: range.from, to: range.to }
  if (range.legal_entity_id) filters.legal_entity_id = range.legal_entity_id
  if (range.site_id) filters.site_id = range.site_id

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <div><label className="form-label" htmlFor="rr-from">{t('rec.from')}</label>
          <input id="rr-from" type="date" className="form-control" value={range.from} onChange={(e) => setRange({ ...range, from: e.target.value })} /></div>
        <div><label className="form-label" htmlFor="rr-to">{t('rec.to')}</label>
          <input id="rr-to" type="date" className="form-control" value={range.to} onChange={(e) => setRange({ ...range, to: e.target.value })} /></div>
        <div><label className="form-label" htmlFor="rr-le">{t('rec.legal_entity')}</label>
          <select id="rr-le" className="form-control" value={range.legal_entity_id} onChange={(e) => setRange({ ...range, legal_entity_id: e.target.value })}>
            <option value="">{t('rec.all')}</option>
            {entities.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
          </select></div>
        <div><label className="form-label" htmlFor="rr-site">{t('rec.site')}</label>
          <select id="rr-site" className="form-control" value={range.site_id} onChange={(e) => setRange({ ...range, site_id: e.target.value })}>
            <option value="">{t('rec.all')}</option>
            {sites.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
          </select></div>
        <ExportButton resource="recognition_report" filters={filters} onError={(m) => onError(new Error(m))} />
      </div>
      {data && (
        <>
          <p>{t('rec.report_summary', { total: data.totals.recognitions, recipients: data.totals.recipients, givers: data.totals.givers, without: data.totals.units_without_recognitions })}</p>
          <h2>{t('rec.by_value')}</h2>
          <table className="table"><tbody>{data.by_value.map((v) => <tr key={v.company_value_id}><td>{v.name}</td><td>{v.recognitions}</td></tr>)}</tbody></table>
          <h2>{t('rec.by_unit')}</h2>
          <table className="table"><tbody>{data.by_unit.map((u) => (
            <tr key={u.org_unit_id}><td>{u.name}</td><td>{u.recognitions_received}</td><td>{u.without_recognitions && <StatusBadge tone="wa">{t('rec.without')}</StatusBadge>}</td></tr>
          ))}</tbody></table>
          <h2>{t('rec.top_receivers')}</h2>
          <table className="table"><tbody>{data.top_receivers.map((x) => <tr key={x.employment_id}><td>{x.name}</td><td>{x.recognitions}</td></tr>)}</tbody></table>
          <h2>{t('rec.top_givers')}</h2>
          <table className="table"><tbody>{data.top_givers.map((x) => <tr key={x.user_id}><td>{x.name}</td><td>{x.recognitions}</td></tr>)}</tbody></table>
        </>
      )}
    </div>
  )
}
