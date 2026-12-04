'use client'

import { useCallback, useEffect, useState, type FormEvent, type ReactNode } from 'react'
import { formErrors } from '@/lib/errors'
import { formatDate, formatDateTime } from '@/lib/format'
import { useT } from '@/lib/useT'
import { Icon } from '@/ui/components/Icon'
import { Notice } from '@/ui/components/Notice'
import { PageHeader } from '@/ui/components/PageHeader'
import { SidePanel } from '@/ui/components/SidePanel'
import { EmptyState, ErrorState } from '@/ui/components/States'
import { StatusBadge, type StatusTone } from '@/ui/components/Status'
import { useConsole, useConsoleTabs } from './ConsoleShell'
import { consoleApi } from './consoleApi'

type Row = Record<string, unknown> & { id: string }
type Page = { data: Row[] }
type Section = 'summary' | 'leads' | 'demos' | 'waitlist' | 'complaints' | 'comments' | 'proof' | 'popups' | 'chatbot' | 'settings'

/** Secciones y el permiso con que se ven (el servidor también lo valida). */
const SECTIONS: { key: Section; perm: string }[] = [
  { key: 'summary', perm: 'platform.web_leads.view' },
  { key: 'leads', perm: 'platform.web_leads.view' },
  { key: 'demos', perm: 'platform.web_demo_bookings.view' },
  { key: 'waitlist', perm: 'platform.web_leads.view' },
  { key: 'complaints', perm: 'platform.web_complaints.view' },
  { key: 'comments', perm: 'platform.web_settings.view' },
  { key: 'proof', perm: 'platform.web_settings.view' },
  { key: 'popups', perm: 'platform.web_settings.view' },
  { key: 'chatbot', perm: 'platform.web_settings.view' },
  { key: 'settings', perm: 'platform.web_settings.view' },
]

const TONE: Record<string, StatusTone> = {
  new: 'in', contacted: 'wa', qualified: 'wa', converted: 'ok', discarded: 'gr',
  received: 'in', in_review: 'wa', answered: 'ok', closed: 'gr',
  pending: 'wa', approved: 'ok', rejected: 'gr', draft: 'gr', published: 'ok', archived: 'gr',
  active: 'ok', paused: 'wa', scheduled: 'in', rescheduled: 'in', cancelled: 'gr', done: 'ok', no_show: 'er',
  none: 'gr', sales: 'in', whatsapp: 'in', lead: 'wa',
}

const s = (v: unknown): string => (v === null || v === undefined ? '' : String(v))

/**
 * WEB-13 · Consola → Sitio web: resumen del embudo, leads con responsable e historial, demos, lista de espera,
 * libro de reclamaciones, comentarios por moderar, prueba social con permiso del cliente, popups, chatbot y
 * ajustes de cookies y medición. Cada acción queda en la auditoría de la consola.
 */
export function ConsoleWebSite() {
  const { t } = useT()
  const me = useConsole()
  const tabs = useConsoleTabs()
  const can = (p: string) => me.permissions.includes(p)
  const visible = SECTIONS.filter((x) => can(x.perm))
  const [section, setSection] = useState<Section>(visible[0]?.key ?? 'summary')

  return (
    <>
      <PageHeader title={t('console.web.title')} sub={t('console.web.sub')} tabs={tabs} />
      <main className="main" id="contenido" tabIndex={-1}>
        <div className="seg mb-3" role="tablist" aria-label={t('console.web.title')}>
          {visible.map((x) => (
            <button key={x.key} type="button" role="tab" aria-selected={section === x.key} className={section === x.key ? 'on' : undefined} onClick={() => setSection(x.key)}>
              {t(`console.web.section.${x.key}`)}
            </button>
          ))}
        </div>
        {section === 'summary' && <Summary />}
        {section === 'leads' && <Leads can={can} meId={me.user.id} />}
        {section === 'demos' && <SimpleList path="/web-demo-bookings" columns={['starts_at', 'full_name', 'company_name', 'channel', 'status']} />}
        {section === 'waitlist' && <SimpleList path="/web-waitlist" columns={['module_name', 'waiting', 'notified']} />}
        {section === 'complaints' && <Complaints can={can} />}
        {section === 'comments' && <Comments can={can('platform.web_settings.update')} />}
        {section === 'proof' && <Proof can={can('platform.web_settings.update')} />}
        {section === 'popups' && <Popups can={can('platform.web_settings.update')} />}
        {section === 'chatbot' && <Chatbot can={can('platform.web_settings.update')} />}
        {section === 'settings' && <Settings can={can('platform.web_settings.update')} />}
      </main>
    </>
  )
}

/** Carga una lista y la recarga después de cada acción. */
function useList(path: string): { rows: Row[] | null; failed: boolean; reload: () => void } {
  const [rows, setRows] = useState<Row[] | null>(null)
  const [failed, setFailed] = useState(false)
  const reload = useCallback(() => {
    setFailed(false)
    consoleApi.get<Page>(path).then((r) => setRows(r.data)).catch(() => setFailed(true))
  }, [path])
  useEffect(reload, [reload])
  return { rows, failed, reload }
}

