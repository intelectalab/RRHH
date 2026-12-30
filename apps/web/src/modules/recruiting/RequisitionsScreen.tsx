'use client'

import { useCallback, useEffect, useState } from 'react'
import { loadOptions, type Option } from '@/modules/careers/careers'
import { api } from '@/lib/api'
import { loadFailed } from '@/lib/loadErrors'
import { formatMoney } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { BoardTab, CandidatePanel, MetricsTab, TalentTab } from './RecruitingTabs'

type Money = { amount: string; currency: string }
type Posting = { id: string; channel: 'career_site' | 'internal' | 'job_board'; job_board_code: string | null; url_path: string | null; status: string; expires_at: string | null }
type Requisition = {
  id: string
  code: string
  title: string
  position_id: string | null
  status: 'draft' | 'pending_approval' | 'approved' | 'open' | 'on_hold' | 'filled' | 'cancelled'
  work_modality: string | null
  salary_range?: { min: Money | null; max: Money | null } | null
  managed_by_flow: boolean
  return_reason: string | null
  postings: Posting[]
  allowed_actions: string[]
}

const NEEDS_REASON = new Set(['return', 'cancel'])

/**
 * Talento → Reclutamiento (ATS-1, ATS-2, ATS-5 a ATS-7, ATS-9). Pestañas: vacantes, tablero de la vacante elegida,
 * candidatos y base de talento, e indicadores. Vacantes ligadas a posiciones con su estado (ME-05), aprobación (por flujo
 * si la organización lo publicó) y publicación por canales. La API valida la posición, la política de dotación y el
 * flujo; el rango salarial solo llega a quien tiene permiso de sueldos.
 */
