'use client'

import { useCallback, useEffect, useState, type ReactNode } from 'react'
import { api } from '@/lib/api'
import { notifyLoadError } from '@/lib/loadErrors'
import { formatDate, localToday } from '@/lib/format'
import { useT } from '@/lib/useT'
import { askText } from '@/ui/dialogs'
import { useOptionalCompany } from '@/modules/session/CompanyProvider'
import { EntitySelect, useEntityField } from '@/modules/session/EntitySelect'
import { useSession } from '@/modules/session/SessionProvider'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { EmptyState } from '@/ui/components/States'
import { StatusBadge } from '@/ui/components/Status'
import { Tabs, type TabItem } from '@/ui/components/Tabs'
import { useToast } from '@/ui/components/Toast'
import { text, tone, type Row } from './types'

type Props = { onError: (e: unknown) => void; onDone: (msg: string) => void }
type Column = { key: string; label: string; render?: (r: Row) => ReactNode }

/**
 * SST (SST-1 a SST-11): tablero, incidentes, medidas correctivas, IPERC, inspecciones, aptitud médica, capacitaciones,
 * comité y sesiones, elecciones y registros obligatorios. Índices, niveles de riesgo, quórum, plazos y conservación los
 * calcula la API; cada pestaña aparece con su permiso y el servidor lo vuelve a validar (reglas 10 y 11).
 */
export function SstScreen() {
  const { t } = useT()
  const { can } = useSession()
  const { toast, node: toastNode } = useToast()
  const [error, setError] = useState<string | null>(null)
  const onError = useCallback((e: unknown) => setError(e instanceof Error ? e.message : t('sst.error')), [t])
  const onDone = useCallback((msg: string) => { setError(null); toast(msg) }, [toast])
  const p = { onError, onDone }

  const items: TabItem[] = []
  if (can('sst.incidents.view')) items.push({ id: 'dashboard', label: t('sst.tab_dashboard'), content: <DashboardTab {...p} /> })
  if (can('sst.incidents.view')) items.push({ id: 'incidents', label: t('sst.tab_incidents'), content: <IncidentsTab {...p} /> })
  if (can('sst.corrective_actions.view')) items.push({ id: 'actions', label: t('sst.tab_actions'), content: <ActionsTab {...p} /> })
  if (can('sst.risks.view')) items.push({ id: 'iperc', label: t('sst.tab_iperc'), content: <IpercTab {...p} /> })
  if (can('sst.inspections.view')) items.push({ id: 'inspections', label: t('sst.tab_inspections'), content: <InspectionsTab {...p} /> })
  if (can('sst.medical_exams.view_fitness')) items.push({ id: 'fitness', label: t('sst.tab_fitness'), content: <FitnessTab {...p} /> })
  if (can('sst.inspections.view')) items.push({ id: 'trainings', label: t('sst.tab_trainings'), content: <TrainingsTab {...p} /> })
  if (can('sst.committees.view')) items.push({ id: 'committee', label: t('sst.tab_committee'), content: <CommitteeTab {...p} /> })
  if (can('sst.elections.view')) items.push({ id: 'elections', label: t('sst.tab_elections'), content: <ElectionsTab {...p} /> })
  if (can('sst.records.export')) items.push({ id: 'records', label: t('sst.tab_records'), content: <RecordsTab {...p} /> })
  const [tab, setTab] = useState(items[0]?.id ?? 'dashboard')

  return (
    <>
      <PageHeader title={t('sst.title')} sub={t('sst.sub')} />
      <main className="main" id="contenido" tabIndex={-1}>
        {error && <Notice tone="error" onDismiss={() => setError(null)}>{error}</Notice>}
        {items.length > 0 ? <Tabs items={items} value={tab} onChange={setTab} label={t('sst.title')} /> : <EmptyState title={t('sst.empty_title')} text={t('sst.empty_text')} />}
        {toastNode}
      </main>
    </>
  )
}

/** Listado con su estado y los botones de las acciones que la API permite en ese estado. */
function useList(path: string, onError: (e: unknown) => void) {
  const [rows, setRows] = useState<Row[]>([])
  const load = useCallback(async () => {
    try { setRows((await api.get<{ data: Row[] }>(path)).data) } catch (e) { onError(e) }
  }, [path, onError])
  useEffect(() => { void load() }, [load])

  return { rows, load }
}