function Loading({ rows, failed, reload, children }: { rows: Row[] | null; failed: boolean; reload: () => void; children: ReactNode }) {
  const { t } = useT()
  if (failed) return <ErrorState text={t('console.load_error')} retryLabel={t('common.retry')} onRetry={reload} />
  if (!rows) return <span className="esq" style={{ width: 320 }} />
  if (rows.length === 0) return <EmptyState title={t('console.web.empty_title')} text={t('console.web.empty')} />
  return <>{children}</>
}

function Badge({ value }: { value: string }) {
  const { t } = useT()
  return <StatusBadge tone={TONE[value] ?? 'gr'}>{t(`console.web.status.${value}`)}</StatusBadge>
}

function Cell({ col, value }: { col: string; value: unknown }) {
  const { locale } = useT()
  if (col === 'status' || col === 'handoff') return <Badge value={s(value)} />
  if (col.endsWith('_at')) return <>{formatDateTime(locale, s(value))}</>
  if (col.endsWith('_on')) return <>{formatDate(locale, s(value))}</>
  return <>{s(value)}</>
}

function Table({ columns, rows, actions }: { columns: string[]; rows: Row[]; actions?: (r: Row) => ReactNode }) {
  const { t } = useT()
  return (
    <section className="card">
      <div className="tabla-wrap">
        <table className="table">
          <thead>
            <tr>
              {columns.map((c) => <th key={c} scope="col">{t(`console.web.col.${c}`)}</th>)}
              {actions && <th scope="col"><span className="vh">{t('console.module_action')}</span></th>}
            </tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id ?? s(r.module_code)}>
                {columns.map((c) => <td key={c}><Cell col={c} value={r[c]} /></td>)}
                {actions && <td className="text-end nowrap">{actions(r)}</td>}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  )
}

function SimpleList({ path, columns }: { path: string; columns: string[] }) {
  const list = useList(path)
  const rows = (list.rows ?? []).map((r, i) => ({ ...r, id: s(r.id) || s(r.module_code) || String(i) }))
  return <Loading {...list}><Table columns={columns} rows={rows} /></Loading>
}

/** Ejecuta una acción y devuelve el mensaje de error, si lo hay. */
function useAction(onDone: () => void) {
  const { t } = useT()
  const [error, setError] = useState<string | null>(null)
  const run = async (fn: () => Promise<unknown>) => {
    setError(null)
    try {
      await fn()
      onDone()
      return true
    } catch (err) {
      setError(formErrors(err, t).general ?? t('console.load_error'))
      return false
    }
  }
  return { error, setError, run }
}

function Summary() {
  const { t } = useT()
  const [data, setData] = useState<Record<string, Record<string, unknown>> | null>(null)
  const [failed, setFailed] = useState(false)
  useEffect(() => { consoleApi.get<{ data: Record<string, Record<string, unknown>> }>('/web-metrics').then((r) => setData(r.data)).catch(() => setFailed(true)) }, [])
  if (failed) return <ErrorState text={t('console.load_error')} retryLabel={t('common.retry')} onRetry={() => setFailed(false)} />
  if (!data) return <span className="esq" style={{ width: 320 }} />
  const n = (group: string, key: string) => Number((data[group] as Record<string, unknown> | undefined)?.[key] ?? 0)
  const items: [string, number][] = [
    ['leads', n('leads', 'total')], ['signups_started', n('signups', 'started')], ['signups_completed', n('signups', 'completed')],
    ['demos', n('demos', 'total')], ['waitlist', n('waitlist', 'waiting')], ['newsletter', n('newsletter', 'confirmed')],
    ['chats', n('chatbot', 'sessions')], ['complaints_open', n('complaints', 'open')], ['complaints_overdue', n('complaints', 'overdue')],
  ]
  return (
    <section className="card">
      <div className="card-body">
        <p className="small text-secondary">{t('console.web.summary_range', { from: s(data.from), to: s(data.to) })}</p>
        <dl className="hc-kpis">
          {items.map(([k, v]) => <div key={k} className="hc-kpi"><dt>{t(`console.web.kpi.${k}`)}</dt><dd>{v}</dd></div>)}
        </dl>
        <p className="small text-secondary">{t('console.web.visits_note')}</p>
      </div>
    </section>
  )
}

function Leads({ can, meId }: { can: (p: string) => boolean; meId: string }) {
  const { t } = useT()
  const [status, setStatus] = useState('')
  const list = useList(`/web-leads?per_page=100${status ? `&filter[status]=${status}` : ''}`)
  const [open, setOpen] = useState<Row | null>(null)
  return (
    <>
      <div className="mb-3">
        <label className="form-label" htmlFor="wl-status">{t('console.web.col.status')}</label>{' '}
        <select id="wl-status" className="form-select" style={{ maxWidth: 240 }} value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">{t('console.web.all')}</option>
          {['new', 'contacted', 'qualified', 'converted', 'discarded'].map((v) => <option key={v} value={v}>{t(`console.web.status.${v}`)}</option>)}
        </select>
      </div>
      <Loading {...list}>
        <Table columns={['created_at', 'full_name', 'company_name', 'email', 'kind_label', 'source_page', 'status']}
          rows={(list.rows ?? []).map((r) => ({ ...r, kind_label: t(`console.web.kind.${s(r.kind)}`) }))}
          actions={(r) => <button type="button" className="btn btn-sec btn-sm" onClick={() => setOpen(r)}>{t('console.web.open')}</button>} />
      </Loading>
      {open && <LeadPanel id={open.id} can={can} meId={meId} onClose={() => { setOpen(null); list.reload() }} />}
    </>
  )
}