export function RequisitionsScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [rows, setRows] = useState<Requisition[]>([])
  const [error, setError] = useState<string | null>(null)
  const [form, setForm] = useState({ position_id: '', title: '', description: '', requirements: '', work_modality: 'onsite', salary_min: '', salary_max: '' })
  const [channels, setChannels] = useState<Array<'career_site' | 'internal'>>(['career_site'])
  const [closesOn, setClosesOn] = useState('')
  const [tab, setTab] = useState('requisitions')
  const [selected, setSelected] = useState<string | null>(null)
  const [candidate, setCandidate] = useState<string | null>(null)
  const [positions, setPositions] = useState<Option[]>([])

  const fail = (e: unknown) => setError(e instanceof Error ? e.message : t('ats.error'))

  const load = useCallback(async () => {
    try {
      setRows((await api.get<{ data: Requisition[] }>('/job-requisitions')).data)
      setError(null)
    } catch (e) {
      setError(e instanceof Error ? e.message : t('ats.error'))
    }
  }, [t])

  useEffect(() => { void load() }, [load])
  useEffect(() => {
    if (can('recruiting.requisitions.create')) loadOptions('/positions', 'title').then(setPositions).catch(loadFailed(() => setPositions([])))
  }, [can])

  // Al elegir la posición se propone su nombre como puesto (se puede editar).
  const pickPosition = (id: string) => {
    const p = positions.find((x) => x.id === id)
    setForm((f) => ({ ...f, position_id: id, title: f.title === '' && p ? p.name : f.title }))
  }

  const create = async () => {
    try {
      const body: Record<string, unknown> = { position_id: form.position_id, title: form.title, description: form.description, requirements: form.requirements, work_modality: form.work_modality }
      if (form.salary_min) body.salary_min = form.salary_min
      if (form.salary_max) body.salary_max = form.salary_max
      await api.post('/job-requisitions', body)
      setForm({ position_id: '', title: '', description: '', requirements: '', work_modality: 'onsite', salary_min: '', salary_max: '' })
      toast(t('ats.created'))
      await load()
    } catch (e) { fail(e) }
  }

  const act = async (r: Requisition, action: string) => {
    try {
      const body: Record<string, unknown> = {}
      if (NEEDS_REASON.has(action)) {
        const reason = await askText(t('ats.reason_prompt'))
        if (!reason) return
        body.reason = reason
      }
      if (action === 'publish') {
        body.channels = channels
        if (closesOn) body.closes_on = closesOn
      }
      await api.post(`/job-requisitions/${r.id}/${action}`, body)
      toast(t('ats.done'))
      await load()
    } catch (e) { fail(e) }
  }

  const money = (m?: Money | null) => (m ? formatMoney(locale, m) : '—')
  const toggle = (c: 'career_site' | 'internal') => setChannels((cur) => (cur.includes(c) ? cur.filter((x) => x !== c) : [...cur, c]))

  const requisitionsTab = (
    <div style={{ display: 'grid', gap: 12 }}>
        {error && <Notice tone="error">{error}</Notice>}
        {can('recruiting.requisitions.create') && (
          <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
            <h2>{t('ats.new')}</h2>
            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
              <div><label className="form-label" htmlFor="ats-pos">{t('ats.position_id')}</label><select id="ats-pos" className="form-control" value={form.position_id} onChange={(e) => pickPosition(e.target.value)}>
                  <option value="">{t('ats.position_pick')}</option>
                  {positions.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor="ats-title">{t('ats.job_title')}</label><input id="ats-title" className="form-control" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="ats-mod">{t('ats.modality')}</label>
                <select id="ats-mod" className="form-control" value={form.work_modality} onChange={(e) => setForm({ ...form, work_modality: e.target.value })}>
                  {['onsite', 'remote', 'hybrid'].map((m) => <option key={m} value={m}>{t(`careers.modality_${m}`)}</option>)}
                </select></div>
              <div><label className="form-label" htmlFor="ats-min">{t('ats.salary_min')}</label><input id="ats-min" inputMode="decimal" autoComplete="off" className="form-control" value={form.salary_min} onChange={(e) => setForm({ ...form, salary_min: e.target.value })} /></div>
              <div><label className="form-label" htmlFor="ats-max">{t('ats.salary_max')}</label><input id="ats-max" inputMode="decimal" autoComplete="off" className="form-control" value={form.salary_max} onChange={(e) => setForm({ ...form, salary_max: e.target.value })} /></div>
            </div>
            <div><label className="form-label" htmlFor="ats-desc">{t('ats.description')}</label><textarea id="ats-desc" className="form-control" rows={3} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="ats-req">{t('ats.requirements')}</label><textarea id="ats-req" className="form-control" rows={3} value={form.requirements} onChange={(e) => setForm({ ...form, requirements: e.target.value })} /></div>
            <div><button type="button" className="btn btn-primary" disabled={!form.title || !form.position_id} onClick={() => void create()}>{t('ats.create')}</button></div>
          </section>
        )}
        {can('recruiting.requisitions.publish') && (
          <section className="card" style={{ padding: 12, display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'center' }}>
            <span className="sub2">{t('ats.publish_in')}</span>
            {(['career_site', 'internal'] as const).map((c) => (
              <label key={c} style={{ display: 'flex', gap: 4, alignItems: 'center' }}><input type="checkbox" checked={channels.includes(c)} onChange={() => toggle(c)} />{t(`ats.channel_${c}`)}</label>
            ))}
            <label htmlFor="ats-closes" className="sub2">{t('ats.closes_on')}</label>
            <input id="ats-closes" type="date" className="form-control" style={{ maxWidth: 180 }} value={closesOn} onChange={(e) => setClosesOn(e.target.value)} />
          </section>
        )}
        <section className="card">
          {rows.length === 0 ? <EmptyState title={t('ats.empty_title')} text={t('ats.empty_text')} /> : (
            <div className="tabla-wrap">
              <table className="table">
                <thead><tr><th>{t('ats.col_code')}</th><th>{t('ats.job_title')}</th><th>{t('ats.col_salary')}</th><th>{t('ats.col_status')}</th><th>{t('ats.col_postings')}</th><th /></tr></thead>
                <tbody>
                  {rows.map((r) => (
                    <tr key={r.id}>
                      <td>{r.code}</td>
                      <td>{r.title}{r.return_reason && r.status === 'draft' && <div className="sub2">{t('ats.returned', { reason: r.return_reason })}</div>}</td>
                      <td className="nowrap">{r.salary_range ? `${money(r.salary_range.min)} – ${money(r.salary_range.max)}` : '—'}</td>
                      <td>{t(`ats.status_${r.status}`)}{r.managed_by_flow && <div className="sub2">{t('ats.by_flow')}</div>}</td>
                      <td>{r.postings.filter((p) => p.status === 'published').map((p) => (
                        <div key={p.id} className="sub2">{p.url_path ? <a href={p.url_path} target="_blank" rel="noreferrer">{t(`ats.channel_${p.channel}`)}</a> : t(`ats.channel_${p.channel}`)}</div>
                      ))}</td>
                      <td>
                        {can('recruiting.applications.view') && <button type="button" className="btn btn-secondary btn-sm" onClick={() => { setSelected(r.id); setTab('board') }}>{t('ats.open_board')}</button>}
                        {r.allowed_actions.map((a) => <button key={a} type="button" className="btn btn-ter btn-sm" onClick={() => void act(r, a)}>{t(`ats.action_${a}`)}</button>)}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
    </div>
  )

  return (
    <>
      <PageHeader title={t('ats.title')} sub={t('ats.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        <Tabs label={t('ats.title')} value={tab} onChange={setTab} items={[
          { id: 'requisitions', label: t('ats.tab_requisitions'), content: requisitionsTab },
          { id: 'board', label: t('ats.tab_board'), content: <BoardTab requisitionId={selected} onOpenCandidate={setCandidate} /> },
          ...(can('recruiting.candidates.view') ? [{ id: 'talent', label: t('ats.tab_talent'), content: <TalentTab requisitionId={selected} onOpenCandidate={setCandidate} /> }] : []),
          { id: 'metrics', label: t('ats.tab_metrics'), content: <MetricsTab requisitionId={selected} /> },
        ]} />
        {candidate && <CandidatePanel id={candidate} onClose={() => setCandidate(null)} />}
        {toastNode}
      </main>
    </>
  )
}