function List({ rows, columns, actions }: { rows: Row[]; columns: Column[]; actions?: (r: Row) => ReactNode }) {
  const { t } = useT()
  if (rows.length === 0) return <EmptyState title={t('sst.list_empty_title')} text={t('sst.list_empty_text')} />

  return (
    <table className="table">
      <thead><tr>{columns.map((c) => <th key={c.key}>{c.label}</th>)}{actions && <th />}</tr></thead>
      <tbody>
        {rows.map((r) => (
          <tr key={r.id}>
            {columns.map((c) => <td key={c.key}>{c.render ? c.render(r) : text(r[c.key])}</td>)}
            {actions && <td>{actions(r)}</td>}
          </tr>
        ))}
      </tbody>
    </table>
  )
}

function Status({ value, prefix }: { value: unknown; prefix: string }) {
  const { t } = useT()
  const v = text(value)

  return <StatusBadge tone={tone(v)}>{t(`sst.${prefix}_${v}`)}</StatusBadge>
}

/** Botones de acción: piden el motivo cuando la acción lo exige y envían el POST de la transición (regla 3). */
function ActionButtons({ row, base, actions, onDone, onError, reload }: { row: Row; base: string; actions: string[]; reload: () => Promise<void> } & Props) {
  const { t } = useT()
  const reasoned = ['dismiss', 'discard', 'reject_verification', 'cancel', 'annul']
  const run = async (a: string) => {
    let body: Record<string, unknown> = {}
    if (reasoned.includes(a)) {
      const reason = await askText(t('sst.reason_prompt'))
      if (!reason) return
      body = { reason }
    }
    try { await api.post(`${base}/${row.id}/${a.replace(/_/g, '-')}`, body); onDone(t('sst.done')); await reload() } catch (e) { onError(e) }
  }

  return <>{(row.allowed_actions ?? []).filter((a) => actions.includes(a)).map((a) => (
    <button key={a} type="button" className="btn btn-tertiary" onClick={() => void run(a)}>{t(`sst.action_${a}`)}</button>
  ))}</>
}

function DashboardTab({ onError }: Props) {
  const { t, locale } = useT()
  const [data, setData] = useState<Record<string, unknown> | null>(null)
  useEffect(() => { void (async () => { try { setData((await api.get<{ data: Record<string, unknown> }>('/sst/dashboard')).data) } catch (e) { onError(e) } })() }, [onError])
  if (!data) return null
  const ix = (data.indices ?? {}) as Record<string, unknown>
  const exp = (data.expirations ?? []) as Array<Record<string, unknown>>
  const kpi = (label: string, value: unknown) => <section className="card" style={{ padding: 16 }}><div className="sub2">{label}</div><strong>{value === null || value === undefined ? '—' : String(value)}</strong></section>

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))', gap: 12 }}>
        {kpi(t('sst.days_without_accidents'), data.days_without_accidents)}
        {kpi(t('sst.frequency_index'), ix.frequency_index)}
        {kpi(t('sst.severity_index'), ix.severity_index)}
        {kpi(t('sst.accident_index'), ix.accident_index)}
        {kpi(t('sst.pending_actions'), data.pending_actions)}
        {kpi(t('sst.overdue_actions'), data.overdue_actions)}
      </div>
      <p className="sub2">{text(ix.explanation)}</p>
      <h2>{t('sst.expirations')}</h2>
      {exp.length === 0 ? <p className="sub2">{t('sst.no_expirations')}</p> : (
        <table className="table">
          <thead><tr><th>{t('sst.col_type')}</th><th>{t('sst.col_label')}</th><th>{t('sst.col_due')}</th></tr></thead>
          <tbody>{exp.map((e) => (
            <tr key={`${text(e.type)}-${text(e.id)}`}><td>{t(`sst.exp_${text(e.type)}`)}</td><td>{text(e.label)}</td>
              <td><StatusBadge tone={e.overdue ? 'er' : 'wa'}>{formatDate(locale, text(e.due_on))}</StatusBadge></td></tr>
          ))}</tbody>
        </table>
      )}
    </div>
  )
}

function IncidentsTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const { rows, load } = useList('/sst/incidents', onError)
  const [form, setForm] = useState({ kind: 'incident', legal_entity_id: '', occurred_at: '', description: '' })
  const company = useEntityField(form.legal_entity_id, (id) => setForm((f) => ({ ...f, legal_entity_id: id })))
  const report = async () => {
    try {
      await api.post('/sst/incidents', { ...form, occurred_at: form.occurred_at ? new Date(form.occurred_at).toISOString() : '' })
      setForm({ ...form, description: '' }); onDone(t('sst.reported')); await load()
    } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {can('sst.incidents.create') && (
        <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
          <h2 style={{ width: '100%' }}>{t('sst.report_title')}</h2>
          <div><label className="form-label" htmlFor="sst-kind">{t('sst.kind')}</label>
            <select id="sst-kind" className="form-control" value={form.kind} onChange={(e) => setForm({ ...form, kind: e.target.value })}>
              {['work_accident', 'dangerous_incident', 'incident', 'occupational_disease'].map((k) => <option key={k} value={k}>{t(`sst.kind_${k}`)}</option>)}
            </select></div>
          <EntitySelect id="sst-entity" label={t('sst.entity')} choice={company} placeholder="—" />
          <div><label className="form-label" htmlFor="sst-when">{t('sst.occurred_at')}</label>
            <input id="sst-when" className="form-control" type="datetime-local" value={form.occurred_at} onChange={(e) => setForm({ ...form, occurred_at: e.target.value })} /></div>
          <div style={{ flex: 1, minWidth: 240 }}><label className="form-label" htmlFor="sst-desc">{t('sst.description')}</label>
            <input id="sst-desc" className="form-control" value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></div>
          <button type="button" className="btn btn-primary" onClick={() => void report()}>{t('sst.report')}</button>
        </section>
      )}
      <List rows={rows} columns={[
        { key: 'number', label: t('sst.col_number') },
        { key: 'occurred_at', label: t('sst.occurred_at'), render: (r) => formatDate(locale, text(r.occurred_at)) },
        { key: 'kind', label: t('sst.kind'), render: (r) => t(`sst.kind_${text(r.kind)}`) },
        { key: 'site_name', label: t('sst.col_site') },
        { key: 'status', label: t('sst.col_status'), render: (r) => <Status value={r.status} prefix="inc" /> },
      ]} actions={(r) => <ActionButtons row={r} base="/sst/incidents" actions={can('sst.incidents.update') ? ['dismiss'] : []} onError={onError} onDone={onDone} reload={load} />} />
    </div>
  )
}

function ActionsTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const { rows, load } = useList('/sst/corrective-actions', onError)
  const allowed = [...(can('sst.corrective_actions.complete') ? ['start', 'execute'] : []), ...(can('sst.corrective_actions.verify') ? ['verify', 'reject_verification'] : []), ...(can('sst.corrective_actions.update') ? ['discard'] : [])]

  return <List rows={rows} columns={[
    { key: 'description', label: t('sst.description') },
    { key: 'responsible_name', label: t('sst.col_responsible') },
    { key: 'due_on', label: t('sst.col_due'), render: (r) => formatDate(locale, text(r.due_on)) },
    { key: 'status', label: t('sst.col_status'), render: (r) => <Status value={r.status} prefix="act" /> },
  ]} actions={(r) => <ActionButtons row={r} base="/sst/corrective-actions" actions={allowed} onError={onError} onDone={onDone} reload={load} />} />
}

function IpercTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const { rows, load } = useList('/sst/risk-matrices', onError)

  return <List rows={rows} columns={[
    { key: 'title', label: t('sst.col_title') },
    { key: 'version', label: t('sst.col_version') },
    { key: 'items_count', label: t('sst.col_items') },
    { key: 'approved_on', label: t('sst.col_approved_on'), render: (r) => formatDate(locale, text(r.approved_on)) },
    { key: 'status', label: t('sst.col_status'), render: (r) => <Status value={r.status} prefix="mat" /> },
  ]} actions={(r) => <ActionButtons row={r} base="/sst/risk-matrices" actions={can('sst.risks.update') ? ['approve'] : []} onError={onError} onDone={onDone} reload={load} />} />
}

function InspectionsTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const { rows, load } = useList('/sst/inspections', onError)

  return <List rows={rows} columns={[
    { key: 'inspected_on', label: t('sst.col_date'), render: (r) => formatDate(locale, text(r.inspected_on)) },
    { key: 'kind', label: t('sst.kind'), render: (r) => t(`sst.insp_kind_${text(r.kind)}`) },
    { key: 'site_name', label: t('sst.col_site') },
    { key: 'findings_count', label: t('sst.col_findings') },
    { key: 'status', label: t('sst.col_status'), render: (r) => <Status value={r.status} prefix="insp" /> },
  ]} actions={(r) => <ActionButtons row={r} base="/sst/inspections" actions={can('sst.inspections.update') ? ['cancel'] : []} onError={onError} onDone={onDone} reload={load} />} />
}