function LeadPanel({ id, can, meId, onClose }: { id: string; can: (p: string) => boolean; meId: string; onClose: () => void }) {
  const { t, locale } = useT()
  const [lead, setLead] = useState<Row | null>(null)
  const [events, setEvents] = useState<Row[]>([])
  const [note, setNote] = useState('')
  const [notes, setNotes] = useState('')
  const load = useCallback(() => {
    consoleApi.get<{ data: Row }>(`/web-leads/${id}`).then((r) => { setLead(r.data); setNotes(s(r.data.notes)) }).catch(() => undefined)
    consoleApi.get<{ data: Row[] }>(`/web-leads/${id}/events`).then((r) => setEvents(r.data)).catch(() => undefined)
  }, [id])
  useEffect(load, [load])
  const { error, run } = useAction(() => { setNote(''); load() })
  const actPerm: Record<string, string> = { convert: 'platform.web_leads.convert', discard: 'platform.web_leads.discard' }
  const actions = ((lead?.allowed_actions as string[] | undefined) ?? []).filter((a) => can(actPerm[a] ?? 'platform.web_leads.update'))

  return (
    <SidePanel title={s(lead?.full_name) || s(lead?.email)} onClose={onClose} closeLabel={t('ui.close')} wide>
      {error && <Notice tone="error">{error}</Notice>}
      {lead && (
        <>
          <dl className="dl-grid">
            {['email', 'phone', 'company_name', 'ruc', 'employees_range', 'source_page', 'consent_purpose', 'message'].filter((k) => s(lead[k]) !== '').map((k) => (
              <div key={k}><dt>{t(`console.web.col.${k}`)}</dt><dd>{s(lead[k])}</dd></div>
            ))}
            <div><dt>{t('console.web.col.status')}</dt><dd><Badge value={s(lead.status)} /></dd></div>
            <div><dt>{t('console.web.col.assigned_name')}</dt><dd>{s(lead.assigned_name) || t('console.web.unassigned')}</dd></div>
          </dl>
          {can('platform.web_leads.assign') && (
            <p>
              <button type="button" className="btn btn-sec btn-sm" onClick={() => void run(() => consoleApi.post(`/web-leads/${id}/assign`, { platform_user_id: meId, note: note || null }))}>{t('console.web.assign_me')}</button>{' '}
              {s(lead.assigned_platform_user_id) !== '' && <button type="button" className="btn btn-sec btn-sm" onClick={() => void run(() => consoleApi.post(`/web-leads/${id}/assign`, { platform_user_id: null, note: note || null }))}>{t('console.web.unassign')}</button>}
            </p>
          )}
          {actions.length > 0 && (
            <div className="mb-3">
              <label className="form-label" htmlFor="wl-note">{t('console.web.note')}</label>
              <input id="wl-note" className="form-control mb-2" value={note} maxLength={2000} onChange={(e) => setNote(e.target.value)} />
              {actions.map((a) => <button key={a} type="button" className="btn btn-sec btn-sm me-2" onClick={() => void run(() => consoleApi.post(`/web-leads/${id}/${a}`, { note: note || null }))}>{t(`console.web.lead_action.${a}`)}</button>)}
            </div>
          )}
          {can('platform.web_leads.update') && (
            <form className="mb-3" onSubmit={(e) => { e.preventDefault(); void run(() => consoleApi.request(`/web-leads/${id}`, 'PATCH', { notes: notes || null })) }}>
              <label className="form-label" htmlFor="wl-notes">{t('console.web.notes')}</label>
              <textarea id="wl-notes" className="form-control mb-2" rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} />
              <button type="submit" className="btn btn-sec btn-sm">{t('console.save')}</button>
            </form>
          )}
          <h3 className="panel-sec">{t('console.web.history')}</h3>
          <ul className="hc-lista">
            {events.map((e) => (
              <li key={e.id}>
                <b>{t(`console.web.event.${s(e.action)}`)}</b>{e.to_status ? <> {'→'} {t(`console.web.status.${s(e.to_status)}`)}</> : null}
                {e.assigned_name ? <> {'·'} {s(e.assigned_name)}</> : null}
                <span className="sub2">{[s(e.actor_name), formatDateTime(locale, s(e.occurred_at)), s(e.note)].filter(Boolean).join(' · ')}</span>
              </li>
            ))}
          </ul>
        </>
      )}
    </SidePanel>
  )
}

function Complaints({ can }: { can: (p: string) => boolean }) {
  const { t } = useT()
  const list = useList('/web-complaints?per_page=100')
  const [open, setOpen] = useState<Row | null>(null)
  const rows = (list.rows ?? []).map((r) => ({ ...r, kind_label: t(`console.web.complaint_kind.${s(r.kind)}`), due: r.overdue ? t('console.web.overdue', { date: s(r.due_on) }) : s(r.due_on) }))
  return (
    <>
      <p className="small text-secondary">{t('console.web.complaints_note')}</p>
      <Loading {...list}>
        <Table columns={['code', 'created_at', 'kind_label', 'consumer_name', 'due', 'status']} rows={rows}
          actions={(r) => <button type="button" className="btn btn-sec btn-sm" onClick={() => setOpen(r)}>{t('console.web.open')}</button>} />
      </Loading>
      {open && <ComplaintPanel id={open.id} can={can} onClose={() => { setOpen(null); list.reload() }} />}
    </>
  )
}

