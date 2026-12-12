'use client'

import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'
import { formatDate } from '@/lib/format'
import { useT } from '@/lib/useT'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { DISCIPLINE_TONE, type DisciplinaryCase, type FaultType } from './types'

type Report = { id: string; number: string; employee_name: string; reported_on: string; stage: string; measure: { kind: string; effective_on: string } | null }

/**
 * Cumplimiento → Disciplina (DIS-1 a DIS-4): casos con imputación, descargos y medida decidida por una persona; tipos de
 * falta del reglamento interno; y, para el jefe, los hechos que reportó. La IA no participa en la decisión.
 */
export function DisciplineScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('dis.error')), [t])
  const onDone = useCallback((m: string) => { setError(null); toast(m) }, [toast])
  const items: TabItem[] = []
  if (can('discipline.cases.view')) items.push({ id: 'cases', label: t('dis.tab_cases'), content: <CasesTab onError={onError} onDone={onDone} /> })
  if (can('discipline.cases.update')) items.push({ id: 'faults', label: t('dis.tab_faults'), content: <FaultsTab onError={onError} onDone={onDone} /> })
  if (can('discipline.cases.report')) items.push({ id: 'reports', label: t('dis.tab_reports'), content: <ReportsTab onError={onError} onDone={onDone} /> })
  const [tab, setTab] = useState(items[0]?.id ?? 'cases')
  return (
    <>
      <PageHeader title={t('dis.title_screen')} sub={t('dis.sub_screen')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length > 0 && <Tabs items={items} value={tab} onChange={setTab} label={t('dis.title_screen')} />}
        {toastNode}
      </main>
    </>
  )
}

function CasesTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (m: string) => void }) {
  const { t, locale } = useT()
  const { can } = useSession()
  const [list, setList] = useState<DisciplinaryCase[]>([])
  const [faults, setFaults] = useState<FaultType[]>([])
  const [open, setOpen] = useState<DisciplinaryCase | null>(null)
  const [form, setForm] = useState({ employment_id: '', kind: 'misconduct', fault_type_id: '', incident_on: '', facts: '' })
  const [act, setAct] = useState<Record<string, string>>({})
  const [file, setFile] = useState<File | null>(null)
  const load = useCallback(async () => { try { setList((await api.get<{ data: DisciplinaryCase[] }>('/disciplinary-cases')).data) } catch (e) { onError(e) } }, [onError])
  useEffect(() => { void load(); api.get<{ data: FaultType[] }>('/disciplinary-fault-types?active=1').then((r) => setFaults(r.data)).catch(onError) }, [load, onError])
  const show = async (id: string) => { try { setOpen((await api.get<{ data: DisciplinaryCase }>(`/disciplinary-cases/${id}`)).data); setAct({}); setFile(null) } catch (e) { onError(e) } }
  const create = async () => {
    try { await api.post('/disciplinary-cases', { ...form, fault_type_id: form.fault_type_id || undefined, incident_on: form.incident_on || undefined }); setForm({ ...form, employment_id: '', facts: '' }); onDone(t('dis.done')); await load() } catch (e) { onError(e) }
  }
  const run = async (action: string) => {
    if (!open) return
    try {
      if (action === 'notify' || action === 'record-statement') {
        const body = new FormData(); Object.entries(act).forEach(([k, v]) => body.append(k, v)); if (file) body.append('file', file)
        await api.postForm(`/disciplinary-cases/${open.id}/${action}`, body)
      } else {
        await api.post(`/disciplinary-cases/${open.id}/${action}`, act)
      }
      onDone(t('dis.done')); await show(open.id); await load()
    } catch (e) { onError(e) }
  }
  const actions = open ? [...open.allowed_actions.map((a) => ({ notify_charge: 'notify', receive_defense: 'record-statement', decide: 'resolve' }[a.replace(/-/g, '_')] ?? a.replace(/_/g, '-'))).filter((a) => a !== 'open-defense'), ...(open.status === 'decided' ? ['notify-measure'] : [])] : []
  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('discipline.cases.create') && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <h2>{t('dis.new')}</h2>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
            <div><label className="form-label" htmlFor="dis-emp">{t('dis.employment_id')}</label><input id="dis-emp" className="form-control" value={form.employment_id} onChange={(e) => setForm({ ...form, employment_id: e.target.value })} /></div>
            <div><label className="form-label" htmlFor="dis-kind">{t('dis.kind')}</label><select id="dis-kind" className="form-control" value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })}>
              {['misconduct', 'performance', 'attendance', 'policy_violation', 'other'].map((k) => <option key={k} value={k}>{t(`dis.kind_${k}`)}</option>)}</select></div>
            <div><label className="form-label" htmlFor="dis-fault">{t('dis.fault_type')}</label><select id="dis-fault" className="form-control" value={form.fault_type_id} onChange={(e) => setForm({ ...form, fault_type_id: e.target.value })}>
              <option value="" />{faults.map((f) => <option key={f.id} value={f.id}>{f.code} · {f.name}</option>)}</select></div>
            <div><label className="form-label" htmlFor="dis-date">{t('dis.incident_on')}</label><input id="dis-date" type="date" className="form-control" value={form.incident_on} onChange={(e) => setForm({ ...form, incident_on: e.target.value })} /></div>
          </div>
          <div><label className="form-label" htmlFor="dis-facts">{t('dis.facts')}</label><textarea id="dis-facts" className="form-control" rows={3} value={form.facts} onChange={(e) => setForm({ ...form, facts: e.target.value })} /></div>
          <div><button type="button" className="btn btn-primary" disabled={!form.employment_id || !form.facts} onClick={() => void create()}>{t('dis.create')}</button></div>
        </section>
      )}
      {list.length === 0 ? <EmptyState title={t('dis.empty_title')} text={t('dis.empty_text')} /> : (
        <table className="table"><thead><tr><th>{t('dis.case')}</th><th>{t('dis.employee')}</th><th>{t('dis.status')}</th><th>{t('dis.defense_due')}</th><th /></tr></thead>
          <tbody>{list.map((c) => (
            <tr key={c.id}><td>{c.number}<div className="sub2">{t(`dis.origin_${c.origin}`)}</div></td><td>{c.employee_name}</td>
              <td><StatusBadge tone={DISCIPLINE_TONE[c.status] ?? 'gr'}>{t(`dis.status_${c.status}`)}</StatusBadge></td><td>{formatDate(locale, c.defense_due_on)}</td>
              <td><button type="button" className="btn btn-sm" onClick={() => void show(c.id)}>{t('dis.open')}</button></td></tr>
          ))}</tbody></table>
      )}
      {open && (
        <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
          <div style={{ display: 'flex', justifyContent: 'space-between' }}><h2>{open.number} · {open.employee_name}</h2><button type="button" className="btn" onClick={() => setOpen(null)}>{t('dis.close_panel')}</button></div>
          <p className="sub2">{open.fault_type_name ?? ''} · {open.internal_rule_reference ?? ''}</p>
          {open.facts && <p style={{ whiteSpace: 'pre-wrap' }}>{open.facts}</p>}
          {open.statement && <Notice tone="info" title={t('dis.statement')}>{open.statement}</Notice>}
          {open.measure && <p>{t(`dis.measure_${open.measure.kind}`)} · {formatDate(locale, open.measure.effective_on)}{open.measure.suspension_days ? ` · ${t('dis.days', { n: open.measure.suspension_days })}` : ''}</p>}
          <div style={{ display: 'grid', gap: 6 }}>
            {actions.includes('notify') && <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'end' }}>
              <select aria-label={t('dis.method')} className="form-control" value={act.method ?? ''} onChange={(e) => setAct({ ...act, method: e.target.value })}><option value="" />
                <option value="physical_receipt">{t('dis.method_physical_receipt')}</option><option value="e_signature">{t('dis.method_e_signature')}</option></select>
              <input aria-label={t('dis.receipt')} type="file" accept=".pdf,.png,.jpg,.jpeg" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
              <button type="button" className="btn btn-primary" onClick={() => void run('notify')}>{t('dis.action_notify')}</button></div>}
            {actions.includes('record-statement') && <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'end' }}>
              <textarea aria-label={t('dis.statement')} className="form-control" value={act.statement ?? ''} onChange={(e) => setAct({ ...act, statement: e.target.value })} />
              <button type="button" className="btn" onClick={() => void run('record-statement')}>{t('dis.action_record_statement')}</button>
              <button type="button" className="btn" onClick={() => { setAct({ none_submitted: '1' }); void api.post(`/disciplinary-cases/${open.id}/record-statement`, { none_submitted: true }).then(() => show(open.id)).catch(onError) }}>{t('dis.none_submitted')}</button></div>}
            {actions.includes('resolve') && can('discipline.cases.resolve') && <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', alignItems: 'end' }}>
              <select aria-label={t('dis.measure')} className="form-control" value={act.measure ?? ''} onChange={(e) => setAct({ ...act, measure: e.target.value })}><option value="" />
                {['verbal_warning', 'written_warning', 'suspension', 'dismissal', 'other'].map((m) => <option key={m} value={m}>{t(`dis.measure_${m}`)}</option>)}</select>
              {act.measure === 'suspension' && <input aria-label={t('dis.suspension_days')} type="number" min={1} className="form-control" value={act.suspension_days ?? ''} onChange={(e) => setAct({ ...act, suspension_days: e.target.value })} />}
              <input aria-label={t('dis.effective_on')} type="date" className="form-control" value={act.effective_on ?? ''} onChange={(e) => setAct({ ...act, effective_on: e.target.value })} />
              <textarea aria-label={t('dis.decision')} placeholder={t('dis.decision')} className="form-control" value={act.decision ?? ''} onChange={(e) => setAct({ ...act, decision: e.target.value })} />
              <button type="button" className="btn btn-primary" onClick={() => void run('resolve')}>{t('dis.action_resolve')}</button></div>}
            {actions.includes('notify-measure') && <div><button type="button" className="btn btn-primary" onClick={() => void run('notify-measure')}>{t('dis.action_notify_measure')}</button></div>}
            {actions.includes('archive') && <div style={{ display: 'flex', gap: 6 }}><input aria-label={t('dis.reason')} placeholder={t('dis.reason')} className="form-control" value={act.reason ?? ''} onChange={(e) => setAct({ ...act, reason: e.target.value })} />
              <button type="button" className="btn" onClick={() => void run('archive')}>{t('dis.action_archive')}</button></div>}
            {actions.includes('close') && <div><button type="button" className="btn" onClick={() => void run('close')}>{t('dis.action_close')}</button></div>}
          </div>
        </section>
      )}
    </div>
  )
}

function FaultsTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (m: string) => void }) {
  const { t } = useT()
  const [list, setList] = useState<FaultType[]>([])
  const [form, setForm] = useState({ code: '', name: '', severity: 'minor', internal_rule_reference: '', defense_days: '' })
  const load = useCallback(async () => { try { setList((await api.get<{ data: FaultType[] }>('/disciplinary-fault-types')).data) } catch (e) { onError(e) } }, [onError])
  useEffect(() => { void load() }, [load])
  const create = async () => { try { await api.post('/disciplinary-fault-types', { ...form, defense_days: form.defense_days ? Number(form.defense_days) : null }); onDone(t('dis.done')); await load() } catch (e) { onError(e) } }
  return (
    <div style={{ display: 'grid', gap: 12 }}>
      <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        {(['code', 'name', 'internal_rule_reference'] as const).map((f) => <div key={f}><label className="form-label" htmlFor={`ft-${f}`}>{t(`dis.ft_${f}`)}</label><input id={`ft-${f}`} className="form-control" value={form[f]} onChange={(e) => setForm({ ...form, [f]: e.target.value })} /></div>)}
        <div><label className="form-label" htmlFor="ft-sev">{t('dis.severity')}</label><select id="ft-sev" className="form-control" value={form.severity} onChange={(e) => setForm({ ...form, severity: e.target.value })}>
          {['minor', 'serious', 'very_serious'].map((s) => <option key={s} value={s}>{t(`dis.severity_${s}`)}</option>)}</select></div>
        <div><label className="form-label" htmlFor="ft-days">{t('dis.ft_defense_days')}</label><input id="ft-days" type="number" min={1} className="form-control" value={form.defense_days} onChange={(e) => setForm({ ...form, defense_days: e.target.value })} /></div>
        <button type="button" className="btn btn-primary" disabled={!form.code || !form.name || !form.internal_rule_reference} onClick={() => void create()}>{t('dis.create')}</button>
      </section>
      <table className="table"><tbody>{list.map((f) => <tr key={f.id}><td>{f.code}</td><td>{f.name}<div className="sub2">{f.internal_rule_reference}</div></td><td>{t(`dis.severity_${f.severity}`)}</td><td>{f.defense_days ?? '—'}</td></tr>)}</tbody></table>
    </div>
  )
}