function FitnessTab({ onError }: Props) {
  const { t, locale } = useT()
  const { rows } = useList('/sst/medical-fitness', onError)
  const [groups, setGroups] = useState<Array<Record<string, unknown>>>([])
  useEffect(() => { void (async () => { try { setGroups((await api.get<{ data: Array<Record<string, unknown>> }>('/sst/medical-fitness/expiring')).data) } catch (e) { onError(e) } })() }, [onError])

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <Notice tone="info">{t('sst.fitness_notice')}</Notice>
      <List rows={rows} columns={[
        { key: 'person_name', label: t('sst.col_person') },
        { key: 'kind', label: t('sst.kind'), render: (r) => t(`sst.exam_kind_${text(r.kind)}`) },
        { key: 'exam_on', label: t('sst.col_date'), render: (r) => formatDate(locale, text(r.exam_on)) },
        { key: 'aptitude', label: t('sst.col_aptitude'), render: (r) => (r.aptitude ? <Status value={r.aptitude} prefix="apt" /> : '') },
        { key: 'restrictions', label: t('sst.col_restrictions') },
        { key: 'next_exam_on', label: t('sst.col_next_exam'), render: (r) => formatDate(locale, text(r.next_exam_on)) },
      ]} />
      <h2>{t('sst.expiring')}</h2>
      {groups.length === 0 ? <p className="sub2">{t('sst.no_expirations')}</p> : groups.map((g) => (
        <section key={text(g.site_id) || '-'} className="card" style={{ padding: 16 }}>
          <h3>{text(g.site_name) || t('sst.no_site')} · {text(g.count)}</h3>
          <ul>{((g.exams ?? []) as Array<Record<string, unknown>>).map((x) => <li key={text(x.id)}>{text(x.person_name)} · {formatDate(locale, text(x.next_exam_on))}</li>)}</ul>
        </section>
      ))}
    </div>
  )
}

function TrainingsTab({ onError }: Props) {
  const { t, locale } = useT()
  const { rows } = useList('/sst/trainings', onError)
  const { rows: gaps } = useList('/sst/training-gaps', onError)

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <List rows={rows} columns={[
        { key: 'topic', label: t('sst.col_topic') },
        { key: 'planned_on', label: t('sst.col_date'), render: (r) => formatDate(locale, text(r.held_on ?? r.planned_on)) },
        { key: 'mandatory', label: t('sst.col_mandatory'), render: (r) => (r.mandatory ? t('sst.yes') : t('sst.no')) },
        { key: 'attended_count', label: t('sst.col_attended') },
        { key: 'status', label: t('sst.col_status'), render: (r) => <Status value={r.status} prefix="trn" /> },
      ]} />
      <h2>{t('sst.gaps_title')}</h2>
      <List rows={gaps.map((g, i) => ({ ...g, id: `${text(g.employment_id)}-${text(g.training_id)}-${i}` }))} columns={[
        { key: 'person_name', label: t('sst.col_person') },
        { key: 'topic', label: t('sst.col_topic') },
        { key: 'manager_name', label: t('sst.col_manager') },
      ]} />
    </div>
  )
}

function CommitteeTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const selectedCompany = useOptionalCompany()?.selectedId ?? null
  const { rows } = useList('/sst/committees', onError)
  const { rows: meetings, load } = useList('/sst/committee-meetings', onError)
  const [req, setReq] = useState<Record<string, unknown> | null>(null)
  useEffect(() => { void (async () => {
    try {
      const list = (await api.get<{ data: Row[] }>('/legal-entities?per_page=100')).data
      const entity = list.find((e) => e.id === selectedCompany) ?? list[0]
      if (entity) setReq((await api.get<{ data: Record<string, unknown> }>(`/sst/committee-requirement?legal_entity_id=${entity.id}`)).data)
    } catch (e) { setReq(null); notifyLoadError(e) }
  })() }, [selectedCompany])
  const meetingActions = ['call', 'record_session', 'record_no_quorum', 'draft_minutes', 'sign_minutes', 'cancel'].filter((a) => can(`sst.committee_meetings.${a}`))
    .filter((a) => a === 'call' || a === 'sign_minutes' || a === 'cancel')

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      {req && <Notice tone={req.matches_current === false ? 'warn' : 'info'}>{text(req.explanation)}</Notice>}
      <List rows={rows} columns={[
        { key: 'kind', label: t('sst.kind'), render: (r) => t(`sst.body_${text(r.kind)}`) },
        { key: 'term_start', label: t('sst.col_term'), render: (r) => `${formatDate(locale, text(r.term_start))} – ${formatDate(locale, text(r.term_end))}` },
        { key: 'members_count', label: t('sst.col_members') },
        { key: 'parity_ok', label: t('sst.col_parity'), render: (r) => (r.parity_ok ? t('sst.yes') : t('sst.no')) },
        { key: 'status', label: t('sst.col_status'), render: (r) => <Status value={r.status} prefix="com" /> },
      ]} />
      <h2>{t('sst.meetings')}</h2>
      <List rows={meetings} columns={[
        { key: 'held_on', label: t('sst.col_date'), render: (r) => formatDate(locale, text(r.held_on)) },
        { key: 'kind', label: t('sst.kind'), render: (r) => t(`sst.meet_kind_${text(r.kind)}`) },
        { key: 'quorum_present', label: t('sst.col_quorum'), render: (r) => (r.quorum_required ? `${text(r.quorum_present)} / ${text(r.quorum_required)}` : '') },
        { key: 'status', label: t('sst.col_status'), render: (r) => <Status value={r.status} prefix="meet" /> },
      ]} actions={(r) => <ActionButtons row={r} base="/sst/committee-meetings" actions={meetingActions} onError={onError} onDone={onDone} reload={load} />} />
    </div>
  )
}

function ElectionsTab({ onError, onDone }: Props) {
  const { t, locale } = useT()
  const { can } = useSession()
  const { rows, load } = useList('/sst/elections', onError)
  const simple = ['communicate', 'open_nominations', 'publish_candidates', 'open_voting', 'count', 'proclaim', 'annul'].filter((a) => can(`sst.elections.${a}`))

  return <List rows={rows} columns={[
    { key: 'body_kind', label: t('sst.kind'), render: (r) => t(`sst.body_${text(r.body_kind)}`) },
    { key: 'election_date', label: t('sst.col_date'), render: (r) => formatDate(locale, text(r.election_date)) },
    { key: 'worker_seats', label: t('sst.col_seats') },
    { key: 'votes_cast', label: t('sst.col_votes') },
    { key: 'status', label: t('sst.col_status'), render: (r) => <Status value={r.status} prefix="ele" /> },
  ]} actions={(r) => <ActionButtons row={r} base="/sst/elections" actions={simple} onError={onError} onDone={onDone} reload={load} />} />
}

function RecordsTab({ onError }: Props) {
  const { t } = useT()
  const { rows } = useList('/sst/records', onError)
  const [from, setFrom] = useState(`${localToday().slice(0, 4)}-01-01`)
  const [to, setTo] = useState(localToday())
  const [format, setFormat] = useState('full')
  const download = async (code: string) => {
    try {
      const { blob, filename } = await api.download(`/sst/records/download?code=${code}&from=${from}&to=${to}&format=${format}`)
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a'); a.href = url; a.download = filename; a.click(); URL.revokeObjectURL(url)
    } catch (e) { onError(e) }
  }

  return (
    <div style={{ display: 'grid', gap: 16 }}>
      <section className="card" style={{ padding: 16, display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'end' }}>
        <div><label className="form-label" htmlFor="sst-from">{t('sst.from')}</label><input id="sst-from" className="form-control" type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></div>
        <div><label className="form-label" htmlFor="sst-to">{t('sst.to')}</label><input id="sst-to" className="form-control" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></div>
        <div><label className="form-label" htmlFor="sst-format">{t('sst.format')}</label>
          <select id="sst-format" className="form-control" value={format} onChange={(e) => setFormat(e.target.value)}>
            <option value="full">{t('sst.format_full')}</option><option value="simplified">{t('sst.format_simplified')}</option>
          </select></div>
      </section>
      <List rows={rows.map((r) => ({ ...r, id: text(r.code) }))} columns={[
        { key: 'name', label: t('sst.col_record') },
        { key: 'retention_years', label: t('sst.col_retention'), render: (r) => (r.retention_years ? t('sst.years', { n: text(r.retention_years) }) : t('sst.pending_validation')) },
      ]} actions={(r) => <button type="button" className="btn btn-tertiary" onClick={() => void download(r.id)}>{t('sst.download')}</button>} />
    </div>
  )
}