function ComplaintPanel({ id, can, onClose }: { id: string; can: (p: string) => boolean; onClose: () => void }) {
  const { t } = useT()
  const [row, setRow] = useState<Row | null>(null)
  const [answer, setAnswer] = useState('')
  const load = useCallback(() => { consoleApi.get<{ data: Row }>(`/web-complaints/${id}`).then((r) => setRow(r.data)).catch(() => undefined) }, [id])
  useEffect(load, [load])
  const { error, run } = useAction(load)
  const allowed = (row?.allowed_actions as string[] | undefined) ?? []
  const amount = row?.claimed_amount as { amount: string; currency: string } | undefined
  return (
    <SidePanel title={s(row?.code)} onClose={onClose} closeLabel={t('ui.close')} wide>
      {error && <Notice tone="error">{error}</Notice>}
      {row && (
        <>
          <dl className="dl-grid">
            <div><dt>{t('console.web.col.status')}</dt><dd><Badge value={s(row.status)} /></dd></div>
            <div><dt>{t('console.web.col.due')}</dt><dd>{s(row.due_on) || t('console.web.due_pending')}</dd></div>
            {['consumer_name', 'consumer_doc', 'consumer_email', 'consumer_phone', 'consumer_address', 'guardian_name', 'good_description', 'detail', 'request', 'answer'].filter((k) => s(row[k]) !== '').map((k) => (
              <div key={k}><dt>{t(`console.web.col.${k}`)}</dt><dd style={{ whiteSpace: 'pre-wrap' }}>{s(row[k])}</dd></div>
            ))}
            {amount && <div><dt>{t('console.web.col.claimed_amount')}</dt><dd>{[amount.currency, amount.amount].join(' ')}</dd></div>}
          </dl>
          {can('platform.web_complaints.answer') && allowed.includes('review') && (
            <button type="button" className="btn btn-sec btn-sm mb-3" onClick={() => void run(() => consoleApi.post(`/web-complaints/${id}/review`, {}))}>{t('console.web.complaint_action.review')}</button>
          )}
          {can('platform.web_complaints.answer') && allowed.includes('answer') && (
            <form onSubmit={(e) => { e.preventDefault(); void run(() => consoleApi.post(`/web-complaints/${id}/answer`, { answer })) }}>
              <label className="form-label" htmlFor="wc-answer">{t('console.web.col.answer')}</label>
              <textarea id="wc-answer" className="form-control mb-2" rows={5} value={answer} onChange={(e) => setAnswer(e.target.value)} />
              <p className="small text-secondary">{t('console.web.answer_help')}</p>
              <button type="submit" className="btn btn-primary btn-sm">{t('console.web.complaint_action.answer')}</button>
            </form>
          )}
          {can('platform.web_complaints.close') && allowed.includes('close') && (
            <button type="button" className="btn btn-sec btn-sm" onClick={() => void run(() => consoleApi.post(`/web-complaints/${id}/close`, {}))}>{t('console.web.complaint_action.close')}</button>
          )}
        </>
      )}
    </SidePanel>
  )
}

function Comments({ can }: { can: boolean }) {
  const { t } = useT()
  const [status, setStatus] = useState('pending')
  const list = useList(`/web-comments?per_page=100&filter[status]=${status}`)
  const { error, run } = useAction(list.reload)
  return (
    <>
      {error && <Notice tone="error">{error}</Notice>}
      <div className="seg mb-3" role="tablist" aria-label={t('console.web.section.comments')}>
        {['pending', 'approved', 'rejected'].map((v) => <button key={v} type="button" role="tab" aria-selected={status === v} className={status === v ? 'on' : undefined} onClick={() => setStatus(v)}>{t(`console.web.status.${v}`)}</button>)}
      </div>
      <Loading {...list}>
        <Table columns={['created_at', 'article_slug', 'author_name', 'author_email', 'body', 'status']} rows={list.rows ?? []}
          actions={can ? (r) => ((r.allowed_actions as string[]) ?? []).map((a) => (
            <button key={a} type="button" className="btn btn-sec btn-sm ms-1" onClick={() => void run(() => consoleApi.post(`/web-comments/${r.id}/${a}`, {}))}>{t(`console.web.comment_action.${a}`)}</button>
          )) : undefined} />
      </Loading>
    </>
  )
}