function ReportsTab({ onError, onDone }: { onError: (e: unknown) => void; onDone: (m: string) => void }) {
  const { t, locale } = useT()
  const [list, setList] = useState<Report[]>([])
  const [form, setForm] = useState({ employment_id: '', incident_on: '', facts: '' })
  const load = useCallback(async () => { try { setList((await api.get<{ data: Report[] }>('/disciplinary-reports')).data) } catch (e) { onError(e) } }, [onError])
  useEffect(() => { void load() }, [load])
  const send = async () => { try { await api.post('/disciplinary-reports', { ...form, incident_on: form.incident_on || undefined }); setForm({ employment_id: '', incident_on: '', facts: '' }); onDone(t('dis.reported')); await load() } catch (e) { onError(e) } }
  return (
    <div style={{ display: 'grid', gap: 12 }}>
      <section className="card" style={{ padding: 16, display: 'grid', gap: 8 }}>
        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
          <div><label className="form-label" htmlFor="rp-emp">{t('dis.employment_id')}</label><input id="rp-emp" className="form-control" value={form.employment_id} onChange={(e) => setForm({ ...form, employment_id: e.target.value })} /></div>
          <div><label className="form-label" htmlFor="rp-date">{t('dis.incident_on')}</label><input id="rp-date" type="date" className="form-control" value={form.incident_on} onChange={(e) => setForm({ ...form, incident_on: e.target.value })} /></div>
        </div>
        <div><label className="form-label" htmlFor="rp-facts">{t('dis.facts')}</label><textarea id="rp-facts" className="form-control" rows={3} value={form.facts} onChange={(e) => setForm({ ...form, facts: e.target.value })} /></div>
        <div><button type="button" className="btn btn-primary" disabled={!form.employment_id || !form.facts} onClick={() => void send()}>{t('dis.report')}</button></div>
      </section>
      {list.length === 0 ? <EmptyState title={t('dis.reports_empty')} text={t('dis.reports_empty_text')} /> : (
        <table className="table"><tbody>{list.map((r) => (
          <tr key={r.id}><td>{r.number}</td><td>{r.employee_name}</td><td>{formatDate(locale, r.reported_on)}</td><td>{t(`dis.stage_${r.stage}`)}</td><td>{r.measure ? `${t(`dis.measure_${r.measure.kind}`)} · ${formatDate(locale, r.measure.effective_on)}` : ''}</td></tr>
        ))}</tbody></table>
      )}
    </div>
  )
}
