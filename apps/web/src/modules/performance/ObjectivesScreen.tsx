'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate, formatNumber } from '@/lib/format'
import { useT } from '@/lib/useT'
import { loadFailed } from '@/lib/loadErrors'
import { askConfirm } from '@/ui/dialogs'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { ObjectiveDetail, ProgressBar } from './ObjectiveDetail'
import { OBJECTIVE_TONE, type DashboardUnit, type GoalCycle, type Objective, type TreeNode } from './types'

type KrDraft = { title: string; metric_kind: 'number' | 'percent' | 'milestone' | 'boolean'; start_value: string; target_value: string; unit: string; milestones: string }

const EMPTY_KR: KrDraft = { title: '', metric_kind: 'number', start_value: '0', target_value: '', unit: '', milestones: '' }

/**
 * Talento → Objetivos (OKR-1 a OKR-4). Lista con filtros y creación, árbol de alineación con los objetivos sin
 * alinear, tablero por unidad con los «sin actualizar» y, para RRHH, los ciclos. Avances, estados y alcance los
 * resuelve la API; la pantalla solo muestra.
 */
export function ObjectivesScreen() {
  const { t, locale } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [tab, setTab] = useState('list')
  const [cycles, setCycles] = useState<GoalCycle[]>([])
  const [cycle, setCycle] = useState('')
  const [rows, setRows] = useState<Objective[]>([])
  const [tree, setTree] = useState<{ nodes: TreeNode[]; unaligned: Array<{ id: string; title: string; level: string; owner_name: string | null }> } | null>(null)
  const [board, setBoard] = useState<{ units: DashboardUnit[]; stale: Array<{ id: string; title: string; owner_name: string | null; days_without_update: number }> } | null>(null)
  const [detail, setDetail] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [form, setForm] = useState({ level: 'individual', title: '', parent_goal_id: '', weight: '', visibility: 'public', org_unit_id: '' })
  const [orgUnits, setOrgUnits] = useState<Array<{ id: string; name: string }>>([])
  useEffect(() => {
    if (form.level === 'org_unit') void api.get<{ data: Array<{ id: string; name: string }> }>('/org-units').then((r) => setOrgUnits(r.data)).catch(loadFailed(() => setOrgUnits([])))
  }, [form.level])
  const [krs, setKrs] = useState<KrDraft[]>([{ ...EMPTY_KR }])
  const [cycleForm, setCycleForm] = useState({ name: '', starts_on: '', ends_on: '', checkin_frequency_days: '14' })
  const manages = can('performance.objectives.manage_company')

  const fail = (e: unknown) => setError(e instanceof Error ? e.message : t('okr.error'))

  const loadCycles = useCallback(async () => {
    try {
      const list = (await api.get<{ data: GoalCycle[] }>('/goal-cycles')).data
      setCycles(list)
      setCycle((cur) => cur || list.find((c) => c.status === 'active')?.id || list[0]?.id || '')
    } catch (e) { setError(e instanceof Error ? e.message : t('okr.error')) }
  }, [t])

  const load = useCallback(async () => {
    if (!cycle) return
    try {
      setRows((await api.get<{ data: Objective[] }>(`/objectives?filter[goal_cycle_id]=${cycle}&per_page=200`)).data)
      const tr = await api.get<{ data: TreeNode[]; meta: { unaligned: Array<{ id: string; title: string; level: string; owner_name: string | null }> } }>(`/objectives-tree?cycle_id=${cycle}`)
      setTree({ nodes: tr.data, unaligned: tr.meta.unaligned })
      const db = await api.get<{ data: DashboardUnit[]; meta: { stale: Array<{ id: string; title: string; owner_name: string | null; days_without_update: number }> } }>(`/objectives-dashboard?cycle_id=${cycle}`)
      setBoard({ units: db.data, stale: db.meta.stale })
      setError(null)
    } catch (e) { setError(e instanceof Error ? e.message : t('okr.error')) }
  }, [cycle, t])

  useEffect(() => { void loadCycles() }, [loadCycles])
  useEffect(() => { void load() }, [load])

  const create = async () => {
    try {
      const body: Record<string, unknown> = { goal_cycle_id: cycle, level: form.level, title: form.title, visibility: form.visibility }
      if (form.parent_goal_id) body.parent_goal_id = form.parent_goal_id
      if (form.weight) body.weight = form.weight
      if (form.level === 'org_unit') body.org_unit_id = form.org_unit_id
      body.key_results = krs.filter((k) => k.title).map((k) => ({
        title: k.title, metric_kind: k.metric_kind, unit: k.unit || undefined,
        ...(k.metric_kind === 'milestone'
          ? { milestones: k.milestones.split('\n').map((m) => m.trim()).filter(Boolean).map((title) => ({ title })) }
          : k.metric_kind === 'boolean' ? {} : { start_value: k.start_value || '0', target_value: k.target_value }),
      }))
      const created = (await api.post<{ data: Objective }>('/objectives', body)).data
      setForm({ ...form, title: '', weight: '' }); setKrs([{ ...EMPTY_KR }])
      toast(t('okr.created'))
      setDetail(created.id)
      await load()
    } catch (e) { fail(e) }
  }

  const createCycle = async () => {
    try {
      const c = (await api.post<{ data: GoalCycle }>('/goal-cycles', { ...cycleForm, checkin_frequency_days: Number(cycleForm.checkin_frequency_days) || undefined })).data
      setCycleForm({ name: '', starts_on: '', ends_on: '', checkin_frequency_days: '14' })
      setCycle(c.id)
      await loadCycles()
    } catch (e) { fail(e) }
  }

  const cycleAction = async (c: GoalCycle, action: 'activate' | 'close') => {
    if (action === 'close' && !(await askConfirm(t('okr.confirm_close_cycle')))) return
    try { await api.post(`/goal-cycles/${c.id}/${action}`); await loadCycles(); await load() } catch (e) { fail(e) }
  }

  const parents = rows.filter((r) => r.level !== 'individual' && r.status !== 'cancelled')

  const renderNode = (n: TreeNode, depth: number) => (
    <li key={n.id} style={{ marginLeft: depth * 20 }}>
      <button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(n.id)}>{n.title}</button>
      <span className="sub2"> {t(`okr.level_${n.level}`)}{n.owner_name ? ` · ${n.owner_name}` : ''} · {formatNumber(locale, n.progress_pct)} %</span>
      {n.stale && <StatusBadge tone="wa">{t('okr.stale')}</StatusBadge>}
      {n.children.length > 0 && <ul className="portal-list">{n.children.map((c) => renderNode(c, depth + 1))}</ul>}
    </li>
  )

  const list = (
    <>
      {can('performance.objectives.create') && cycle && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('okr.new')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <div><label className="form-label" htmlFor="okr-level">{t('okr.level')}</label>
              <select id="okr-level" className="form-control" value={form.level} onChange={(e) => setForm({ ...form, level: e.target.value })}>
                {(manages ? ['company', 'org_unit', 'individual'] : ['individual']).map((l) => <option key={l} value={l}>{t(`okr.level_${l}`)}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="okr-title">{t('okr.title_field')}</label>
              <input id="okr-title" className="form-control" value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="okr-parent">{t('okr.parent')}</label>
              <select id="okr-parent" className="form-control" value={form.parent_goal_id} onChange={(e) => setForm({ ...form, parent_goal_id: e.target.value })}>
                <option value="">{t('okr.no_parent')}</option>
                {parents.map((p) => <option key={p.id} value={p.id}>{p.title}</option>)}
              </select></div>
            <div><label className="form-label" htmlFor="okr-weight">{t('okr.weight')}</label>
              <input id="okr-weight" inputMode="decimal" className="form-control" value={form.weight} onChange={(e) => setForm({ ...form, weight: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="okr-vis">{t('okr.visibility')}</label>
              <select id="okr-vis" className="form-control" value={form.visibility} onChange={(e) => setForm({ ...form, visibility: e.target.value })}>
                {['public', 'team', 'private'].map((v) => <option key={v} value={v}>{t(`okr.visibility_${v}`)}</option>)}
              </select></div>
            {form.level === 'org_unit' && (
              <div><label className="form-label" htmlFor="okr-unit">{t('okr.org_unit_id')}</label>
                <select id="okr-unit" className="form-select" value={form.org_unit_id} onChange={(e) => setForm({ ...form, org_unit_id: e.target.value })}>
                  <option value="">{t('okr.choose_unit')}</option>
                  {orgUnits.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
                </select></div>
            )}
          </div>
          <h3>{t('okr.key_results')}</h3>
          {krs.map((k, i) => (
            <div key={i} style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
              <div><label className="form-label" htmlFor={`kr-t-${i}`}>{t('okr.kr_title')}</label>
                <input id={`kr-t-${i}`} className="form-control" value={k.title} onChange={(e) => setKrs(krs.map((x, j) => (j === i ? { ...x, title: e.target.value } : x)))} /></div>
              <div><label className="form-label" htmlFor={`kr-k-${i}`}>{t('okr.metric_kind')}</label>
                <select id={`kr-k-${i}`} className="form-control" value={k.metric_kind} onChange={(e) => setKrs(krs.map((x, j) => (j === i ? { ...x, metric_kind: e.target.value as KrDraft['metric_kind'] } : x)))}>
                  {(['number', 'percent', 'milestone', 'boolean'] as const).map((m) => <option key={m} value={m}>{t(`okr.metric_${m}`)}</option>)}
                </select></div>
              {k.metric_kind === 'milestone' ? (
                <div><label className="form-label" htmlFor={`kr-m-${i}`}>{t('okr.milestones_one_per_line')}</label>
                  <textarea id={`kr-m-${i}`} className="form-control" rows={3} value={k.milestones} onChange={(e) => setKrs(krs.map((x, j) => (j === i ? { ...x, milestones: e.target.value } : x)))} /></div>
              ) : k.metric_kind !== 'boolean' && (
                <>
                  <div><label className="form-label" htmlFor={`kr-s-${i}`}>{t('okr.start_value')}</label>
                    <input id={`kr-s-${i}`} inputMode="decimal" className="form-control" value={k.start_value} onChange={(e) => setKrs(krs.map((x, j) => (j === i ? { ...x, start_value: e.target.value } : x)))} /></div>
                  <div><label className="form-label" htmlFor={`kr-g-${i}`}>{t('okr.target_value')}</label>
                    <input id={`kr-g-${i}`} inputMode="decimal" className="form-control" value={k.target_value} onChange={(e) => setKrs(krs.map((x, j) => (j === i ? { ...x, target_value: e.target.value } : x)))} /></div>
                  <div><label className="form-label" htmlFor={`kr-u-${i}`}>{t('okr.unit')}</label>
                    <input id={`kr-u-${i}`} className="form-control" value={k.unit} onChange={(e) => setKrs(krs.map((x, j) => (j === i ? { ...x, unit: e.target.value } : x)))} /></div>
                </>
              )}
            </div>
          ))}
          <div style={{ display: 'flex', gap: 8 }}>
            <button type="button" className="btn btn-ter btn-sm" onClick={() => setKrs([...krs, { ...EMPTY_KR }])}>{t('okr.add_kr')}</button>
            <button type="button" className="btn btn-primary" disabled={!form.title} onClick={() => void create()}>{t('okr.create')}</button>
          </div>
        </section>
      )}
      <section className="card">
        {rows.length === 0 ? <EmptyState title={t('okr.empty_title')} text={t('okr.empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('okr.title_field')}</th><th>{t('okr.level')}</th><th>{t('okr.owner')}</th><th>{t('okr.progress')}</th><th>{t('okr.status')}</th><th>{t('okr.due_on')}</th></tr></thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={r.id}>
                    <td><button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(r.id)}>{r.title}</button>{!r.parent_goal_id && r.level !== 'company' && <div className="sub2">{t('okr.unaligned')}</div>}</td>
                    <td>{t(`okr.level_${r.level}`)}</td>
                    <td>{r.owner_name ?? r.org_unit_name ?? '—'}</td>
                    <td style={{ minWidth: 120 }}>{formatNumber(locale, r.progress_pct)} %<ProgressBar pct={r.progress_pct} label={r.title} /></td>
                    <td><StatusBadge tone={OBJECTIVE_TONE[r.status]}>{t(`okr.status_${r.status}`)}</StatusBadge>{r.stale && <div><StatusBadge tone="wa">{t('okr.stale')}</StatusBadge></div>}</td>
                    <td className="nowrap">{formatDate(locale, r.due_on)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </>
  )

  const items = [
    { id: 'list', label: t('okr.tab_list'), content: list },
    { id: 'tree', label: t('okr.tab_tree'), content: (
      <section className="card" style={{ padding: 16 }}>
        {!tree || tree.nodes.length === 0 ? <EmptyState title={t('okr.empty_title')} text={t('okr.empty_text')} /> : <ul className="portal-list">{tree.nodes.map((n) => renderNode(n, 0))}</ul>}
        {tree && tree.unaligned.length > 0 && (
          <Notice tone="warn" title={t('okr.unaligned_title', { n: tree.unaligned.length })}>
            <ul>{tree.unaligned.map((u) => <li key={u.id}><button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(u.id)}>{u.title}</button>{u.owner_name ? ` · ${u.owner_name}` : ''}</li>)}</ul>
          </Notice>
        )}
      </section>
    ) },
    { id: 'board', label: t('okr.tab_board'), content: (
      <section className="card">
        {!board || board.units.length === 0 ? <EmptyState title={t('okr.empty_title')} text={t('okr.empty_text')} /> : (
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('okr.unit_col')}</th><th>{t('okr.objectives_col')}</th><th>{t('okr.progress')}</th><th>{t('okr.status_at_risk')}</th><th>{t('okr.stale')}</th><th>{t('okr.status_pending_approval')}</th></tr></thead>
              <tbody>
                {board.units.map((u) => (
                  <tr key={u.org_unit_id ?? 'none'}>
                    <td>{u.org_unit_name ?? t('okr.company_wide')}</td><td>{u.objectives}</td>
                    <td style={{ minWidth: 120 }}>{formatNumber(locale, u.avg_progress_pct)} %<ProgressBar pct={u.avg_progress_pct} label={u.org_unit_name ?? ''} /></td>
                    <td>{u.at_risk}</td><td>{u.stale > 0 ? <StatusBadge tone="wa">{u.stale}</StatusBadge> : 0}</td><td>{u.pending_approval}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {board && board.stale.length > 0 && (
          <Notice tone="warn" title={t('okr.stale_title')}>
            <ul>{board.stale.map((s) => <li key={s.id}><button type="button" className="btn btn-ter btn-sm" onClick={() => setDetail(s.id)}>{s.title}</button> {t('okr.days_without_update', { n: s.days_without_update, owner: s.owner_name ?? '—' })}</li>)}</ul>
          </Notice>
        )}
      </section>
    ) },
    ...(manages ? [{ id: 'cycles', label: t('okr.tab_cycles'), content: (
      <>
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'flex-end' }}>
          <div><label className="form-label" htmlFor="cy-name">{t('okr.cycle_name')}</label><input id="cy-name" className="form-control" value={cycleForm.name} onChange={(e) => setCycleForm({ ...cycleForm, name: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="cy-from">{t('okr.starts_on')}</label><input id="cy-from" type="date" className="form-control" value={cycleForm.starts_on} onChange={(e) => setCycleForm({ ...cycleForm, starts_on: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="cy-to">{t('okr.ends_on')}</label><input id="cy-to" type="date" className="form-control" value={cycleForm.ends_on} onChange={(e) => setCycleForm({ ...cycleForm, ends_on: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="cy-freq">{t('okr.frequency')}</label><input id="cy-freq" inputMode="numeric" className="form-control" value={cycleForm.checkin_frequency_days} onChange={(e) => setCycleForm({ ...cycleForm, checkin_frequency_days: e.target.value })} /></div>
          <button type="button" className="btn btn-primary" disabled={!cycleForm.name || !cycleForm.starts_on || !cycleForm.ends_on} onClick={() => void createCycle()}>{t('okr.create_cycle')}</button>
        </section>
        <section className="card">
          <div className="tabla-wrap">
            <table className="table">
              <thead><tr><th>{t('okr.cycle_name')}</th><th>{t('okr.period')}</th><th>{t('okr.frequency')}</th><th>{t('okr.objectives_col')}</th><th>{t('okr.status')}</th><th /></tr></thead>
              <tbody>
                {cycles.map((c) => (
                  <tr key={c.id}>
                    <td>{c.name}</td><td className="nowrap">{t('okr.range', { from: formatDate(locale, c.starts_on), to: formatDate(locale, c.ends_on) })}</td>
                    <td>{t('okr.every_days', { n: c.effective_checkin_frequency_days })}</td><td>{c.objectives}</td><td>{t(`okr.cycle_${c.status}`)}</td>
                    <td>
                      {c.status === 'draft' && <button type="button" className="btn btn-ter btn-sm" onClick={() => void cycleAction(c, 'activate')}>{t('okr.activate_cycle')}</button>}
                      {c.status === 'active' && <button type="button" className="btn btn-ter btn-sm" onClick={() => void cycleAction(c, 'close')}>{t('okr.close_cycle')}</button>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      </>
    ) }] : []),
  ]

  return (
    <>
      <PageHeader title={t('okr.title')} sub={t('okr.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error">{error}</Notice>}
        <div style={{ display: 'flex', gap: 8, alignItems: 'center', marginBottom: 12 }}>
          <label className="form-label" htmlFor="okr-cycle">{t('okr.cycle')}</label>
          <select id="okr-cycle" className="form-control" style={{ maxWidth: 280 }} value={cycle} onChange={(e) => setCycle(e.target.value)}>
            {cycles.length === 0 && <option value="">{t('okr.no_cycles')}</option>}
            {cycles.map((c) => <option key={c.id} value={c.id}>{c.name} · {t(`okr.cycle_${c.status}`)}</option>)}
          </select>
        </div>
        <Tabs items={items} value={tab} onChange={setTab} label={t('okr.title')} />
        {detail && <ObjectiveDetail id={detail} onClose={() => setDetail(null)} onChanged={() => void load()} />}
        {toastNode}
      </main>
    </>
  )
}