function Proof({ can }: { can: boolean }) {
  const { t } = useT()
  const list = useList('/web-testimonials')
  const { error, run } = useAction(list.reload)
  const [editing, setEditing] = useState<Row | 'new' | null>(null)
  const [permissionOf, setPermissionOf] = useState<Row | null>(null)
  return (
    <>
      <p className="small text-secondary">{t('console.web.proof_note')}</p>
      {can && <p><button type="button" className="btn btn-primary btn-sm" onClick={() => setEditing('new')}><Icon name="plus" /> {t('console.web.proof_new')}</button></p>}
      {error && <Notice tone="error">{error}</Notice>}
      <Loading {...list}>
        <Table columns={['kind_label', 'client_name', 'summary', 'permission', 'status']}
          rows={(list.rows ?? []).map((r) => ({ ...r, kind_label: t(`console.web.proof_kind.${s(r.kind)}`), summary: s(r.quote) || s(r.figure_value) || s(r.logo_url), permission: r.permission_confirmed ? t('console.web.permission_yes') : t('console.web.permission_no') }))}
          actions={can ? (r) => (
            <>
              {s(r.status) !== 'archived' && <button type="button" className="btn btn-sec btn-sm ms-1" onClick={() => setEditing(r)}>{t('console.edit')}</button>}
              {!r.permission_confirmed && s(r.status) !== 'archived' && <button type="button" className="btn btn-sec btn-sm ms-1" onClick={() => setPermissionOf(r)}>{t('console.web.confirm_permission')}</button>}
              {((r.allowed_actions as string[]) ?? []).map((a) => <button key={a} type="button" className="btn btn-sec btn-sm ms-1" onClick={() => void run(() => consoleApi.post(`/web-testimonials/${r.id}/${a}`, {}))}>{t(`console.web.proof_action.${a}`)}</button>)}
            </>
          ) : undefined} />
      </Loading>
      {editing && <ProofEditor row={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onDone={() => { setEditing(null); list.reload() }} />}
      {permissionOf && <PermissionPanel row={permissionOf} onClose={() => setPermissionOf(null)} onDone={() => { setPermissionOf(null); list.reload() }} />}
    </>
  )
}

function Field({ id, label, value, onChange, error, area }: { id: string; label: string; value: string; onChange: (v: string) => void; error?: string; area?: boolean }) {
  return (
    <div className="mb-3">
      <label className="form-label" htmlFor={id}>{label}</label>
      {area
        ? <textarea id={id} className={`form-control${error ? ' is-invalid' : ''}`} rows={3} value={value} onChange={(e) => onChange(e.target.value)} />
        : <input id={id} className={`form-control${error ? ' is-invalid' : ''}`} value={value} onChange={(e) => onChange(e.target.value)} />}
      {error && <div className="invalid-feedback" role="alert">{error}</div>}
    </div>
  )
}

function ProofEditor({ row, onClose, onDone }: { row: Row | null; onClose: () => void; onDone: () => void }) {
  const { t } = useT()
  const keys = ['client_name', 'quote', 'author_name', 'author_role', 'logo_url', 'figure_value', 'figure_label'] as const
  const [kind, setKind] = useState(s(row?.kind) || 'testimonial')
  const [form, setForm] = useState<Record<string, string>>(Object.fromEntries(keys.map((k) => [k, s(row?.[k])])))
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [general, setGeneral] = useState<string | null>(null)
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const body = { kind, ...Object.fromEntries(keys.map((k) => [k, form[k] === '' ? null : form[k]])) }
    try {
      if (row) await consoleApi.request(`/web-testimonials/${row.id}`, 'PATCH', body)
      else await consoleApi.post('/web-testimonials', body)
      onDone()
    } catch (err) {
      const r = formErrors(err, t)
      setErrors(r.fields)
      setGeneral(r.general)
    }
  }
  const shown: Record<string, (typeof keys)[number][]> = { testimonial: ['client_name', 'quote', 'author_name', 'author_role'], logo: ['client_name', 'logo_url'], figure: ['client_name', 'figure_value', 'figure_label'] }
  return (
    <SidePanel title={row ? t('console.edit') : t('console.web.proof_new')} onClose={onClose} closeLabel={t('ui.close')}
      footer={<><button type="button" className="btn btn-sec" onClick={onClose}>{t('console.cancel')}</button><button type="submit" form="wp-form" className="btn btn-primary">{t('console.save')}</button></>}>
      <form id="wp-form" onSubmit={submit} noValidate>
        {general && <Notice tone="error">{general}</Notice>}
        {row && Boolean(row.permission_confirmed) && <Notice tone="info">{t('console.web.proof_edit_note')}</Notice>}
        <div className="mb-3">
          <label className="form-label" htmlFor="wp-kind">{t('console.web.col.kind_label')}</label>
          <select id="wp-kind" className="form-select" value={kind} onChange={(e) => setKind(e.target.value)}>
            {['testimonial', 'logo', 'figure'].map((k) => <option key={k} value={k}>{t(`console.web.proof_kind.${k}`)}</option>)}
          </select>
        </div>
        {(shown[kind] ?? []).map((k) => <Field key={k} id={`wp-${k}`} label={t(`console.web.col.${k}`)} value={form[k] ?? ''} area={k === 'quote'} error={errors[k]} onChange={(v) => setForm((f) => ({ ...f, [k]: v }))} />)}
      </form>
    </SidePanel>
  )
}

function PermissionPanel({ row, onClose, onDone }: { row: Row; onClose: () => void; onDone: () => void }) {
  const { t } = useT()
  const [note, setNote] = useState('')
  const [error, setError] = useState<string | null>(null)
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    try {
      await consoleApi.post(`/web-testimonials/${row.id}/confirm-permission`, { permission_note: note })
      onDone()
    } catch (err) {
      const r = formErrors(err, t)
      setError(r.fields.permission_note ?? r.general)
    }
  }
  return (
    <SidePanel title={t('console.web.confirm_permission')} onClose={onClose} closeLabel={t('ui.close')}
      footer={<><button type="button" className="btn btn-sec" onClick={onClose}>{t('console.cancel')}</button><button type="submit" form="wpp-form" className="btn btn-primary">{t('console.web.confirm_permission')}</button></>}>
      <form id="wpp-form" onSubmit={submit} noValidate>
        <p className="small text-secondary">{t('console.web.permission_help', { client: s(row.client_name) })}</p>
        <Field id="wpp-note" label={t('console.web.permission_note')} value={note} area error={error ?? undefined} onChange={setNote} />
      </form>
    </SidePanel>
  )
}

function Popups({ can }: { can: boolean }) {
  const { t } = useT()
  const list = useList('/web-popups')
  const { error, run } = useAction(list.reload)
  const [editing, setEditing] = useState<Row | 'new' | null>(null)
  return (
    <>
      <p className="small text-secondary">{t('console.web.popups_note')}</p>
      {can && <p><button type="button" className="btn btn-primary btn-sm" onClick={() => setEditing('new')}><Icon name="plus" /> {t('console.web.popup_new')}</button></p>}
      {error && <Notice tone="error">{error}</Notice>}
      <Loading {...list}>
        <Table columns={['name', 'trigger_label', 'pages_label', 'device_label', 'frequency_days', 'status']}
          rows={(list.rows ?? []).map((r) => ({
            ...r, trigger_label: t(`console.web.trigger.${s(r.trigger)}`, { n: s(r.trigger_value) }), device_label: t(`console.web.device.${s(r.device)}`),
            pages_label: ((r.pages as string[]) ?? []).join(', ') || t('console.web.all_pages'),
          }))}
          actions={can ? (r) => (
            <>
              {s(r.status) !== 'archived' && <button type="button" className="btn btn-sec btn-sm ms-1" onClick={() => setEditing(r)}>{t('console.edit')}</button>}
              {((r.allowed_actions as string[]) ?? []).map((a) => <button key={a} type="button" className="btn btn-sec btn-sm ms-1" onClick={() => void run(() => consoleApi.post(`/web-popups/${r.id}/${a}`, {}))}>{t(`console.web.popup_action.${a}`)}</button>)}
            </>
          ) : undefined} />
      </Loading>
      {editing && <PopupEditor row={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onDone={() => { setEditing(null); list.reload() }} />}
    </>
  )
}

function PopupEditor({ row, onClose, onDone }: { row: Row | null; onClose: () => void; onDone: () => void }) {
  const { t } = useT()
  const [form, setForm] = useState({
    name: s(row?.name), trigger: s(row?.trigger) || 'time', trigger_value: s(row?.trigger_value ?? 10), device: s(row?.device) || 'all',
    frequency_days: s(row?.frequency_days ?? 7), locale: s(row?.locale), title: s(row?.title), body: s(row?.body), cta_label: s(row?.cta_label), cta_href: s(row?.cta_href),
    pages: ((row?.pages as string[]) ?? []).join(', '), excluded_pages: ((row?.excluded_pages as string[]) ?? []).join(', '),
  })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [general, setGeneral] = useState<string | null>(null)
  const set = (k: keyof typeof form) => (v: string) => setForm((f) => ({ ...f, [k]: v }))
  const split = (v: string) => v.split(',').map((x) => x.trim()).filter(Boolean)
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const body = {
      ...form, trigger_value: Number(form.trigger_value || 0), frequency_days: Number(form.frequency_days || 0), locale: form.locale || null,
      cta_label: form.cta_label || null, cta_href: form.cta_href || null, pages: split(form.pages), excluded_pages: split(form.excluded_pages),
    }
    try {
      if (row) await consoleApi.request(`/web-popups/${row.id}`, 'PATCH', body)
      else await consoleApi.post('/web-popups', body)
      onDone()
    } catch (err) {
      const r = formErrors(err, t)
      setErrors(r.fields)
      setGeneral(r.general)
    }
  }
  return (
    <SidePanel title={row ? t('console.edit') : t('console.web.popup_new')} onClose={onClose} closeLabel={t('ui.close')} wide
      footer={<><button type="button" className="btn btn-sec" onClick={onClose}>{t('console.cancel')}</button><button type="submit" form="wpo-form" className="btn btn-primary">{t('console.save')}</button></>}>
      <form id="wpo-form" onSubmit={submit} noValidate>
        {general && <Notice tone="error">{general}</Notice>}
        <Field id="wpo-name" label={t('console.web.col.name')} value={form.name} onChange={set('name')} error={errors.name} />
        <div className="mb-3">
          <label className="form-label" htmlFor="wpo-trigger">{t('console.web.col.trigger_label')}</label>
          <select id="wpo-trigger" className="form-select" value={form.trigger} onChange={(e) => set('trigger')(e.target.value)}>
            {['exit', 'scroll', 'time'].map((k) => <option key={k} value={k}>{t(`console.web.trigger_kind.${k}`)}</option>)}
          </select>
        </div>
        {form.trigger !== 'exit' && <Field id="wpo-value" label={t(`console.web.trigger_value.${form.trigger}`)} value={form.trigger_value} onChange={set('trigger_value')} error={errors.trigger_value} />}
        <Field id="wpo-pages" label={t('console.web.pages')} value={form.pages} onChange={set('pages')} error={errors.pages ?? errors['pages.0']} />
        <Field id="wpo-excluded" label={t('console.web.excluded_pages')} value={form.excluded_pages} onChange={set('excluded_pages')} error={errors.excluded_pages} />
        <p className="small text-secondary">{t('console.web.pages_help')}</p>
        <div className="mb-3">
          <label className="form-label" htmlFor="wpo-device">{t('console.web.col.device_label')}</label>
          <select id="wpo-device" className="form-select" value={form.device} onChange={(e) => set('device')(e.target.value)}>
            {['all', 'desktop', 'mobile'].map((k) => <option key={k} value={k}>{t(`console.web.device.${k}`)}</option>)}
          </select>
        </div>
        <Field id="wpo-freq" label={t('console.web.col.frequency_days')} value={form.frequency_days} onChange={set('frequency_days')} error={errors.frequency_days} />
        <div className="mb-3">
          <label className="form-label" htmlFor="wpo-locale">{t('console.web.locale')}</label>
          <select id="wpo-locale" className="form-select" value={form.locale} onChange={(e) => set('locale')(e.target.value)}>
            <option value="">{t('console.web.all_locales')}</option>
            {['es', 'en', 'pt'].map((k) => <option key={k} value={k}>{t(`console.web.lang.${k}`)}</option>)}
          </select>
        </div>
        <Field id="wpo-title" label={t('console.web.popup_title')} value={form.title} onChange={set('title')} error={errors.title} />
        <Field id="wpo-body" label={t('console.web.popup_body')} value={form.body} onChange={set('body')} error={errors.body} area />
        <Field id="wpo-cta" label={t('console.web.cta_label')} value={form.cta_label} onChange={set('cta_label')} error={errors.cta_label} />
        <Field id="wpo-href" label={t('console.web.cta_href')} value={form.cta_href} onChange={set('cta_href')} error={errors.cta_href} />
      </form>
    </SidePanel>
  )
}

type Settings = {
  cookies: { policy_version: string; consent_days: number; categories: { analytics: boolean; marketing: boolean } }
  measurement: { ga4_id: string | null; meta_pixel_id: string | null }
  chatbot: { enabled: boolean; greeting: Record<string, string | null>; whatsapp_number: string | null; retention_days: number; max_messages_per_session: number }
  social_proof: { enabled: boolean }
}

function useSettings() {
  const [data, setData] = useState<Settings | null>(null)
  const load = useCallback(() => { consoleApi.get<{ data: Settings }>('/web-settings').then((r) => setData(r.data)).catch(() => undefined) }, [])
  useEffect(load, [load])
  return { data, setData }
}

function SaveBar({ can, saved, general }: { can: boolean; saved: boolean; general: string | null }) {
  const { t } = useT()
  return (
    <>
      {general && <Notice tone="error">{general}</Notice>}
      {saved && <Notice tone="ok">{t('console.web.saved')}</Notice>}
      {can && <button type="submit" className="btn btn-primary">{t('console.save')}</button>}
    </>
  )
}

function useSave(apply: (s: Settings) => void) {
  const { t } = useT()
  const [saved, setSaved] = useState(false)
  const [general, setGeneral] = useState<string | null>(null)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const save = async (body: Record<string, unknown>) => {
    setSaved(false); setGeneral(null); setErrors({})
    try {
      const r = await consoleApi.request<{ data: Settings }>('/web-settings', 'PATCH', body)
      apply(r.data)
      setSaved(true)
    } catch (err) {
      const f = formErrors(err, t)
      setErrors(f.fields)
      setGeneral(f.general ?? Object.values(f.fields)[0] ?? null)
    }
  }
  return { saved, general, errors, save }
}

function Chatbot({ can }: { can: boolean }) {
  const { t, locale } = useT()
  const { data, setData } = useSettings()
  const list = useList('/web-chat-sessions?per_page=50')
  const [open, setOpen] = useState<Row | null>(null)
  const { saved, general, save } = useSave(setData)
  if (!data) return <span className="esq" style={{ width: 320 }} />
  const c = data.chatbot
  const set = (patch: Partial<Settings['chatbot']>) => setData({ ...data, chatbot: { ...c, ...patch } })
  return (
    <>
      <section className="card mb-3">
        <form className="card-body" onSubmit={(e) => { e.preventDefault(); void save({ chatbot: { ...c, whatsapp_number: c.whatsapp_number || null } }) }}>
          <p className="small text-secondary">{t('console.web.chatbot_note')}</p>
          <div className="form-check mb-3">
            <input id="wcb-on" type="checkbox" className="form-check-input" checked={c.enabled} disabled={!can} onChange={(e) => set({ enabled: e.target.checked })} />
            <label className="form-check-label" htmlFor="wcb-on">{t('console.web.chatbot_enabled')}</label>
          </div>
          {(['es', 'en', 'pt'] as const).map((l) => (
            <Field key={l} id={`wcb-g-${l}`} label={t('console.web.greeting', { lang: t(`console.web.lang.${l}`) })} value={s(c.greeting?.[l])} onChange={(v) => set({ greeting: { ...c.greeting, [l]: v || null } })} />
          ))}
          <Field id="wcb-wa" label={t('console.web.whatsapp')} value={s(c.whatsapp_number)} onChange={(v) => set({ whatsapp_number: v })} />
          <Field id="wcb-ret" label={t('console.web.retention_days')} value={s(c.retention_days)} onChange={(v) => set({ retention_days: Number(v) || 0 })} />
          <Field id="wcb-max" label={t('console.web.max_messages')} value={s(c.max_messages_per_session)} onChange={(v) => set({ max_messages_per_session: Number(v) || 0 })} />
          <SaveBar can={can} saved={saved} general={general} />
        </form>
      </section>
      <h2 className="h5">{t('console.web.sessions')}</h2>
      <Loading {...list}>
        <Table columns={['started_at', 'first_message', 'message_count', 'handoff', 'input_tokens', 'output_tokens', 'delete_after_on']} rows={list.rows ?? []}
          actions={(r) => <button type="button" className="btn btn-sec btn-sm" onClick={() => setOpen(r)}>{t('console.web.open')}</button>} />
      </Loading>
      {open && <Transcript id={open.id} locale={locale} onClose={() => setOpen(null)} />}
    </>
  )
}

function Transcript({ id, locale, onClose }: { id: string; locale: string; onClose: () => void }) {
  const { t } = useT()
  const [row, setRow] = useState<Row | null>(null)
  useEffect(() => { consoleApi.get<{ data: Row }>(`/web-chat-sessions/${id}`).then((r) => setRow(r.data)).catch(() => undefined) }, [id])
  const lines = (row?.transcript as { role: string; text: string; at: string; citations?: string[] }[] | undefined) ?? []
  return (
    <SidePanel title={t('console.web.transcript')} onClose={onClose} closeLabel={t('ui.close')} wide>
      <ul className="hc-lista">
        {lines.map((l, i) => (
          <li key={i}>
            <b>{t(`console.web.role.${l.role}`)}</b>
            <span className="sub2">{[formatDateTime(locale, l.at), (l.citations ?? []).join(', ')].filter(Boolean).join(' · ')}</span>
            <p style={{ whiteSpace: 'pre-wrap' }}>{l.text}</p>
          </li>
        ))}
      </ul>
    </SidePanel>
  )
}

function Settings({ can }: { can: boolean }) {
  const { t } = useT()
  const { data, setData } = useSettings()
  const { saved, general, errors, save } = useSave(setData)
  if (!data) return <span className="esq" style={{ width: 320 }} />
  const ck = data.cookies
  return (
    <section className="card">
      <form className="card-body" onSubmit={(e) => { e.preventDefault(); void save({ cookies: ck, measurement: { ga4_id: data.measurement.ga4_id || null, meta_pixel_id: data.measurement.meta_pixel_id || null }, social_proof: data.social_proof }) }}>
        <h2 className="h5">{t('console.web.cookies')}</h2>
        <p className="small text-secondary">{t('console.web.cookies_note')}</p>
        <Field id="ws-ver" label={t('console.web.policy_version')} value={ck.policy_version} error={errors['cookies.policy_version']} onChange={(v) => setData({ ...data, cookies: { ...ck, policy_version: v } })} />
        <Field id="ws-days" label={t('console.web.consent_days')} value={s(ck.consent_days)} error={errors['cookies.consent_days']} onChange={(v) => setData({ ...data, cookies: { ...ck, consent_days: Number(v) || 0 } })} />
        {(['analytics', 'marketing'] as const).map((k) => (
          <div key={k} className="form-check mb-2">
            <input id={`ws-${k}`} type="checkbox" className="form-check-input" checked={ck.categories[k]} disabled={!can} onChange={(e) => setData({ ...data, cookies: { ...ck, categories: { ...ck.categories, [k]: e.target.checked } } })} />
            <label className="form-check-label" htmlFor={`ws-${k}`}>{t(`console.web.category.${k}`)}</label>
          </div>
        ))}
        <h2 className="h5 mt-4">{t('console.web.measurement')}</h2>
        <Field id="ws-ga" label={t('console.web.ga4')} value={s(data.measurement.ga4_id)} error={errors['measurement.ga4_id']} onChange={(v) => setData({ ...data, measurement: { ...data.measurement, ga4_id: v } })} />
        <Field id="ws-px" label={t('console.web.pixel')} value={s(data.measurement.meta_pixel_id)} error={errors['measurement.meta_pixel_id']} onChange={(v) => setData({ ...data, measurement: { ...data.measurement, meta_pixel_id: v } })} />
        <h2 className="h5 mt-4">{t('console.web.section.proof')}</h2>
        <div className="form-check mb-3">
          <input id="ws-proof" type="checkbox" className="form-check-input" checked={data.social_proof.enabled} disabled={!can} onChange={(e) => setData({ ...data, social_proof: { enabled: e.target.checked } })} />
          <label className="form-check-label" htmlFor="ws-proof">{t('console.web.proof_enabled')}</label>
        </div>
        <SaveBar can={can} saved={saved} general={general} />
      </form>
    </section>
  )
}
